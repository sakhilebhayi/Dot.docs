<?php

namespace Tests\Feature\Documents;

use App\Livewire\Documents\TemplateGallery;
use App\Models\DocumentTemplate;
use App\Models\Team;
use App\Models\User;
use App\Services\InfoDot\CompanyJourney;
use Database\Seeders\DocumentStyleSeeder;
use Database\Seeders\StarterTemplateSeeder;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Connected template library, owner decision 13 December 2026: InfoDot sends the company's journey stage, and the gallery
 * shows a few built-in templates for that stage first, with the reason. Only for a company the person may use here.
 */
class ForYourBusinessTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const PERSON = '22222222-2222-4222-8222-222222222222';

    private FakeHub $hub;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed([DocumentStyleSeeder::class, StarterTemplateSeeder::class]);

        config([
            'ecosystem.infodot.entitlement_check' => false,
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'docs',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);
        $this->hub = (new FakeHub)->install();

        $this->owner = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
        $team = Team::factory()->create(['user_id' => $this->owner->id, 'personal_team' => false, 'name' => 'Northwind', 'infodot_team_uuid' => self::COMPANY]);
        $this->owner->forceFill(['current_team_id' => $team->id])->save();
    }

    /** @param  array<string, mixed>|null  $journey */
    private function says(?array $journey, bool $allowed = true): void
    {
        $profile = ['trading_name' => 'Northwind Traders'] + ($journey === null ? [] : ['journey' => $journey]);

        $this->hub->people[self::PERSON] = [
            'contract' => 1, 'platform' => 'docs',
            'person' => ['uuid' => self::PERSON, 'status' => 'active', 'name' => 'Olu'],
            'active_company_uuid' => self::COMPANY,
            'companies' => [['uuid' => self::COMPANY, 'name' => 'Northwind', 'personal' => false, 'role' => 'owner', 'infodot_role' => 'owner',
                'access' => ['allowed' => $allowed, 'reason' => $allowed ? null : 'not_activated'], ...($allowed ? ['profile' => $profile] : [])]],
        ];
        Cache::flush();
    }

    /** @return list<string> the built-ins for a stage, those for that stage alone first, then by name */
    private function expectedFor(string $stage): array
    {
        return DocumentTemplate::where('is_global', true)->get()
            ->filter(fn (DocumentTemplate $t) => in_array($stage, (array) $t->stages, true))
            ->sortBy([fn ($a, $b) => count((array) $a->stages) <=> count((array) $b->stages), fn ($a, $b) => strcmp($a->name, $b->name)])
            ->take(TemplateGallery::FOR_YOUR_BUSINESS)->pluck('name')->values()->all();
    }

    public function test_the_row_shows_the_templates_for_the_companys_stage_with_the_reason(): void
    {
        $this->says(['stage' => 'manage', 'stage_name' => 'Manage', 'level' => 5, 'level_name' => 'Improving performance']);
        $expected = $this->expectedFor('manage');
        $this->assertCount(3, $expected);

        $gallery = Livewire::actingAs($this->owner)->test(TemplateGallery::class)->set('show', true);

        $this->assertSame($expected, $gallery->instance()->forYourBusiness->pluck('name')->all());
        $gallery->assertSee('For your business')
            ->assertSee('Your business is in the Manage stage on InfoDot, level 5: Improving performance.')
            ->assertSee('These templates are made for running the business well every day.')
            ->assertSeeInOrder(['For your business', ...$expected, 'Every template']);
    }

    public function test_each_stage_brings_its_own_templates(): void
    {
        $this->says(['stage' => 'start', 'stage_name' => 'Start', 'level' => 1, 'level_name' => 'Business foundations']);
        $start = Livewire::actingAs($this->owner)->test(TemplateGallery::class)->instance()->forYourBusiness;

        $this->says(['stage' => 'grow', 'stage_name' => 'Grow', 'level' => 6, 'level_name' => 'Expansion and long-term growth']);
        $grow = Livewire::actingAs($this->owner)->test(TemplateGallery::class)->instance()->forYourBusiness;

        $this->assertSame($this->expectedFor('start'), $start->pluck('name')->all());
        $this->assertSame($this->expectedFor('grow'), $grow->pluck('name')->all());
        $this->assertTrue($start->every(fn (DocumentTemplate $t) => in_array('start', $t->stages, true)));
        $this->assertNotSame($start->pluck('id')->all(), $grow->pluck('id')->all());
    }

    public function test_no_row_without_a_stage_from_infodot(): void
    {
        $this->says(null);
        Livewire::actingAs($this->owner)->test(TemplateGallery::class)->set('show', true)->assertDontSee('For your business');

        $this->says(['stage' => 'somewhere-else', 'level' => 9]);
        $this->assertNull(app(CompanyJourney::class)->for($this->owner, $this->owner->currentTeam));

        config(['dotconnect.enabled' => false]);
        Cache::flush();
        $this->assertNull(app(CompanyJourney::class)->for($this->owner, $this->owner->currentTeam));
    }

    public function test_no_row_for_a_company_the_person_may_not_use_here(): void
    {
        $this->says(null, allowed: false);

        $this->assertNull(app(CompanyJourney::class)->for($this->owner, $this->owner->currentTeam));
        Livewire::actingAs($this->owner)->test(TemplateGallery::class)->set('show', true)->assertDontSee('For your business');
    }

    public function test_the_row_steps_aside_while_searching_or_filtering(): void
    {
        $this->says(['stage' => 'manage', 'stage_name' => 'Manage', 'level' => 3, 'level_name' => 'Running the business']);

        Livewire::actingAs($this->owner)->test(TemplateGallery::class)->set('show', true)
            ->assertSee('For your business')
            ->set('search', 'letter')->assertDontSee('For your business')
            ->set('search', '')->set('activeCategory', 'report')->assertDontSee('For your business');
    }

    public function test_a_retired_built_in_is_not_offered(): void
    {
        $this->says(['stage' => 'manage', 'stage_name' => 'Manage', 'level' => 3, 'level_name' => 'Running the business']);
        $first = DocumentTemplate::where('name', $this->expectedFor('manage')[0])->firstOrFail();
        $first->update(['status' => DocumentTemplate::RETIRED]);

        $names = Livewire::actingAs($this->owner)->test(TemplateGallery::class)->instance()->forYourBusiness->pluck('name')->all();

        $this->assertNotContains($first->name, $names);
        $this->assertCount(3, $names);
    }
}
