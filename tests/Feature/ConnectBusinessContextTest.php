<?php

namespace Tests\Feature;

use App\Documents\DocumentStore;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Listeners\ApplyConnectEvent;
use App\Models\Document;
use App\Models\Team;
use App\Models\User;
use App\Sso\DocsProvisioner;
use Database\Seeders\DocumentStyleSeeder;
use Dot\Connect\Events\ConnectEventReceived;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * R-81: with Dot Connect on, a person's companies and roles in Dot.docs follow InfoDot while they work, and InfoDot's
 * changes arrive as events that make this app ask InfoDot again. Joining and leaving both go through the sync the
 * older sign-in uses (SyncTeamsFromInfoDot), so a company is left exactly one way and its owner never is. The
 * editor's sync poll never follows. With Connect off (the default) nothing is read and nothing changes.
 */
class ConnectBusinessContextTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    private FakeHub $hub;

    private User $user;

    /** @var list<string> every statement that changed the database while counting */
    private array $writes = [];

    private bool $counting = false;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            // The older company check and the shell's platform switcher are not what is tested here.
            'ecosystem.infodot.entitlement_check' => false,
            'ecosystem.infodot.platform' => 'docs',
            'ecosystem.infodot.secret' => Str::random(40),
            'ecosystem.infodot.redeem_url' => 'https://infodot.test/api/ecosystem/redeem',
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'docs',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        $this->hub = (new FakeHub)->install();
        // Anything else this app asks InfoDot (the shell's platform switcher) gets no answer, and nothing leaves the machine.
        Http::fake(['*' => Http::response('', 503)]);

        DB::listen(function ($query): void {
            if ($this->counting && preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
                $this->writes[] = $query->sql;
            }
        });

        $this->user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
    }

    // ---- helpers ---------------------------------------------------------------------------------

    /**
     * One company in InfoDot's answer about a person.
     *
     * @return array<string, mixed>
     */
    private function company(string $uuid, string $name, string $role, bool $allowed = true, bool $personal = false): array
    {
        return [
            'uuid' => $uuid, 'name' => $name, 'personal' => $personal, 'role' => $role, 'infodot_role' => $role === 'editor' ? 'member' : $role,
            'access' => ['allowed' => $allowed, 'reason' => $allowed ? null : 'not_activated'],
        ];
    }

    /**
     * What InfoDot says about the person from now on.
     *
     * @param  list<array<string, mixed>>  $companies
     */
    private function infodotSays(array $companies, ?string $active = null, string $status = 'active'): void
    {
        $this->hub->people[self::PERSON] = [
            'contract' => 1,
            'platform' => 'docs',
            'person' => ['uuid' => self::PERSON, 'status' => $status, 'name' => 'Ada'],
            'active_company_uuid' => $active,
            'companies' => $status === 'active' ? $companies : [],
        ];
    }

    private function open(): TestResponse
    {
        return $this->actingAs($this->user->fresh())->get(route('dashboard'));
    }

    /** A company that already exists here, owned by someone else, with the person in it. */
    private function memberOf(string $uuid, string $name, string $role = 'editor'): Team
    {
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => $name, 'personal_team' => false, 'infodot_team_uuid' => $uuid]);
        $team->users()->attach($this->user->id, ['role' => $role]);

        return $team;
    }

    private function role(Team $team): ?string
    {
        return DB::table('team_user')->where('team_id', $team->id)->where('user_id', $this->user->id)->value('role');
    }

    /** A document that belongs to the company, written by its owner. */
    private function documentIn(Team $team): Document
    {
        $this->seed(DocumentStyleSeeder::class);
        $owner = User::findOrFail($team->user_id);
        $owner->switchTeam($team);

        return app(DocumentStore::class)->create($owner->fresh(), 'Board pack');
    }

    private function poll(Document $document): TestResponse
    {
        return $this->actingAs($this->user->fresh())->postJson(route('documents.sync', $document->uuid), ['version' => 1, 'tab' => 'tab-a']);
    }

    /** @param  array<string, mixed>  $data */
    private function deliver(string $type, ?string $company, ?string $person, array $data = [], ?string $id = null): TestResponse
    {
        return $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'docs']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', [
                'id' => $id ?? (string) Str::uuid(), 'type' => $type, 'version' => 1, 'sequence' => (int) (microtime(true) * 1_000_000),
                'company_uuid' => $company, 'person_uuid' => $person, 'occurred_at' => now()->toIso8601String(), 'data' => $data,
            ]);
    }

    /** @return list<string> the statements that removed a membership row while $work ran */
    private function membershipRemovals(callable $work): array
    {
        $this->writes = [];
        $this->counting = true;
        $work();
        $this->counting = false;

        return array_values(array_filter($this->writes, fn (string $sql) => preg_match('/^\s*delete from ["`]team_user["`]/i', $sql) === 1));
    }

    // ---- off by default --------------------------------------------------------------------------

    public function test_the_switch_is_off_by_default_and_docs_names_itself_as_it_already_does_with_infodot(): void
    {
        $shipped = require base_path('packages/dot-connect/config/dotconnect.php');
        $own = require config_path('dotconnect.php');

        $this->assertFalse($shipped['enabled']);
        $this->assertArrayNotHasKey('enabled', $own);
        $this->assertSame('docs', $own['platform']);
        $this->assertStringContainsString('DOTCONNECT_ENABLED=false', (string) file_get_contents(base_path('.env.example')));
    }

    public function test_with_connect_off_infodot_is_never_asked_and_events_are_not_received(): void
    {
        config(['dotconnect.enabled' => false]);
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->open()->assertOk();

        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertNotFound();
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertFalse(Cache::has('dotconnect:applied:'.$this->user->id));
    }

    public function test_with_connect_off_the_central_sign_in_reads_no_context_and_joins_no_company(): void
    {
        config(['dotconnect.enabled' => false]);
        Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')], self::ACME);

        app(DocsProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame(0, $this->hub->hits['context']);
        $this->assertSame(0, $this->user->fresh()->teams()->count());
    }

    public function test_an_account_not_linked_to_infodot_is_left_alone(): void
    {
        $local = User::factory()->withPersonalTeam()->create();

        $this->actingAs($local)->get(route('dashboard'))->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_guest_is_left_alone(): void
    {
        $this->get(route('login'))->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_person_infodot_does_not_know_is_left_alone(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->open()->assertOk();

        $this->assertSame(1, $this->hub->hits['context']);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_the_context_is_followed_on_pages_and_livewire_before_the_company_check(): void
    {
        $router = app('router');
        $web = $router->getMiddlewareGroups()['web'];

        $this->assertContains(FollowBusinessContext::class, $web);
        // The company check is not in the web group: it is route middleware and a Livewire persistent middleware, and
        // both run after the group.
        $this->assertNotContains(EnsureCompanyEntitled::class, $web);

        foreach (['dashboard', 'documents.edit', 'profile.show'] as $name) {
            $stack = $router->gatherRouteMiddleware($router->getRoutes()->getByName($name));

            $this->assertContains(EnsureCompanyEntitled::class, $stack, $name);
            $this->assertLessThan(array_search(EnsureCompanyEntitled::class, $stack, true), array_search(FollowBusinessContext::class, $stack, true), $name);
        }

        $livewire = $router->getRoutes()->getByName('default.livewire.update') ?? $router->getRoutes()->getByName('livewire.update');
        $this->assertNotNull($livewire);
        $this->assertContains(FollowBusinessContext::class, $router->gatherRouteMiddleware($livewire));
    }

    // ---- following InfoDot during a session ------------------------------------------------------

    public function test_a_company_the_person_owns_in_infodot_appears_here_without_a_new_sign_in(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner')], self::ACME);

        $this->open()->assertOk();

        $team = Team::where('infodot_team_uuid', self::ACME)->first();
        $this->assertNotNull($team);
        $this->assertSame($this->user->id, $team->user_id);
        // During a session the person stays in the workspace they are working in.
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
    }

    public function test_someone_added_to_an_existing_company_joins_it_with_the_role_infodot_gives(): void
    {
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $document = $this->documentIn($team);
        $this->poll($document)->assertForbidden();
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')]);

        $this->open()->assertOk();

        $this->assertSame('admin', $this->role($team));
        $this->poll($document)->assertOk();
    }

    public function test_an_ordinary_member_never_creates_someone_elses_company(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
    }

    public function test_a_company_that_may_not_use_docs_is_not_created_and_keeps_its_members_where_they_are(): void
    {
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->user->switchTeam($globex);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner', allowed: false), $this->company(self::GLOBEX, 'Globex', 'viewer', allowed: false)]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
        $this->assertSame('editor', $this->role($globex));
        // Nobody is moved during a session: the company check says what happened to this workspace.
        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
    }

    public function test_someone_removed_in_infodot_loses_the_company_within_a_minute_and_lands_in_their_own_workspace(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $document = $this->documentIn($team);
        $this->user->switchTeam($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
        $this->poll($document)->assertOk();

        $this->infodotSays([]);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $person = $this->user->fresh();
        $this->assertFalse($person->belongsToTeam($team));
        $this->assertTrue($person->currentTeam->personal_team);
        // An editor that was open on the company's document is refused at its next poll, and the page too.
        $this->poll($document)->assertForbidden();
        $this->actingAs($this->user->fresh())->get(route('documents.edit', $document->uuid))->assertForbidden();
    }

    public function test_a_removal_goes_through_the_sign_in_syncs_own_revocation_exactly_once(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->company(self::GLOBEX, 'Globex', 'editor')]);

        $removals = $this->membershipRemovals(function (): void {
            $this->open()->assertOk();
            $this->open()->assertOk();
            $this->travel(61)->seconds();
            $this->open()->assertOk();
        });

        $this->assertCount(1, $removals);
        $this->assertFalse($this->user->fresh()->belongsToTeam($acme));
        $this->assertTrue($this->user->fresh()->belongsToTeam($globex));
        // Nothing but the membership goes: the company, its link to InfoDot and its other people stay.
        $this->assertSame(self::ACME, $acme->fresh()->infodot_team_uuid);
    }

    public function test_a_company_the_person_owns_here_is_never_left(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->user->switchTeam($team);
        $this->infodotSays([]);
        // The sync's own words for it: the existing path was taken, and it refused.
        Log::shouldReceive('warning')->once()->with('InfoDot no longer lists a company this person owns locally.', ['team_id' => $team->id, 'user_id' => $this->user->id]);

        $removals = $this->membershipRemovals(function (): void {
            $this->open()->assertOk();
            $this->open()->assertOk();
        });

        $this->assertSame([], $removals);
        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
    }

    public function test_a_role_changed_in_infodot_is_followed_and_an_unknown_role_only_reads(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'something_new')]);

        $this->open()->assertOk();

        $this->assertSame('viewer', $this->role($team));
    }

    public function test_a_renamed_company_is_renamed_here(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme Holdings', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_infodot_is_asked_once_a_minute_and_an_unchanged_answer_is_not_applied_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->assertSame(1, $this->hub->hits['context']);

        // A change made here by hand survives an unchanged answer: the sync did not run again.
        $team->users()->updateExistingPivot($this->user->id, ['role' => 'admin']);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $this->assertSame(2, $this->hub->hits['context']);
        $this->assertSame('admin', $this->role($team));
    }

    public function test_an_unchanged_answer_writes_nothing_to_the_database_or_the_session(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();
        $session = session()->all();

        // The page's own writes, with Connect out of the way...
        config(['dotconnect.enabled' => false]);
        $this->writes = [];
        $this->counting = true;
        $this->open()->assertOk();
        $without = $this->writes;

        // ...and the same page with Connect following an answer it has already applied.
        config(['dotconnect.enabled' => true]);
        $this->writes = [];
        $this->open()->assertOk();
        $this->counting = false;

        $this->assertSame($without, $this->writes);
        $this->assertSame($session, session()->all());
        $this->assertSame(1, $this->hub->hits['context']);
    }

    public function test_what_infodot_says_about_the_personal_workspace_is_kept_for_the_session(): void
    {
        $this->infodotSays([$this->company('99999999-9999-4999-8999-999999999999', 'Ada', 'owner', allowed: true, personal: true)]);

        $this->open()->assertOk()->assertSessionHas(EnsureCompanyEntitled::PERSONAL, true);
    }

    public function test_when_infodot_cannot_be_reached_the_person_carries_on_and_it_is_logged_once_a_minute(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->hub->down = true;
        $warnings = 0;
        Log::listen(function ($logged) use (&$warnings): void {
            $warnings += $logged->level === 'warning' && str_starts_with($logged->message, 'Dot Connect: the business context could not be read') ? 1 : 0;
        });

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->open()->assertOk();

        // One attempt and one line, not one per page.
        $this->assertCount(1, $this->hub->requests);
        $this->assertSame(1, $warnings);

        $this->travel(20)->minutes();
        $this->open()->assertOk();

        $this->assertCount(2, $this->hub->requests);
        $person = $this->user->fresh();
        $this->assertTrue($person->belongsToTeam($team));
        $this->assertSame($team->id, $person->current_team_id);
    }

    public function test_once_infodot_is_back_its_answer_is_followed_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;
        $this->open()->assertOk();

        $this->hub->down = false;
        $this->infodotSays([]);
        $this->open()->assertOk();
        $this->assertTrue($this->user->fresh()->belongsToTeam($team), 'InfoDot is left alone for a minute after it could not be reached');

        $this->travel(FollowBusinessContext::UNREACHABLE_SECONDS + 1)->seconds();
        $this->open()->assertOk();

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_person_infodot_has_suspended_is_signed_out(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');

        $this->open()->assertRedirect(route('login'));

        $this->assertGuest('web');
        $this->assertTrue($this->user->fresh()->belongsToTeam($team), 'suspension ends the session, it does not rewrite the company');
    }

    public function test_a_suspended_person_working_through_livewire_is_told_they_are_signed_out(): void
    {
        $this->infodotSays([], null, 'unverified');

        $this->actingAs($this->user->fresh())->withHeaders(['X-Livewire' => 'true'])->post('/livewire/update', [])->assertUnauthorized();

        $this->assertGuest('web');
    }

    // ---- the editor's sync poll ------------------------------------------------------------------

    public function test_the_sync_poll_and_the_other_machine_paths_never_follow(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $document = $this->documentIn($team);
        $this->infodotSays([]); // InfoDot no longer lists the company: a followed request would remove the person

        foreach (range(1, 5) as $_) {
            $this->poll($document)->assertOk()->assertJson(['changed' => false]);
        }
        $this->actingAs($this->user->fresh())->postJson(route('documents.sync-metrics', $document->uuid), [])->assertStatus(422);

        $this->assertSame([], $this->hub->requests);
        $this->assertFalse(Cache::has('dotconnect:applied:'.$this->user->id));
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));

        // The next ordinary request follows, and the poll after it is refused.
        $this->open()->assertOk();
        $this->poll($document)->assertForbidden();
    }

    public function test_the_sync_poll_does_not_wait_on_an_infodot_that_is_down(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $document = $this->documentIn($team);
        $this->hub->down = true;

        $this->poll($document)->assertOk();

        $this->assertSame([], $this->hub->requests);
    }

    public function test_quiet_polls_still_write_no_session_row_with_connect_on(): void
    {
        config(['session.driver' => 'database']);
        $this->app['session']->forgetDrivers();
        $team = $this->memberOf(self::ACME, 'Acme');
        $document = $this->documentIn($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        // A stored session signed in as the person, as SyncQuietSessionTest makes one.
        $id = Str::random(40);
        $store = $this->app['session']->driver();
        $store->setId($id);
        $store->start();
        $store->put(Auth::guard('web')->getName(), $this->user->getKey());
        $store->save();

        $poll = function () use ($id, $document): TestResponse {
            $this->app['session']->forgetDrivers();
            $this->app->forgetInstance('session.store');
            Auth::forgetGuards();
            $this->defaultCookies = [];

            return $this->withCredentials()->withCookie(config('session.cookie'), $id)
                ->postJson(route('documents.sync', $document->uuid), ['version' => 1, 'tab' => 'tab-a']);
        };

        $poll()->assertOk(); // stores what it must, once
        $this->travel(10)->seconds();
        $this->writes = [];
        $this->counting = true;
        foreach (range(1, 10) as $_) {
            $poll()->assertOk()->assertJson(['changed' => false]);
        }
        $this->counting = false;

        // Laravel's session lottery now and then deletes expired rows; that is not a write of this session.
        $this->assertSame([], array_values(array_filter($this->writes, fn (string $sql) => preg_match('/^\s*(insert into|update)\s+"sessions"/i', $sql) === 1)));
        $this->assertSame([], $this->hub->requests);
    }

    // ---- central sign-in -------------------------------------------------------------------------

    public function test_at_sign_in_the_person_joins_the_companies_infodot_lists_and_opens_in_the_one_they_are_working_in(): void
    {
        $acme = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $globex = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Globex', 'personal_team' => false, 'infodot_team_uuid' => self::GLOBEX]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor'), $this->company(self::GLOBEX, 'Globex', 'admin')], self::GLOBEX);

        app(DocsProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame('editor', $this->role($acme));
        $this->assertSame('admin', $this->role($globex));
        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
    }

    public function test_at_sign_in_the_answer_is_applied_even_when_it_is_the_one_applied_last(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')], self::ACME);
        $this->open()->assertOk();
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);

        app(DocsProvisioner::class)->afterSignIn($this->user->fresh(), ['sub' => self::PERSON]);

        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
    }

    // ---- arriving from InfoDot while already signed in here ----------------------------------------

    /** InfoDot's launch page posting its hand-over form here, as a browser does it. */
    private function arriveFromInfoDot(array $headers = ['Origin' => 'https://infodot.test']): TestResponse
    {
        config(['dotsso.enabled' => true, 'dotsso.allow_local_login' => false]);

        return $this->actingAs($this->user->fresh())->post('/auth/ecosystem', ['token' => 'not-read'], $headers);
    }

    public function test_someone_already_signed_in_who_opens_docs_from_infodot_lands_in_the_company_they_are_working_in(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $globex = $this->memberOf(self::GLOBEX, 'Globex', 'admin');
        $this->user->switchTeam($acme);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor'), $this->company(self::GLOBEX, 'Globex', 'admin')], self::GLOBEX);

        $this->arriveFromInfoDot()->assertRedirect(route('dotsso.login'));

        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
    }

    public function test_a_form_posted_from_another_site_never_moves_a_signed_in_person_to_another_company(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->memberOf(self::GLOBEX, 'Globex', 'admin');
        $this->user->switchTeam($acme);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor'), $this->company(self::GLOBEX, 'Globex', 'admin')], self::GLOBEX);

        $this->arriveFromInfoDot(['Origin' => 'https://elsewhere.test'])->assertRedirect(route('dotsso.login'));

        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
    }

    public function test_an_arrival_from_infodot_still_opens_docs_when_infodot_cannot_be_asked(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($acme);
        $this->hub->down = true;

        $this->arriveFromInfoDot()->assertRedirect(route('dotsso.login'));

        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
    }

    public function test_sign_in_still_completes_when_infodot_cannot_be_asked(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;

        app(DocsProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
    }

    // ---- events from InfoDot ---------------------------------------------------------------------

    public function test_an_event_is_applied_once(): void
    {
        $listeners = Event::getRawListeners()[ConnectEventReceived::class] ?? [];

        $this->assertSame([ApplyConnectEvent::class.'@handle'], $listeners);
    }

    public function test_a_removal_event_asks_infodot_now_and_the_person_leaves_at_once(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $document = $this->documentIn($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();

        $this->infodotSays([]);
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk()->assertExactJson(['status' => 'accepted']);

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        // No page was opened in between: the open editor's very next poll is refused.
        $this->flushHeaders();
        $this->poll($document)->assertForbidden();
    }

    public function test_an_event_delivered_twice_is_applied_once(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);
        $id = (string) Str::uuid();

        $removals = $this->membershipRemovals(function () use ($id): void {
            $this->deliver('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'accepted']);
            $this->deliver('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'duplicate']);
            // The same change under a new id (InfoDot sent it again after a failure it only thought it had).
            $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();
        });

        $this->assertCount(1, $removals);
        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $this->assertSame(1, DB::table('dotconnect_events')->where('event_id', $id)->count());
    }

    public function test_a_removal_event_infodot_does_not_bear_out_removes_nobody(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_removal_event_never_detaches_the_companys_owner_here(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([]);

        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertTrue($this->user->fresh()->ownsTeam($team->fresh()));
    }

    public function test_an_added_or_role_change_event_is_followed_at_once(): void
    {
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);

        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->deliver('member.added', self::ACME, self::PERSON, ['role' => 'editor'])->assertOk();
        $this->assertSame('editor', $this->role($team));

        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')]);
        $this->deliver('member.role_changed', self::ACME, self::PERSON, ['role' => 'admin'])->assertOk();
        $this->assertSame('admin', $this->role($team));
    }

    public function test_an_event_that_cannot_be_checked_with_infodot_is_refused_so_it_is_sent_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $jwt = $this->hub->pass(['aud' => 'docs']);
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'company.updated', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::GLOBEX, 'occurred_at' => now()->toIso8601String()])
            ->assertOk(); // the signing key is now held

        $this->hub->down = true;
        $id = (string) Str::uuid();
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => $id, 'type' => 'member.removed', 'version' => 1, 'sequence' => 2, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertStatus(500);

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertDatabaseMissing('dotconnect_events', ['event_id' => $id]);
    }

    public function test_a_renamed_company_arrives_as_an_event(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliver('company.updated', self::ACME, null, ['name' => 'Acme Holdings', 'changed' => ['name']])->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_an_event_about_a_company_or_person_unknown_here_is_accepted_and_changes_nothing(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliver('member.removed', self::ACME, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb')->assertOk();
        $this->deliver('company.updated', self::GLOBEX, null, ['name' => 'Globex'])->assertOk();
        $this->deliver('company.closed', self::ACME, null)->assertOk();

        $this->assertSame('editor', $this->role($team));
        $this->assertSame(self::ACME, $team->fresh()->infodot_team_uuid);
        $this->assertSame(0, Team::where('infodot_team_uuid', self::GLOBEX)->count());
    }

    public function test_only_infodot_may_deliver_events(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'docs', 'azp' => 'files']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'member.removed', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertForbidden();
        $this->flushHeaders()->postJson('/api/connect/v1/events', [])->assertUnauthorized();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }
}
