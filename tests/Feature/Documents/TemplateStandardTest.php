<?php

namespace Tests\Feature\Documents;

use App\Documents\Schema\DocumentSchema;
use App\Livewire\Documents\Index;
use App\Livewire\Documents\TemplateGallery;
use App\Models\DocumentTemplate;
use App\Models\User;
use App\Services\InfoDot\DocsWorkReceiver;
use Database\Seeders\DocumentTemplateSeeder;
use Database\Seeders\StarterTemplateSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The template standard (T1) and the built-in library: every built-in says what it is, who owns it, when it is next
 * reviewed, where it applies and which processes and stages it serves; the library reaches production through a
 * migration (the deploy runs no seeders) and running it again changes nothing.
 */
class TemplateStandardTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private const NEW_TEMPLATES = [
        'one-page-business-plan', 'standard-operating-procedure', 'company-policy-pack', 'job-description',
        'customer-service-procedure', 'business-continuity-plan', 'company-profile', 'sales-proposal', 'business-letter',
        'customer-terms-and-conditions',
    ];

    /** @var list<string> T6, Priority 2 */
    private const T6_TEMPLATES = [
        'capability-statement', 'employee-handbook', 'partnership-or-joint-venture-agreement', 'supplier-agreement',
        'meeting-agenda', 'press-release',
    ];

    /** @var list<string> customer acquisition C5 */
    private const C5_TEMPLATES = ['marketing-permission-request', 'sales-call-guide', 'introduction-request', 'referral-partner-agreement'];

    public function test_the_migration_published_the_library(): void
    {
        // RefreshDatabase ran every migration; nothing was seeded by hand.
        $keys = DocumentTemplate::where('is_global', true)->pluck('template_key')->all();

        foreach ([...self::NEW_TEMPLATES, 'monthly-production-report', 'safety-incident-report', 'board-memorandum', ...array_column(DocumentTemplateSeeder::TEMPLATES, 'key')] as $key) {
            $this->assertContains($key, $keys);
        }
        $this->assertSame(27, DocumentTemplate::where('is_global', true)->count());
        $this->assertSame(27, DocumentTemplate::where('status', 'published')->count(), 'built-ins are published, with no review step');
    }

    public function test_the_migration_can_run_twice(): void
    {
        $migration = require database_path('migrations/2026_12_16_000002_publish_the_built_in_template_library.php');
        $before = DocumentTemplate::orderBy('id')->get()->map->only(['id', 'template_key', 'updated_at', 'content'])->all();

        $general = require database_path('migrations/2026_12_19_000002_publish_the_missing_general_templates.php');

        $migration->up();
        $migration->up();
        $general->up();
        $general->up();

        $this->assertSame(27, DocumentTemplate::count());
        $this->assertEquals($before, DocumentTemplate::orderBy('id')->get()->map->only(['id', 'template_key', 'updated_at', 'content'])->all());
    }

    public function test_the_seeder_adopts_a_row_made_before_the_key_existed(): void
    {
        $old = DocumentTemplate::where('template_key', 'board-memorandum')->sole();
        $old->forceFill(['template_key' => null, 'status' => null, 'owner' => null])->save();

        $this->seed(StarterTemplateSeeder::class);

        $this->assertSame(27, DocumentTemplate::count(), 'found by name once, not made twice');
        $this->assertSame('board-memorandum', $old->fresh()->template_key);
        $this->assertSame('InfoDot library', $old->fresh()->owner);
    }

    public function test_every_global_built_in_carries_the_full_standard(): void
    {
        // The four general templates belong to no account; seeding again with one changes nothing.
        User::factory()->withPersonalTeam()->create();
        $this->seed(DocumentTemplateSeeder::class);

        $globals = DocumentTemplate::where('is_global', true)->get();
        $this->assertCount(27, $globals);

        foreach ($globals as $template) {
            $name = $template->name;
            $this->assertSame(Str::slug($name), $template->template_key, "{$name}: key");
            $this->assertNotEmpty($template->version, "{$name}: version");
            $this->assertContains($template->status, DocumentTemplate::STATUSES, "{$name}: status");
            $this->assertNotEmpty($template->owner, "{$name}: owner");
            $this->assertSame(in_array($template->template_key, self::C5_TEMPLATES, true) ? StarterTemplateSeeder::SCRIPTS_REVIEWED_ON : StarterTemplateSeeder::REVIEWED_ON, $template->reviewed_on?->toDateString(), "{$name}: reviewed");
            $this->assertSame($template->reviewed_on?->copy()->addMonths(12)->toDateString(), $template->review_due_on?->toDateString(), "{$name}: due in 12 months");
            $this->assertArrayHasKey((string) $template->jurisdiction, DocumentTemplate::JURISDICTIONS, "{$name}: jurisdiction");
            $this->assertNotEmpty($template->qa_status, "{$name}: QA");
            $this->assertIsArray($template->processes, "{$name}: processes");
            $this->assertIsArray($template->stages, "{$name}: stages");
            $this->assertEmpty(array_diff($template->stages, ['start', 'manage', 'grow']), "{$name}: stages are start, manage or grow");
            $this->assertFalse($template->sample_data, "{$name}: sample data");
        }
    }

    public function test_the_new_templates_carry_their_processes_stages_and_notices(): void
    {
        $byKey = DocumentTemplate::whereIn('template_key', self::NEW_TEMPLATES)->get()->keyBy('template_key');

        $this->assertSame(['writing-a-one-page-business-plan'], $byKey['one-page-business-plan']->processes);
        $this->assertSame(['handling-a-customer-complaint', 'answering-a-customer-enquiry'], $byKey['customer-service-procedure']->processes);
        $this->assertSame(['start', 'grow'], $byKey['sales-proposal']->stages);

        foreach (['company-policy-pack', 'job-description', 'customer-terms-and-conditions'] as $legal) {
            $this->assertSame('A starting point, not legal advice.', $byKey[$legal]->notice);
            $this->assertStringContainsString('A starting point, not legal advice.', strip_tags((string) $byKey[$legal]->content), 'the document made from it carries the line too');
        }
        foreach ($byKey as $key => $template) {
            $this->assertSame('InfoDot library', $template->owner);
            $this->assertSame('published', $template->status);
            if (! in_array($key, ['standard-operating-procedure', 'business-letter'], true)) {
                $this->assertSame('ZA', $template->jurisdiction, $key);
            }
        }
    }

    public function test_every_template_file_imports_as_valid_dot_doc_json_and_reads_plainly(): void
    {
        $seeder = app(StarterTemplateSeeder::class);
        $schema = app(DocumentSchema::class);

        foreach ([...StarterTemplateSeeder::TEMPLATES, ...DocumentTemplateSeeder::TEMPLATES] as $template) {
            $json = $seeder->json($template['file']);
            $this->assertSame([], $schema->validate($json), $template['file']);
            $this->assertSame($json, $schema->normalise($schema->ensureIds($json)), "{$template['file']}: nothing for the editor to repair");
            $this->assertSame($template['key'], Str::slug($template['name']), 'the key is the name as a slug, as InfoDot links name it');

            if (in_array($template['key'], [...self::NEW_TEMPLATES, ...self::T6_TEMPLATES, ...self::C5_TEMPLATES, ...array_column(DocumentTemplateSeeder::TEMPLATES, 'key')], true)) {
                $markdown = (string) file_get_contents(resource_path('templates/'.$template['file']));
                $this->assertDoesNotMatchRegularExpression('/[\x{2014}\x{2013}]/u', $markdown, "{$template['file']}: no long dashes");
                $this->assertStringNotContainsString('$', $markdown, "{$template['file']}: money is in rand");
                $this->assertDoesNotMatchRegularExpression('/\bfree\b/i', $markdown, "{$template['file']}: never says free");
                $this->assertDoesNotMatchRegularExpression('/^#.*\{\{/m', $markdown, "{$template['file']}: no variable in a heading (the outline shows it unresolved)");
            }
        }
    }

    public function test_the_t6_templates_are_published_with_their_processes_stages_and_notices(): void
    {
        $byKey = DocumentTemplate::where('is_global', true)->whereIn('template_key', self::T6_TEMPLATES)->get()->keyBy('template_key');
        $this->assertCount(6, $byKey);

        $this->assertSame(['bidding-for-a-government-tender', 'registering-on-the-central-supplier-database'], $byKey['capability-statement']->processes);
        $this->assertSame(['hiring-and-onboarding-an-employee'], $byKey['employee-handbook']->processes);
        $this->assertSame(['forming-a-partnership-or-joint-venture'], $byKey['partnership-or-joint-venture-agreement']->processes);
        $this->assertSame(['buying-from-a-supplier', 'opening-an-account-with-a-supplier'], $byKey['supplier-agreement']->processes);
        $this->assertSame(['running-the-weekly-staff-meeting', 'holding-board-and-shareholder-meetings'], $byKey['meeting-agenda']->processes);
        $this->assertSame([], $byKey['press-release']->processes);

        foreach (['employee-handbook', 'partnership-or-joint-venture-agreement', 'supplier-agreement'] as $legal) {
            $this->assertSame('A starting point, not legal advice.', $byKey[$legal]->notice);
            $this->assertSame('ZA', $byKey[$legal]->jurisdiction);
            $this->assertStringContainsString('A starting point, not legal advice.', strip_tags((string) $byKey[$legal]->content), 'the document made from it carries the line too');
        }
        $this->assertSame('any', $byKey['meeting-agenda']->jurisdiction);
        $this->assertSame('any', $byKey['press-release']->jurisdiction);

        foreach ($byKey as $template) {
            $this->assertSame('published', $template->status);
            $this->assertNotSame([], $template->stages);
        }
    }

    public function test_the_customer_acquisition_templates_name_their_process_and_keep_to_the_law_on_marketing(): void
    {
        $byKey = DocumentTemplate::where('is_global', true)->whereIn('template_key', self::C5_TEMPLATES)->get()->keyBy('template_key');
        $this->assertCount(4, $byKey);

        $this->assertSame(['asking-permission-to-send-marketing-messages'], $byKey['marketing-permission-request']->processes);
        $this->assertSame(['phoning-people-who-agreed-to-a-call'], $byKey['sales-call-guide']->processes);
        $this->assertSame(['asking-customers-for-introductions'], $byKey['introduction-request']->processes);
        $this->assertSame(['working-with-referral-partners'], $byKey['referral-partner-agreement']->processes);
        foreach (['marketing-permission-request', 'referral-partner-agreement'] as $legal) {
            $this->assertStringContainsString('A starting point, not legal advice.', strip_tags((string) $byKey[$legal]->content));
        }

        // Form 4 of the POPIA regulations (April 2025) names these: who asks, the goods or services, the way it is sent and the person's own yes.
        $request = (string) preg_replace('/\\s+/', ' ', strip_tags((string) $byKey['marketing-permission-request']->content));
        foreach (['Part A', 'Goods or services', 'How we would send it', 'Part B', 'give my permission', 'Signature', 'reply YES or NO', 'Ask each person once only'] as $part) {
            $this->assertStringContainsString($part, $request);
        }

        foreach ($byKey as $key => $template) {
            $markdown = (string) file_get_contents(resource_path("templates/{$key}.md"));
            $this->assertDoesNotMatchRegularExpression('/\\b(best|teams?|guarantee[ds]?)\\b/i', $markdown, "{$key}: plain words and no promises");
        }
    }

    public function test_the_project_proposal_budget_is_in_rand(): void
    {
        User::factory()->withPersonalTeam()->create();
        $this->seed(DocumentTemplateSeeder::class);
        $proposal = DocumentTemplate::where('template_key', 'project-proposal')->sole();

        $this->assertStringNotContainsString('$', (string) $proposal->content);
        $this->assertStringContainsString('Amount (R)', (string) $proposal->content);

        // A row already in a database from before is brought up to date by the migration's upgrade.
        $proposal->forceFill(['content' => '<h2>Budget</h2><ul><li>Personnel: $[amount]</li></ul>', 'content_json' => null, 'template_key' => null])->save();
        DocumentTemplateSeeder::upgradeExisting();
        $this->assertStringNotContainsString('$', (string) $proposal->fresh()->content);
        $this->assertSame(27, DocumentTemplate::count(), 'the upgrade never makes a template');
    }

    public function test_the_four_general_templates_are_rewritten_from_markdown_and_an_old_row_is_brought_up_to_date(): void
    {
        User::factory()->withPersonalTeam()->create();
        $this->seed(DocumentTemplateSeeder::class);

        // A row from before the rewrite: the thin HTML placeholder, with no Dot.Doc JSON.
        $notes = DocumentTemplate::where('template_key', 'meeting-notes')->sole();
        $notes->forceFill(['name' => 'Meeting Notes', 'content' => '<h1>Meeting Notes</h1><p>[Summary of discussion, decisions made, key points]</p>', 'content_json' => null])->save();

        // What the deploy runs: the migration's upgrade, which brings the old row up to date.
        (require database_path('migrations/2026_12_19_000001_publish_the_rewritten_general_templates.php'))->up();

        $byKey = DocumentTemplate::where('is_global', true)->whereIn('template_key', array_column(DocumentTemplateSeeder::TEMPLATES, 'key'))->get()->keyBy('template_key');
        $this->assertCount(4, $byKey);
        $this->assertSame(27, DocumentTemplate::count(), 'the rewrite makes no template');

        foreach ($byKey as $key => $template) {
            $this->assertIsArray($template->content_json, "{$key}: stored as Dot.Doc JSON");
            $this->assertNotNull($template->style_key, "{$key}: style");
            if ($key !== 'professional-resume') {
                $this->assertStringContainsString('"type":"variable"', (string) json_encode($template->content_json), "{$key}: its fields are field nodes, filled when a document is made");
            }
            $this->assertStringNotContainsString('[Summary of discussion', (string) $template->content, "{$key}: the thin placeholder is gone");
            $this->assertDoesNotMatchRegularExpression('/\\[(Your|Name|Date|Project Name|amount)[^\\]]*\\]/i', strip_tags((string) $template->content), "{$key}: no bracket placeholders");
        }

        $this->assertSame('Meeting notes', $byKey['meeting-notes']->name);
        $this->assertSame(['running-the-weekly-staff-meeting', 'holding-board-and-shareholder-meetings'], $byKey['meeting-notes']->processes);
        $this->assertSame('ZA', $byKey['project-proposal']->jurisdiction, 'budgets in rand');
        $this->assertSame(['grow'], $byKey['blog-post']->stages);
        $this->assertStringContainsString('Decided', strip_tags((string) $byKey['meeting-notes']->content));
    }

    public function test_the_four_general_templates_are_made_on_a_database_with_no_account(): void
    {
        // Live Docs: set up without this seeder, so the four were never there. RefreshDatabase ran every migration,
        // with no account in the database; take them away and run the new migration the way the deploy does.
        $this->assertSame(0, User::count());
        DocumentTemplate::whereIn('template_key', array_column(DocumentTemplateSeeder::TEMPLATES, 'key'))->delete();
        $this->assertNull(DocsWorkReceiver::builtIn('meeting-notes'), 'what live does today: the work order is refused');

        (require database_path('migrations/2026_12_19_000002_publish_the_missing_general_templates.php'))->up();

        $four = DocumentTemplate::whereIn('template_key', array_column(DocumentTemplateSeeder::TEMPLATES, 'key'))->get();
        $this->assertCount(4, $four);
        $this->assertSame(27, DocumentTemplate::count());
        foreach ($four as $template) {
            $this->assertTrue($template->is_global, "{$template->template_key}: built in");
            $this->assertNull($template->created_by, "{$template->template_key}: belongs to no account, like the starters");
            $this->assertSame('published', $template->status);
        }
        $this->assertSame('meeting-notes', DocsWorkReceiver::builtIn('meeting-notes')?->template_key, 'an InfoDot work order for meeting notes now finds it');

        $user = User::factory()->withPersonalTeam()->create();
        $this->assertCount(4, DocumentTemplate::visibleTo($user)->whereIn('id', $four->pluck('id'))->get(), 'every account sees them in the gallery');
    }

    public function test_a_retired_built_in_is_hidden_everywhere_and_team_templates_still_show(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $retired = DocumentTemplate::where('template_key', 'business-letter')->sole();
        $retired->forceFill(['status' => DocumentTemplate::RETIRED])->save();
        $own = DocumentTemplate::create(['name' => 'Our own letter', 'category' => 'letter', 'content' => '<p>x</p>', 'team_id' => $user->currentTeam->id, 'created_by' => $user->id]);

        $visible = DocumentTemplate::visibleTo($user)->pluck('id');
        $this->assertNotContains($retired->id, $visible);
        $this->assertContains($own->id, $visible, 'a template with no status is not retired');

        Livewire::actingAs($user)->test(TemplateGallery::class)->set('show', true)
            ->assertDontSee('Business letter')
            ->assertSee('Our own letter');
        $this->assertNull(DocsWorkReceiver::builtIn('business-letter'));
        Livewire::actingAs($user)->withQueryParams(['gallery' => 1, 'template' => 'business-letter'])->test(TemplateGallery::class)
            ->assertSet('suggestedId', null);
        $this->assertThrows(fn () => Livewire::actingAs($user)->test(TemplateGallery::class)->call('useTemplate', $retired->id), ModelNotFoundException::class);
        Livewire::actingAs($user)->test(Index::class)->call('openSmartSave')
            ->assertDontSee('<option value="'.$retired->id.'">', false);
    }

    public function test_the_gallery_shows_the_jurisdiction_and_the_notice(): void
    {
        $user = User::factory()->withPersonalTeam()->create();

        Livewire::actingAs($user)->test(TemplateGallery::class)->set('show', true)
            ->assertSee('Customer terms and conditions')
            ->assertSee('South Africa · A starting point, not legal advice.')
            ->assertSee('Policy');
    }
}
