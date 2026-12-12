<?php

namespace Tests\Feature;

use App\Models\Comment;
use App\Models\Document;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * GET /api/connect/v1/summary: counts of a business's documents for a person in it, never a document.
 */
class ConnectDocsSummaryTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const OWNER = '22222222-2222-4222-8222-222222222222';

    private const STRANGER = '55555555-5555-4555-8555-555555555555';

    private FakeHub $hub;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['ecosystem.infodot.entitlement_check' => false, 'dotconnect.enabled' => true, 'dotconnect.platform' => 'docs', 'dotconnect.hub' => FakeHub::URL, 'dotconnect.secret' => Str::random(40)]);
        $this->hub = (new FakeHub)->install();

        $owner = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::OWNER]);
        $team = Team::factory()->create(['user_id' => $owner->id, 'personal_team' => false, 'infodot_team_uuid' => self::COMPANY]);
        $stranger = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::STRANGER]);

        $doc = fn (array $at = []) => Document::factory()->create($at + ['owner_id' => $owner->id, 'team_id' => $team->id, 'title' => 'Secret pricing memo']);
        $draft = $doc();
        $doc(['review_state' => 'final']);
        $old = $doc();
        $old->forceFill(['updated_at' => now()->subDays(60)])->saveQuietly();
        Document::factory()->create(['owner_id' => $stranger->id, 'team_id' => $stranger->personalTeam()->id]);

        Comment::query()->create(['document_id' => $draft->id, 'user_id' => $owner->id, 'content' => 'Fix the price']);
        Comment::query()->create(['document_id' => $draft->id, 'user_id' => $owner->id, 'content' => 'Done', 'resolved_at' => now()]);
    }

    private function ask(string $person, string $use = 'on_behalf')
    {
        $claims = ['aud' => 'docs', 'azp' => 'brain', 'sub' => $use === 'service' ? 'platform:brain' : $person, 'use' => $use, 'role' => 'owner', 'scope' => 'summary.read']
            + ($use === 'service' ? [] : ['company' => self::COMPANY]);

        return $this->withToken($this->hub->pass($claims))->getJson('/api/connect/v1/summary'.($use === 'service' ? '?company='.self::COMPANY : ''));
    }

    public function test_a_person_in_the_business_gets_counts_and_never_a_document(): void
    {
        $response = $this->ask(self::OWNER)->assertOk()->assertJsonPath('company_uuid', self::COMPANY);

        $this->assertSame([
            'documents' => 3, 'documents_final' => 1, 'documents_not_final_yet' => 2, 'documents_changed_in_the_last_30_days' => 2, 'open_comments' => 1,
        ], $response->json('summary'));
        $this->assertStringNotContainsString('Secret pricing', $response->getContent());
        $this->assertStringNotContainsString('Fix the price', $response->getContent());
    }

    public function test_nobody_outside_the_business_and_no_platform_acting_as_itself_gets_counts(): void
    {
        $this->ask(self::STRANGER)->assertNotFound();
        $this->ask(self::OWNER, 'service')->assertNotFound();
    }
}
