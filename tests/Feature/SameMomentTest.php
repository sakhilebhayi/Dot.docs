<?php

namespace Tests\Feature;

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Actions\Jetstream\AddTeamMember;
use App\Actions\Jetstream\DeleteUser;
use App\Documents\DocumentStore;
use App\Files\FilesService;
use App\Livewire\Documents\Bin;
use App\Livewire\Documents\DocumentSettings;
use App\Livewire\Documents\Editor;
use App\Livewire\Documents\ShareManager;
use App\Livewire\Documents\SlashCommandManager;
use App\Models\AiSuggestion;
use App\Models\Document;
use App\Models\Files\Obj;
use App\Models\User;
use App\Services\TagRepository;
use App\Support\TakeTurns;
use Database\Seeders\DocumentStyleSeeder;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Two screens that were opened before either was used: the second answer is decided on what is saved by then. What happens when they are pressed at
 * exactly the same moment needs several processes: tests/fixtures/docs-race.php, run in the MariaDB rehearsal.
 */
class SameMomentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DocumentStyleSeeder::class);
        $this->owner = User::factory()->withPersonalTeam()->create();
    }

    private function document(string $title = 'Plan'): Document
    {
        return app(DocumentStore::class)->create($this->owner, $title, null, ['team_id' => $this->owner->currentTeam->id]);
    }

    public function test_a_folder_that_is_gone_takes_nothing_in_and_cannot_be_moved_or_renamed(): void
    {
        $files = app(FilesService::class);
        $root = $files->root($this->owner->currentTeam);
        $folder = $files->createFolder($root, 'Going', $this->owner);
        $other = $files->createFolder($root, 'Staying', $this->owner);
        $seen = Obj::findOrFail($folder->id);
        $files->deleteObject($folder, $this->owner);

        foreach ([
            fn () => $files->createFolder($seen, 'Inside', $this->owner),
            fn () => $files->moveObject($other, $seen, $this->owner),
            fn () => $files->moveObject($seen, $other, $this->owner),
            fn () => $files->renameObject($seen, 'New name', $this->owner),
            fn () => $files->deleteObject($seen, $this->owner),
        ] as $change) {
            try {
                $change();
                $this->fail('something was done with a folder that is gone');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('somebody deleted it a moment ago', $e->getMessage());
            }
        }

        $document = $this->document();
        $this->assertSame($root->id, $files->registerDocument($document, $seen)->parent_id, 'the document is filed at the top, where it can be found');
    }

    public function test_a_suggestion_accepted_on_one_screen_cannot_be_accepted_or_rejected_on_another(): void
    {
        $document = $this->document();
        $idea = AiSuggestion::forceCreate(['document_id' => $document->id, 'user_id' => $this->owner->id, 'suggestion_text' => '<p>Better words</p>', 'created_at' => now()]);
        $first = Livewire::actingAs($this->owner)->test(Editor::class, ['uuid' => $document->uuid]);
        $second = Livewire::actingAs($this->owner)->test(Editor::class, ['uuid' => $document->uuid]);

        $first->call('acceptSuggestion', $idea->id)->assertOk();
        $version = $document->fresh()->version;
        $second->call('rejectSuggestion', $idea->id)->assertNotFound();

        $this->assertSame($version, $document->fresh()->version);
        $this->assertNotNull($idea->fresh()->accepted_at, 'what was accepted stays on record');
    }

    public function test_a_document_is_handed_over_once(): void
    {
        $document = $this->document();
        [$ann, $ben] = [User::factory()->withPersonalTeam()->create(), User::factory()->withPersonalTeam()->create()];
        foreach ([$ann, $ben] as $person) {
            $this->owner->currentTeam->users()->attach($person, ['role' => 'editor']);
        }
        $page = Livewire::actingAs($this->owner)->test(DocumentSettings::class, ['uuid' => $document->uuid])->set('transferEmail', $ben->email);
        // Handed to Ann on another screen, between this page's own check and its save.
        $handed = false;
        DB::listen(function ($query) use (&$handed, $document, $ann): void {
            if (! $handed && str_starts_with($query->sql, 'update') && preg_match('/^update ["`]documents["`] set ["`]id["`]/', $query->sql)) {
                $handed = true;
                DB::table('documents')->where('id', $document->id)->update(['owner_id' => $ann->id]);
            }
        });

        $page->call('transferOwnership')->assertHasErrors('transferEmail');

        $this->assertTrue($handed);
        $this->assertNotSame($ben->id, $document->fresh()->owner_id);
    }

    public function test_an_address_taken_since_the_check_is_refused_in_words(): void
    {
        $document = $this->document();
        $other = $this->document('Other');
        $page = Livewire::actingAs($this->owner)->test(ShareManager::class, ['uuid' => $document->uuid])->set('slug', 'our-plan');
        Document::updating(function (Document $saved) use ($document, $other): void {
            if ($saved->id === $document->id) {
                DB::table('documents')->where('id', $other->id)->update(['slug' => 'our-plan']);
            }
        });

        $page->call('saveSlug')->assertHasErrors('slug');

        $this->assertNull($document->fresh()->slug);
    }

    public function test_a_second_command_of_the_same_name_is_refused_in_words(): void
    {
        $add = fn () => Livewire::actingAs($this->owner)->test(SlashCommandManager::class)->set('name', 'shorten')->set('promptTemplate', 'Make it shorter')->call('save');

        $add()->assertHasNoErrors();
        $add()->assertHasErrors('name');

        $this->assertSame(1, DB::table('document_slash_commands')->count());
    }

    public function test_a_document_already_out_of_the_bin_is_not_put_back_twice(): void
    {
        $document = $this->document();
        app(FilesService::class)->deleteObject($document->node()->firstOrFail(), $this->owner);
        $restored = false;
        DB::listen(function ($query) use (&$restored, $document): void {
            if (! $restored && preg_match('/^update ["`]documents["`] set ["`]id["`]/', $query->sql)) {
                $restored = true;
                DB::table('documents')->where('id', $document->id)->update(['deleted_at' => null]);
            }
        });

        Livewire::actingAs($this->owner)->test(Bin::class)->call('restore', $document->uuid);

        $this->assertTrue($restored);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'document.restored')->count());
    }

    public function test_the_same_new_person_twice_is_one_account_and_another_person_with_their_address_is_refused(): void
    {
        $create = fn (string $uuid): User => app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'New Person', $uuid);
        $first = $create($uuid = (string) Str::uuid());

        $this->assertSame($first->id, $create($uuid)->id);
        $this->expectException(UniqueConstraintViolationException::class);
        $create((string) Str::uuid());
    }

    public function test_nobody_joins_a_company_that_was_closed(): void
    {
        $new = User::factory()->create();
        $team = $this->owner->currentTeam;
        app(DeleteUser::class)->delete($this->owner->fresh());

        $this->expectException(ModelNotFoundException::class);
        app(AddTeamMember::class)->add($this->owner, $team, $new->email, 'editor');
    }

    public function test_a_persons_own_tag_is_found_again_when_they_stand_in_no_company(): void
    {
        $tags = app(TagRepository::class);

        $this->assertSame($tags->findOrCreate($this->owner, null, 'Fleet')->id, $tags->findOrCreate($this->owner, null, 'Fleet')->id);
        $this->assertNotSame($tags->findOrCreate($this->owner, null, 'Fleet')->id, $tags->findOrCreate($this->owner, $this->owner->currentTeam->id, 'Fleet')->id);
    }

    /** An address counts as the same whatever its capitals, and not when only an accent makes the difference (MariaDB takes those as equal). */
    public function test_an_address_belongs_to_one_person(): void
    {
        $person = User::factory()->create(['email' => 'jose@example.test']);

        $this->assertSame($person->id, User::whoHasTheAddress('Jose@Example.test')?->id);
        $this->assertNull(User::whoHasTheAddress('josé@example.test'));
        $this->assertNull(User::whoHasTheAddress('somebody@example.test'));
    }

    /** The database undoes one of two changes that block each other. The second try must save everything the caller had set. */
    public function test_a_save_that_the_database_undid_is_made_again_in_full(): void
    {
        $document = $this->document();
        $document->title = 'New title';
        $tries = 0;
        $blocked = new \ReflectionMethod(DocumentStore::class, 'retried');

        // Outside the test's own transaction a deadlock starts the whole change again; inside it Laravel hands the deadlock on.
        DB::rollBack();
        try {
            $blocked->invoke(app(DocumentStore::class), $document, function () use ($document, &$tries): Document {
                $this->assertSame('New title', $document->title);
                $this->assertTrue($document->isDirty('title'), 'still to be saved');
                $document->syncOriginal();
                if (++$tries === 1) {
                    throw new DeadlockException('Deadlock found when trying to get lock');
                }

                return $document;
            });
            $again = 0;
            $row = $this->owner;
            $this->assertSame('done', TakeTurns::again(function () use (&$again): string {
                if (++$again === 1) {
                    throw new DeadlockException('Deadlock found when trying to get lock');
                }

                return 'done';
            }));
        } finally {
            DB::beginTransaction();
        }

        $this->assertSame([2, 2], [$tries, $again]);
    }
}
