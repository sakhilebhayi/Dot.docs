<?php

namespace Tests\Feature\Documents;

use App\Livewire\Documents\SaveAsTemplate;
use App\Livewire\Documents\TemplateGallery;
use App\Models\Document;
use App\Models\DocumentTemplate;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Connected template library T5, the business level in Dot.docs: a company copies a built-in template as its own and
 * keeps it current (name, description, category) or deletes it. Built-ins are never changed or deleted here; a
 * company's template is managed by its author and the company's owner and admins; a personal template by its author.
 */
class CompanyTemplatesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Team $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->company = Team::forceCreate(['user_id' => $this->owner->id, 'name' => 'Thandi Bakery', 'personal_team' => false]);
        $this->owner->switchTeam($this->company);
    }

    private function member(string $role): User
    {
        $user = User::factory()->withPersonalTeam()->create();
        $this->company->users()->attach($user, ['role' => $role]);
        $user->switchTeam($this->company);

        return $user->fresh();
    }

    private function builtIn(string $key = 'business-letter'): DocumentTemplate
    {
        return DocumentTemplate::where('is_global', true)->where('template_key', $key)->sole();
    }

    private function companyTemplate(User $author, string $name = 'Our quote'): DocumentTemplate
    {
        return DocumentTemplate::create([
            'name' => $name, 'category' => 'proposal', 'description' => 'How we quote', 'content' => '<p>Quote</p>',
            'is_global' => false, 'team_id' => $this->company->id, 'created_by' => $author->id,
        ]);
    }

    public function test_an_editor_copies_a_built_in_for_the_company_and_the_built_in_is_unchanged(): void
    {
        $editor = $this->member('editor');
        $letter = $this->builtIn('company-policy-pack');
        $before = $letter->only(['name', 'content', 'content_json', 'updated_at', 'version', 'status']);

        Livewire::actingAs($editor)->test(TemplateGallery::class)->set('show', true)
            ->call('preview', $letter->id)
            ->assertSee('Copy for Thandi Bakery')
            ->call('copyToCompany', $letter->id)
            ->assertSee('Copied for Thandi Bakery.')
            ->assertSet('editName', 'Company policy pack');

        $copy = DocumentTemplate::where('is_global', false)->where('team_id', $this->company->id)->sole();
        $this->assertSame('Company policy pack', $copy->name);
        $this->assertSame($letter->contentJson(), $copy->contentJson());
        $this->assertSame($letter->style_key, $copy->style_key);
        $this->assertSame('ZA', $letter->jurisdiction);
        $this->assertSame('ZA', $copy->jurisdiction);
        $this->assertSame('A starting point, not legal advice.', $copy->notice);
        $this->assertSame($letter->processes, $copy->processes);
        $this->assertNull($copy->template_key, 'the seeders find built-ins by key; a copy must never be one');
        $this->assertNull($copy->status);
        $this->assertSame($editor->id, $copy->created_by);
        $this->assertEquals($before, $letter->fresh()->only(['name', 'content', 'content_json', 'updated_at', 'version', 'status']));

        // The copy is the company's: a colleague sees it, another company does not.
        $colleague = $this->member('viewer');
        $this->assertContains($copy->id, Livewire::actingAs($colleague)->test(TemplateGallery::class)->instance()->templates->pluck('id')->all());
        $stranger = User::factory()->withPersonalTeam()->create();
        $this->assertNotContains($copy->id, Livewire::actingAs($stranger)->test(TemplateGallery::class)->instance()->templates->pluck('id')->all());
    }

    public function test_a_viewer_cannot_copy_and_is_not_offered_it(): void
    {
        $viewer = $this->member('viewer');
        $letter = $this->builtIn();

        Livewire::actingAs($viewer)->test(TemplateGallery::class)->set('show', true)
            ->call('preview', $letter->id)->assertDontSee('Copy for Thandi Bakery')
            ->call('copyToCompany', $letter->id)->assertForbidden();

        $this->assertSame(0, DocumentTemplate::where('is_global', false)->count());
    }

    public function test_only_a_built_in_that_is_not_retired_can_be_copied(): void
    {
        $own = $this->companyTemplate($this->owner);
        $retired = $this->builtIn('board-memorandum');
        $retired->update(['status' => DocumentTemplate::RETIRED]);

        $gallery = Livewire::actingAs($this->owner)->test(TemplateGallery::class)->set('show', true);

        $this->expectException(ModelNotFoundException::class);
        try {
            $gallery->call('copyToCompany', $own->id);
        } finally {
            $this->assertSame(1, DocumentTemplate::where('is_global', false)->count());
        }
    }

    public function test_a_retired_built_in_cannot_be_copied(): void
    {
        $retired = $this->builtIn('board-memorandum');
        $retired->update(['status' => DocumentTemplate::RETIRED]);

        $this->expectException(ModelNotFoundException::class);
        Livewire::actingAs($this->owner)->test(TemplateGallery::class)->set('show', true)->call('copyToCompany', $retired->id);
    }

    public function test_the_author_edits_the_details_of_a_company_template(): void
    {
        $editor = $this->member('editor');
        $own = $this->companyTemplate($editor);
        $document = Document::factory()->create(['owner_id' => $editor->id, 'team_id' => $this->company->id, 'title' => 'Made from it']);

        Livewire::actingAs($editor)->test(TemplateGallery::class)->set('show', true)
            ->call('preview', $own->id)->assertSee('Edit details')
            ->call('startEditing', $own->id)
            ->set('editName', '  Quote for a wedding cake ')->set('editCategory', 'letter')->set('editDescription', '')
            ->call('saveDetails')
            ->assertHasNoErrors()
            ->assertSee('Saved. Documents already made from it are not changed.');

        $own->refresh();
        $this->assertSame('Quote for a wedding cake', $own->name);
        $this->assertSame('letter', $own->category);
        $this->assertNull($own->description);
        $this->assertSame('Made from it', $document->fresh()->title);
    }

    public function test_the_edit_is_validated(): void
    {
        $own = $this->companyTemplate($this->owner);

        Livewire::actingAs($this->owner)->test(TemplateGallery::class)->set('show', true)
            ->call('startEditing', $own->id)
            ->set('editName', '')->set('editCategory', 'nonsense')->set('editDescription', Str::repeat('x', 501))
            ->call('saveDetails')
            ->assertHasErrors(['editName' => 'required', 'editCategory', 'editDescription' => 'max']);

        $this->assertSame('Our quote', $own->fresh()->name);
    }

    public function test_the_company_admin_manages_a_colleagues_template_but_another_editor_cannot(): void
    {
        $author = $this->member('editor');
        $own = $this->companyTemplate($author);
        $admin = $this->member('admin');
        $otherEditor = $this->member('editor');

        Livewire::actingAs($admin)->test(TemplateGallery::class)->set('show', true)
            ->call('startEditing', $own->id)->set('editName', 'Quote, approved')->call('saveDetails')->assertHasNoErrors();
        $this->assertSame('Quote, approved', $own->fresh()->name);

        Livewire::actingAs($otherEditor)->test(TemplateGallery::class)->set('show', true)
            ->call('preview', $own->id)->assertDontSee('Edit details')
            ->call('startEditing', $own->id)->assertForbidden();
        Livewire::actingAs($otherEditor)->test(TemplateGallery::class)->set('show', true)
            ->call('askToDelete', $own->id)->assertForbidden();
    }

    public function test_a_built_in_is_never_edited_or_deleted_here(): void
    {
        $letter = $this->builtIn();

        Livewire::actingAs($this->owner)->test(TemplateGallery::class)->set('show', true)
            ->call('preview', $letter->id)->assertDontSee('Edit details')
            ->call('startEditing', $letter->id)->assertForbidden();

        Livewire::actingAs($this->owner)->test(TemplateGallery::class)->set('show', true)
            ->call('askToDelete', $letter->id)->assertForbidden();

        // Even with the confirmation set by hand over the wire.
        Livewire::actingAs($this->owner)->test(TemplateGallery::class)->set('show', true)
            ->set('confirmingDeleteId', $letter->id)->call('deleteTemplate')->assertForbidden();
        Livewire::actingAs($this->owner)->test(TemplateGallery::class)->set('show', true)
            ->set('editingId', $letter->id)->set('editName', 'Mine now')->call('saveDetails')->assertForbidden();

        $this->assertSame('Business letter', $letter->fresh()->name);
    }

    public function test_another_companys_template_is_not_found_by_any_action(): void
    {
        $stranger = User::factory()->withPersonalTeam()->create();
        $theirs = DocumentTemplate::create(['name' => 'Their quote', 'category' => 'proposal', 'content' => '<p>x</p>', 'is_global' => false, 'team_id' => $stranger->currentTeam->id, 'created_by' => $stranger->id]);

        foreach (['startEditing', 'askToDelete'] as $action) {
            try {
                Livewire::actingAs($this->owner)->test(TemplateGallery::class)->set('show', true)->call($action, $theirs->id);
                $this->fail($action.' found another company\'s template');
            } catch (ModelNotFoundException) {
                // Not found: the same answer as an id that does not exist.
            }
        }

        try {
            Livewire::actingAs($this->owner)->test(TemplateGallery::class)->set('show', true)
                ->set('confirmingDeleteId', $theirs->id)->call('deleteTemplate');
            $this->fail('deleteTemplate found another company\'s template');
        } catch (ModelNotFoundException) {
        }

        $this->assertNotNull($theirs->fresh());
    }

    public function test_deleting_asks_first_and_keeps_the_documents_made_from_it(): void
    {
        $own = $this->companyTemplate($this->owner);

        Livewire::actingAs($this->owner)->test(TemplateGallery::class)->set('show', true)->call('useTemplate', $own->id);
        $document = Document::latest('id')->firstOrFail();

        $gallery = Livewire::actingAs($this->owner)->test(TemplateGallery::class)->set('show', true)
            ->call('preview', $own->id)
            ->call('askToDelete', $own->id)
            ->assertSee('Delete “Our quote” for everyone who uses it?');
        $this->assertNotNull($own->fresh(), 'asking deletes nothing');

        $gallery->call('cancelDelete')->assertSet('confirmingDeleteId', null);
        $this->assertNotNull($own->fresh());

        $gallery->call('askToDelete', $own->id)->call('deleteTemplate')
            ->assertSet('previewId', null)
            ->assertSee('“Our quote” was deleted. Documents made from it stay as they are.');

        $this->assertNull($own->fresh());
        $this->assertNotNull($document->fresh(), 'a document made from it is its own copy');
    }

    public function test_a_personal_template_is_its_authors_alone(): void
    {
        $editor = $this->member('editor');
        $personal = DocumentTemplate::create(['name' => 'My notes', 'category' => 'notes', 'content' => '<p>x</p>', 'is_global' => false, 'team_id' => null, 'created_by' => $editor->id]);

        Livewire::actingAs($editor)->test(TemplateGallery::class)->set('show', true)
            ->call('startEditing', $personal->id)->set('editName', 'My meeting notes')->call('saveDetails')->assertHasNoErrors();
        $this->assertSame('My meeting notes', $personal->fresh()->name);

        // The company's owner does not even see it.
        $this->expectException(ModelNotFoundException::class);
        Livewire::actingAs($this->owner)->test(TemplateGallery::class)->set('show', true)->call('startEditing', $personal->id);
    }

    public function test_the_gallery_says_whose_a_template_is(): void
    {
        $this->companyTemplate($this->owner);
        DocumentTemplate::create(['name' => 'My notes', 'category' => 'notes', 'content' => '<p>x</p>', 'is_global' => false, 'team_id' => null, 'created_by' => $this->owner->id]);

        Livewire::actingAs($this->owner)->test(TemplateGallery::class)->set('show', true)
            ->assertSee('Built in')->assertSee('Company&#039;s own', false)->assertSee('Yours');
    }

    public function test_save_as_template_and_the_gallery_share_one_category_list(): void
    {
        $this->assertSame(['all', ...DocumentTemplate::CATEGORIES], Livewire::actingAs($this->owner)->test(TemplateGallery::class)->instance()->categories);

        $document = Document::factory()->create(['owner_id' => $this->owner->id, 'team_id' => $this->company->id]);

        Livewire::actingAs($this->owner)->test(SaveAsTemplate::class, ['document' => $document])
            ->set('name', 'Our policy')->set('category', 'policy')->call('save')->assertHasNoErrors();
        $this->assertSame('policy', DocumentTemplate::where('name', 'Our policy')->sole()->category);

        Livewire::actingAs($this->owner)->test(SaveAsTemplate::class, ['document' => $document])
            ->set('name', 'Bad')->set('category', 'all')->call('save')->assertHasErrors(['category']);
    }
}
