<?php

/*
 * Six people act at the same moment. Everybody gets an answer in plain words, nothing happens twice and nothing is lost.
 * The test suite cannot show this: it has one connection. It commits rows: never for a real database.
 */

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Actions\Jetstream\AddTeamMember;
use App\Actions\Jetstream\DeleteUser;
use App\Documents\DocumentStore;
use App\Documents\StaleDocumentException;
use App\Files\FilesService;
use App\Livewire\Company\BrandKitManager;
use App\Livewire\Documents\Bin;
use App\Livewire\Documents\DocumentSettings;
use App\Livewire\Documents\Editor;
use App\Livewire\Documents\ShareManager;
use App\Livewire\Documents\SlashCommandManager;
use App\Models\AiSuggestion;
use App\Models\Document;
use App\Models\Files\Obj;
use App\Models\Team;
use App\Models\User;
use App\Services\InfoDot\DocsWorkReceiver;
use App\Services\PresenceService;
use App\Services\SyncMetrics;
use App\Services\TagRepository;
use Dot\Connect\Jwt\Pass;
use Dot\Connect\Work\WorkOrder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();
restore_exception_handler(); // so that a fault ends the script with an error, not with success
app()->isProduction() && exit('never in production');

/** @return array<string, mixed> a document of one line */
$line = fn (string $text): array => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];

if (isset($argv[1])) {
    $n = (int) $argv[2];
    $id = json_decode($argv[4], true);
    // Everything a page has read before the button is pressed is read before the moment, as it would be.
    $me = isset($id['people']) ? User::findOrFail($id['people'][$n]) : null;
    $me && Auth::setUser($me);
    $team = isset($id['team']) ? Team::findOrFail($id['team']) : null;
    $doc = isset($id['documents']) ? Document::withTrashed()->findOrFail($id['documents'][$n]) : null;
    $node = fn (int $which): Obj => Obj::findOrFail($which);
    $nodes = array_map($node, $id['nodes'] ?? []);
    $files = app(FilesService::class);
    $page = fn (string $class, array $with = []) => Livewire::actingAs($me)->test($class, $with);
    /** Presses the button of an open page: a refusal in words is an answer, anything else is a fault. */
    $press = function ($page, string $button, mixed ...$with): void {
        $page->call($button, ...$with);
        $status = (fn (): int => $this->lastState->getResponse()->getStatusCode())->call($page);
        $status < 400 || throw new HttpException($status);
        $page->errors()->isEmpty() || throw ValidationException::withMessages($page->errors()->messages());
    };
    $run = match ($argv[1]) {
        'person' => fn () => app(ProvisionUserFromInfoDot::class)->create($id['email'], 'New Person', $id['uuid']),
        'company' => fn () => app(SyncTeamsFromInfoDot::class)($me, ['teams' => [['uuid' => $id['uuid'], 'name' => 'New company', 'role' => 'admin']], 'current_team_uuid' => $id['uuid']]),
        'root' => fn () => $files->root($team),
        'save' => fn () => app(DocumentStore::class)->save($doc, $line("written by {$n}"), $me, ['expectedVersion' => (int) $doc->version, 'version' => 'named', 'label' => "by {$n}"]),
        'folder' => fn () => $files->createFolder($nodes[0], 'Invoices', $me),
        'ring' => fn () => $files->moveObject($nodes[$n % 2], $nodes[1 - $n % 2], $me),
        'gone' => fn () => $n === 0 ? $files->deleteObject($nodes[1], $me) : ($n % 2 ? $files->registerDocument($doc, $nodes[1]) : $files->createFolder($nodes[1], 'Inside', $me)),
        'tag' => fn () => app(TagRepository::class)->findOrCreate($me, $team->id, 'Fleet'),
        'brand' => (function () use ($page, $press, $n) {
            $page = $page(BrandKitManager::class)->set('name', "Brand {$n}")->set('headingColour', '#112233')->set('accentColour', '#112233');

            return fn () => $press($page, 'save');
        })(...),
        'suggestion' => (function () use ($page, $press, $doc, $id) {
            $page = $page(Editor::class, ['uuid' => $doc->uuid]);

            return fn () => $press($page, 'acceptSuggestion', $id['suggestion']);
        })(...),
        'share' => (function () use ($page, $press, $doc, $id) {
            $page = $page(ShareManager::class, ['uuid' => $doc->uuid])->set('inviteEmail', $id['email'])->set('inviteRole', 'viewer');

            return fn () => $press($page, 'invite');
        })(...),
        'address' => (function () use ($page, $press, $doc, $id) {
            $page = $page(ShareManager::class, ['uuid' => $doc->uuid])->set('slug', $id['address']);

            return fn () => $press($page, 'saveSlug');
        })(...),
        'command' => (function () use ($page, $press) {
            $page = $page(SlashCommandManager::class)->set('name', 'shorten')->set('promptTemplate', 'Make it shorter');

            return fn () => $press($page, 'save');
        })(...),
        'handover' => (function () use ($page, $press, $doc, $id, $n) {
            $page = $page(DocumentSettings::class, ['uuid' => $doc->uuid])->set('transferEmail', $id['emails'][$n]);

            return fn () => $press($page, 'transferOwnership');
        })(...),
        'restore' => (function () use ($page, $press, $doc) {
            $page = $page(Bin::class);

            return fn () => $press($page, 'restore', $doc->uuid);
        })(...),
        'join' => fn () => app(AddTeamMember::class)->add($me, $team, $id['email'], 'editor'),
        'step' => fn () => app(DocsWorkReceiver::class)->create(new WorkOrder(...$id['order']), (new ReflectionClass(Pass::class))->newInstanceWithoutConstructor()),
        'counts' => function () use ($id, $me): void {
            app(SyncMetrics::class)->record($id['document'], $me->id, ['editor_open' => 1, 'merge' => 2]);
            app(PresenceService::class)->touch($id['document'], $me, 'one-tab');
        },
        // The person who leaves is the first of the six; the others are the same person on other screens, or people of the same company.
        'leave' => fn () => match (true) {
            $n === 0 => app(DeleteUser::class)->delete($me),
            $n % 2 === 1 => app(DocumentStore::class)->create($me, "Written while leaving {$n}", $line('text'), ['team_id' => $team->id], $nodes[0]),
            default => app(DocumentStore::class)->save($doc, $line("while leaving {$n}"), $me, ['version' => 'named', 'label' => 'x']),
        },
        'close' => fn () => $n === 0 ? app(DeleteUser::class)->delete($me) : app(AddTeamMember::class)->add($me, $team, $id['emails'][$n], 'editor'),
    };
    if (in_array($argv[1], ['brand', 'suggestion', 'share', 'address', 'command', 'handover', 'restore'], true)) {
        $run = $run(); // the page is open now; what is left is the button
    }
    DB::connection()->getPdo();
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    // Leaving takes the longest to begin; the others press a moment later, while it is under way.
    in_array($argv[1], ['leave', 'close', 'gone'], true) && $n > 0 && usleep($n * 3_000);
    try {
        $run();
        echo 'fine';
    } catch (QueryException $e) {
        // Somebody whose own account went a moment ago: the database refuses what they still send, and nobody is left to read an answer.
        $argv[1] === 'leave' && $n > 0 && $e->getCode() === '23000' && ! User::whereKey($me->id)->exists() || throw $e;
        echo 'refused';
    } catch (ValidationException|HttpException|StaleDocumentException|ModelNotFoundException) {
        echo 'refused';
    }
    exit(0);
}

