<?php

namespace Tests\Feature;

use App\Models\AccessRequest;
use App\Models\Comment;
use App\Models\Document;
use App\Models\Team;
use App\Models\User;
use App\Support\EssentialCron;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Digital office O5: each company linked to InfoDot gets one complete report of what waits in its Dot.Docs documents (access requests,
 * open comment threads, public share links ending within a week) for the document's owner, with its card figures. The person asking
 * for access is never named, and no message or comment text is sent.
 */
class ReportActivityToInfoDotTest extends TestCase
{
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    private const COMPANY = '88888888-1111-4111-8111-111111111111';

    private const OWNER = '88888888-2222-4222-8222-222222222222';

    /** @var list<array<string, mixed>> */
    private array $reports = [];

    private bool $hubDown = false;

    private User $owner;

    private Team $acme;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'docs', 'dotconnect.hub' => self::HUB, 'dotconnect.secret' => Str::random(40)]);

        $this->owner = User::factory()->create(['infodot_user_uuid' => self::OWNER]);
        $this->acme = Team::forceCreate(['user_id' => $this->owner->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::COMPANY]);

        Http::fake([self::HUB.'/api/connect/v1/activity' => function (Request $request) {
            if ($this->hubDown) {
                return Http::response(null, 500);
            }
            $this->reports[] = $request->data();

            return Http::response(['saved' => count($request['items'])]);
        }]);
    }

    /** @param array<string, mixed> $attributes */
    private function document(string $title, array $attributes = [], ?Team $team = null): Document
    {
        return Document::factory()->create(['title' => $title, 'owner_id' => $this->owner->id, 'team_id' => ($team ?? $this->acme)->id, 'uuid' => (string) Str::uuid()] + $attributes);
    }

    private function comment(Document $document, ?int $parent = null, bool $resolved = false): Comment
    {
        return Comment::create(['document_id' => $document->id, 'user_id' => $this->owner->id, 'content' => 'The secret clause', 'parent_id' => $parent,
            'resolved_at' => $resolved ? now() : null]);
    }

    public function test_access_requests_open_comments_and_ending_links_go_to_the_documents_owner(): void
    {
        Carbon::setTestNow('2026-12-07 09:00');
        $stranger = User::factory()->create(['name' => 'Pat Stranger']);
        $contract = $this->document('Supply contract');
        $asked = AccessRequest::create(['document_id' => $contract->id, 'requester_id' => $stranger->id, 'message' => 'Please let me see the secret', 'status' => AccessRequest::PENDING, 'role' => 'viewer']);
        AccessRequest::create(['document_id' => $contract->id, 'requester_id' => $stranger->id, 'status' => AccessRequest::DECLINED, 'role' => 'viewer']);
        $open = $this->comment($contract);
        $this->comment($contract, $open->id);
        $this->comment($contract, null, true);
        $brochure = $this->document('Brochure', ['is_public' => true, 'share_expires_at' => '2026-12-10 12:00']);
        $this->document('Price list', ['is_public' => true, 'share_expires_at' => '2027-01-30 12:00']);

        $theirs = $this->document('Theirs', [], Team::forceCreate(['user_id' => $stranger->id, 'name' => 'Other', 'personal_team' => false]));
        AccessRequest::create(['document_id' => $theirs->id, 'requester_id' => $this->owner->id, 'status' => AccessRequest::PENDING, 'role' => 'viewer']);
        $this->comment($theirs);

        Carbon::setTestNow('2026-12-08 10:00');
        $this->artisan('docs:report-activity')->assertSuccessful();

        $this->assertCount(1, $this->reports, 'Only the linked company is reported');
        $report = $this->reports[0];
        $this->assertSame([self::COMPANY, true], [$report['company'], $report['complete']]);
        $items = collect($report['items'])->keyBy('id');
        $this->assertSame(['access-'.$asked->id, 'comments-'.$contract->id, 'link-'.$brochure->id], $items->keys()->all());

        $access = $items['access-'.$asked->id];
        $this->assertSame(['Access request: Supply contract', 'approval', 'high', 'person', self::OWNER], [$access['title'], $access['kind'], $access['priority'], $access['audience'], $access['person']]);
        $this->assertSame(route('documents.share', $contract->uuid), $access['url']);
        $this->assertSame('1 open comment: Supply contract', $items['comments-'.$contract->id]['title']);
        $link = $items['link-'.$brochure->id];
        $this->assertSame(['Share link ends: Brochure', 'due_soon', '2026-12-10', 'Ends 10 Dec'], [$link['title'], $link['kind'], $link['due'], $link['what']]);

        $wire = json_encode($report);
        foreach (['Pat Stranger', 'secret'] as $private) {
            $this->assertStringNotContainsString($private, $wire, 'No requester name, message or comment text is sent');
        }

        $this->assertSame(['Access requests' => 1, 'Open comments' => 1, 'Share links ending this week' => 1, 'Documents' => 3],
            collect($report['summary'])->pluck('count', 'label')->all());
    }

    public function test_nothing_is_sent_while_connect_is_off_and_an_unreachable_hub_does_not_fail_the_run(): void
    {
        config(['dotconnect.enabled' => false]);
        $this->artisan('docs:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports);

        config(['dotconnect.enabled' => true]);
        $this->hubDown = true;
        $this->artisan('docs:report-activity')->expectsOutputToContain('1 not reached')->assertSuccessful();
    }

    public function test_the_report_runs_hourly_and_keeps_running_under_essential_only_cron(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);
        EssentialCron::apply($schedule);

        $event = collect($schedule->events())->first(fn ($e) => str_contains((string) $e->command, 'docs:report-activity'));
        $this->assertNotNull($event, 'docs:report-activity is scheduled');
        $this->assertSame('35 * * * *', $event->expression);
        $this->assertTrue($event->filtersPass($this->app), 'It keeps running under essential-only');
    }
}