/** @return array<string, int> what the six said */
function six(string $what, array $ids): array
{
    $start = sprintf('%.4F', microtime(true) + 1.6);
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, $what, (string) $n, $start, json_encode($ids)],
        env: ['APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'AI_PROVIDER' => 'mock'], timeout: 60), range(0, 5));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());
    $said = array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() && in_array($p->getOutput(), ['fine', 'refused'], true) ? $p->getOutput() : 'ERROR '.trim(preg_replace('/\s+/', ' ', mb_substr($p->getErrorOutput().$p->getOutput(), 0, 300))), $all));
    ksort($said);

    return $said;
}

$bad = 0;
/** @param int|null $fine how many should have been told yes; null when either answer is right */
$say = function (string $what, int $round, bool $ok, array $said, string $found, ?int $fine) use (&$bad): void {
    $ok = $ok && array_diff_key($said, ['fine' => 1, 'refused' => 1]) === [] && ($fine === null || ($said['fine'] ?? 0) === $fine);
    $bad += $ok ? 0 : 1;
    echo $ok ? 'ok   ' : 'FAIL ', "round {$round}, {$what}: {$found}; ", json_encode($said), "\n";
};
$person = fn (): User => User::factory()->withPersonalTeam()->create(['email' => 'race-'.Str::uuid().'@example.test']);
$files = app(FilesService::class);
$store = app(DocumentStore::class);

for ($round = 1; $round <= 3; $round++) {
    $owner = $person();
    /** A company of the owner with five more people, everybody standing in it. */
    $company = function (User $owner, int $more = 5) use ($person): array {
        $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Race company', 'personal_team' => false, 'infodot_team_uuid' => (string) Str::uuid()]);
        $people = [$owner];
        for ($i = 0; $i < $more; $i++) {
            $team->users()->attach($people[] = $person(), ['role' => 'admin']);
        }
        array_walk($people, fn (User $one) => $one->switchTeam($team));

        return [$team, array_map(fn (User $one): int => $one->id, $people)];
    };
    [$team, $people] = $company($owner);
    $same = array_fill(0, 6, $owner->id);
    $root = $files->root($team);
    $document = fn (string $title = 'Race'): Document => $store->create($owner, $title, $line('first'), ['team_id' => $team->id], $root);

    $said = six('person', ['uuid' => (string) Str::uuid(), 'email' => $email = 'race-'.Str::uuid().'@example.test']);
    $found = DB::table('users')->where('email', $email)->count();
    $say('one new person signs in on six screens', $round, $found === 1, $said, "{$found} account", 6);

    $said = six('company', ['people' => array_map(fn () => $person()->id, range(0, 5)), 'uuid' => $new = (string) Str::uuid()]);
    $made = DB::table('teams')->where('infodot_team_uuid', $new)->get();
    $found = $made->count() === 1 ? 1 + DB::table('team_user')->where('team_id', $made[0]->id)->count() : 0;
    $say('six people of a new company sign in', $round, $found === 6, $said, $made->count()." company, {$found} people", 6);

    [$fresh] = $company($person(), 0);
    $said = six('root', ['team' => $fresh->id]);
    $roots = Obj::where('team_id', $fresh->id)->whereNull('parent_id')->count();
    $labels = DB::table('folders')->where('team_id', $fresh->id)->count();
    $say('six people open Files for the first time', $round, $roots === 1 && $labels === 1, $said, "{$roots} top folder, {$labels} label", 6);

    $a = $document();
    $said = six('save', ['people' => $people, 'documents' => array_fill(0, 6, $a->id)]);
    $kept = DB::table('document_versions')->where('document_id', $a->id)->count();
    $say('six people save one document', $round, (int) $a->fresh()->version === (int) $a->version + 1 && $kept === 1, $said, 'version '.$a->fresh()->version.", {$kept} kept", 1);

    $before = Obj::where('parent_id', $root->id)->count();
    $said = six('folder', ['people' => $people, 'nodes' => [$root->id]]);
    $names = $files->childFolders($root)->map(fn (Obj $o) => $o->name())->filter(fn (string $name) => str_starts_with($name, 'Invoices'));
    $say('six new folders with one name', $round, $names->count() === 6 && $names->unique()->count() === 6, $said, $names->unique()->count().' names for '.$names->count().' folders', 6);

    $pair = [$files->createFolder($root, "North {$round}", $owner), $files->createFolder($root, "South {$round}", $owner)];
    $said = six('ring', ['people' => $people, 'nodes' => [$pair[0]->id, $pair[1]->id]]);
    $cut = collect($pair)->filter(fn (Obj $o) => ($o->fresh()->ancestors()[0]->id ?? null) !== $root->id)->count();
    $say('two folders moved into each other', $round, $cut === 0, $said, "{$cut} cut off", null);

    $going = $files->createFolder($root, "Going {$round}", $owner);
    $papers = array_map(fn (int $i) => $document("Paper {$i}")->id, range(0, 5));
    $said = six('gone', ['people' => $people, 'nodes' => [$root->id, $going->id], 'documents' => $papers]);
    $lost = Obj::where('team_id', $team->id)->whereNull('parent_id')->where('id', '!=', $root->id)->count()
        + Document::whereIn('id', $papers)->get()->filter(fn (Document $d) => $d->node()->value('parent_id') === null)->count();
    $say('a folder deleted while things are filed in it', $round, $lost === 0, $said, (Obj::whereKey($going->id)->exists() ? 'kept' : 'gone').", {$lost} lost", null);

    $said = six('tag', ['people' => $people, 'team' => $team->id]);
    $found = DB::table('tags')->where('team_id', $team->id)->where('name', 'Fleet')->count();
    $say('one new tag typed six times', $round, $found === 1, $said, "{$found} tag", 6);

    $said = six('brand', ['people' => $people]);
    $found = DB::table('brand_kits')->where('team_id', $team->id)->count();
    $say('the first brand saved six times', $round, $found === 1, $said, "{$found} brand", 6);

    $a = $document();
    $idea = AiSuggestion::forceCreate(['document_id' => $a->id, 'user_id' => $owner->id, 'suggestion_text' => '<p>Better words</p>', 'created_at' => now()]);
    $said = six('suggestion', ['people' => $people, 'documents' => array_fill(0, 6, $a->id), 'suggestion' => $idea->id]);
    $found = (int) $a->fresh()->version - (int) $a->version;
    $say('one suggestion accepted six times', $round, $found === 1, $said, "put in {$found} time", 1);

    $guest = $person();
    $said = six('share', ['people' => $same, 'documents' => array_fill(0, 6, $a->id), 'email' => $guest->email]);
    $found = DB::table('document_collaborators')->where('document_id', $a->id)->where('user_id', $guest->id)->count();
    $say('one person invited six times', $round, $found === 1, $said, "{$found} invited", 6);

    $six = array_map(fn (int $i) => $document("Page {$i}")->id, range(0, 5));
    $said = six('address', ['people' => $same, 'documents' => $six, 'address' => $address = 'race-'.Str::lower(Str::random(12))]);
    $found = DB::table('documents')->where('slug', $address)->count();
    $say('six documents want one address', $round, $found === 1, $said, "{$found} has it", 1);

    $said = six('command', ['people' => $same]);
    $found = DB::table('document_slash_commands')->where('user_id', $owner->id)->count();
    $say('one command made six times', $round, $found === 1, $said, "{$found} command", 1);

    $a = $document();
    $emails = User::whereIn('id', array_slice($people, 1))->pluck('email')->all();
    $said = six('handover', ['people' => $same, 'documents' => array_fill(0, 6, $a->id), 'emails' => [...$emails, $emails[0]]]);
    $told = DB::table('audit_logs')->where('subject_id', $a->id)->where('action', 'document.owner_transferred')->count();
    $say('one document handed to five people', $round, $told === 1, $said, "{$told} handover", 1);

    $a = $document();
    $files->deleteObject($a->node()->firstOrFail(), $owner);
    $said = six('restore', ['people' => $same, 'documents' => array_fill(0, 6, $a->id)]);
    $back = Document::whereKey($a->id)->count() + Obj::where('objectable_type', 'document')->where('objectable_id', $a->id)->count();
    $told = DB::table('audit_logs')->where('subject_id', $a->id)->where('action', 'document.restored')->count();
    $say('one document taken out of the bin six times', $round, $back === 2 && $told === 1, $said, "back {$told} time", null);

    $new = $person();
    $said = six('join', ['people' => $same, 'team' => $team->id, 'email' => $new->email]);
    $found = DB::table('team_user')->where('team_id', $team->id)->where('user_id', $new->id)->count();
    $say('one invitation accepted six times', $round, $found === 1, $said, "{$found} member", null);

    $owner->forceFill(['infodot_user_uuid' => $own = (string) Str::uuid()])->save();
    $said = six('step', ['order' => ['source' => $source = 'process-step:'.Str::uuid(), 'title' => 'Race step', 'companyUuid' => $team->infodot_team_uuid, 'requestedBy' => $own, 'instructions' => null, 'assigneeUuid' => null, 'dueOn' => null, 'checklist' => [], 'link' => null, 'context' => null]]);
    $found = DB::table('docs_infodot_work')->where('source', $source)->count();
    $extra = Document::where('title', 'Race step')->where('team_id', $team->id)->count();
    $say('one InfoDot step sent six times', $round, $found === 1 && $extra === 1, $said, "{$found} step, {$extra} document", 6);

    $said = six('counts', ['people' => $same, 'document' => $a->id]);
    $sum = DB::table('sync_metrics')->where('document_id', $a->id)->pluck('count', 'kind')->map(fn ($c) => (int) $c)->all();
    $tabs = DB::table('document_presences')->where('document_id', $a->id)->count();
    $say('six counts added to one row', $round, ($sum['editor_open'] ?? 0) === 6 && ($sum['merge'] ?? 0) === 12 && $tabs === 1, $said, json_encode($sum).", {$tabs} tab", 6);

    // Somebody who leaves takes nothing of the company with them and leaves nothing without an owner.
    $leaver = User::findOrFail($people[1]);
    $a = $store->create($leaver, 'Of the leaver', $line('first'), ['team_id' => $team->id], $root);
    $said = six('leave', ['people' => array_fill(0, 6, $leaver->id), 'team' => $team->id, 'nodes' => [$root->id], 'documents' => array_fill(0, 6, $a->id)]);
    $stray = Document::where('team_id', $team->id)->whereNull('owner_id')->count();
    $say('an account deleted while its owner writes', $round, $stray === 0 && $leaver->fresh() === null, $said, ($leaver->fresh() === null ? 'gone' : 'still here').", {$stray} without an owner", null);

    $closer = $person();
    [$small] = $company($closer, 0);
    $said = six('close', ['people' => array_fill(0, 6, $closer->id), 'team' => $small->id, 'emails' => array_map(fn () => $person()->email, range(0, 5))]);
    $gone = $closer->fresh() === null;
    $members = DB::table('team_user')->where('team_id', $small->id)->count();
    $say('a company closed while people join it', $round, $gone ? $members === 0 && Team::find($small->id) === null : $members > 0, $said, ($gone ? 'closed' : 'kept').", {$members} members", null);
}
echo $bad === 0 ? "EVERY RACE CAME OUT RIGHT\n" : "{$bad} RACES WENT WRONG\n";
exit($bad === 0 ? 0 : 1);
