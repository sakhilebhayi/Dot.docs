<?php

namespace Tests\Feature;

use App\Livewire\Documents\DocumentSettings;
use App\Models\AuditLog;
use App\Models\DocsInfoDotWork;
use App\Models\Document;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\DocumentStyleSeeder;
use Database\Seeders\StarterTemplateSeeder;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Work contract 0.4.2 in Dot.docs (actionable workflows W2): a process step in InfoDot becomes one document here, blank
 * with the step's instructions and checklist or started from a built-in template, owned by the person the step is given
 * to, filed in the business. It is finished only when someone marks it final, and InfoDot hears about every change that
 * matters to the step.
 */
class InfoDotProcessDocumentTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const OWNER = '22222222-2222-4222-8222-222222222222';

    private const WRITER = '33333333-3333-4333-8333-333333333333';

    private const READER = '44444444-4444-4444-8444-444444444444';

    private FakeHub $hub;

    private Team $team;

    private User $owner;

    private User $writer;

    private string $source;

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

        $this->owner = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::OWNER]);
        $this->team = Team::factory()->create(['user_id' => $this->owner->id, 'personal_team' => false, 'name' => 'Northwind', 'infodot_team_uuid' => self::COMPANY]);
        $this->owner->forceFill(['current_team_id' => $this->team->id])->save();

        $this->writer = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::WRITER]);
        $this->team->users()->attach($this->writer, ['role' => 'editor']);
        $reader = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::READER]);
        $this->team->users()->attach($reader, ['role' => 'viewer']);

        $this->says(self::OWNER, 'Olu', 'owner');
        $this->says(self::WRITER, 'Thandi', 'editor');
        $this->says(self::READER, 'Ravi', 'viewer');
        $this->source = 'infodot:process-step:'.Str::uuid();
    }

    /** What InfoDot says about a person in Northwind. */
    private function says(string $uuid, string $name, string $role): void
    {
        $this->hub->people[$uuid] = [
            'contract' => 1, 'platform' => 'docs',
            'person' => ['uuid' => $uuid, 'status' => 'active', 'name' => $name, 'email' => Str::lower($name).'@example.test', 'email_verified' => true],
            'active_company_uuid' => self::COMPANY,
            'companies' => [['uuid' => self::COMPANY, 'name' => 'Northwind', 'personal' => false, 'role' => $role, 'infodot_role' => $role === 'owner' ? 'owner' : 'member',
                'access' => ['allowed' => true, 'reason' => null]]],
        ];
    }

    /** @param  array<string, mixed>  $order */
    private function send(string $for = self::OWNER, array $order = [], string $company = self::COMPANY): TestResponse
    {
        $pass = $this->hub->pass(['aud' => 'docs', 'sub' => $for, 'use' => 'on_behalf', 'company' => $company, 'role' => 'owner', 'scope' => 'work.create']);

        return $this->withToken($pass)->postJson('/api/connect/v1/work', array_filter($order + [
            'source' => $this->source,
            'kind' => 'document',
            'title' => 'Write the returns policy',
            'instructions' => "Say how long customers have to return goods.\nSay who pays for postage.",
            'checklist' => ['Check the Consumer Protection Act', 'Agree it with the owner'],
            'assignee' => self::WRITER,
            'link' => 'https://infodot.test/business/x/processes/runs/1#step-2',
            'context' => 'Handling returns and refunds (step 1)',
        ], fn ($value) => $value !== null));
    }

    private function document(): Document
    {
        return Document::withTrashed()->latest('id')->firstOrFail();
    }

    public function test_a_step_makes_one_blank_document_with_its_instructions_and_checklist(): void
    {
        $first = $this->send()->assertCreated()->assertJson(['source' => $this->source, 'status' => 'open']);
        $this->send()->assertCreated();

        $this->assertSame(1, Document::count(), 'A step sent twice makes one document.');
        $this->assertSame(1, DocsInfoDotWork::count());

        $document = $this->document();
        $this->assertSame('Write the returns policy', $document->title);
        $this->assertSame($this->team->id, $document->team_id, 'Made in the business the step belongs to.');
        $this->assertSame($this->writer->id, $document->owner_id, 'It belongs to the person the step is given to.');
        $this->assertSame('draft', $document->review_state);
        $this->assertStringContainsString('Say who pays for postage.', (string) $document->search_text);
        $this->assertStringContainsString('taskItem', json_encode($document->content_json) ?: '');
        $this->assertNotNull($document->node()->first(), 'Filed in the business library.');
        $first->assertJson(['ref' => $document->uuid, 'url' => route('documents.edit', $document->uuid)]);
    }

    public function test_a_step_can_start_from_a_built_in_template(): void
    {
        $this->send(order: ['kind' => 'board-memorandum'])->assertCreated();

        $document = $this->document();
        $this->assertSame('executive', $document->style_key, 'The template\'s own style comes with it.');
        $this->assertSame('Write the returns policy', $document->title);
    }

    public function test_marking_it_final_finishes_the_step_and_back_to_draft_opens_it_again(): void
    {
        $this->send()->assertCreated();
        $document = $this->document();

        Livewire::actingAs($this->writer)->test(DocumentSettings::class, ['uuid' => $document->uuid])
            ->assertSee('Marking it final ticks that step there.')->assertSee('Help with this step')->assertSee($this->help(), false)
            ->call('markFinal');
        app()->terminate();

        $done = end($this->hub->workUpdates);
        $this->assertSame($this->source, $done['source']);
        $this->assertSame('done', $done['status']);
        $this->assertSame(self::WRITER, $done['done_by']);
        $this->assertNotNull($done['done_at']);
        $this->assertSame(1, AuditLog::where('action', 'document.finalised')->count());

        Livewire::actingAs($this->writer)->test(DocumentSettings::class, ['uuid' => $document->uuid])->call('markDraft');
        app()->terminate();

        $this->assertSame('open', end($this->hub->workUpdates)['status']);
        $this->assertNull($document->fresh()?->finalised_by);
        $this->assertSame(1, AuditLog::where('action', 'document.reopened')->count());
    }

    public function test_someone_who_may_only_read_cannot_mark_it_final(): void
    {
        $this->send()->assertCreated();
        $reader = User::where('infodot_user_uuid', self::READER)->firstOrFail();

        Livewire::actingAs($reader)->test(DocumentSettings::class, ['uuid' => $this->document()->uuid])->assertForbidden();
        $this->assertSame('draft', $this->document()->review_state);
    }

    public function test_binning_the_document_hands_the_step_back(): void
    {
        $this->send()->assertCreated();

        $this->document()->delete();
        app()->terminate();

        $this->assertSame('cancelled', end($this->hub->workUpdates)['status']);
    }

    public function test_refusals_make_nothing(): void
    {
        $this->send(self::READER)->assertStatus(422)->assertJsonPath('reason', 'not_allowed');
        $this->send(order: ['assignee' => self::READER])->assertStatus(422)->assertJsonPath('reason', 'assignee_not_allowed');
        $this->send(order: ['assignee' => '55555555-5555-4555-8555-555555555555'])->assertStatus(422)->assertJsonPath('reason', 'assignee_not_in_company');
        $this->send(order: ['kind' => 'no-such-template'])->assertStatus(422)->assertJsonPath('reason', 'kind_unknown');
        $this->send(company: '99999999-9999-4999-8999-999999999999')->assertStatus(422)->assertJsonPath('reason', 'company_not_here');

        $this->assertSame(0, Document::count());
        $this->assertSame(0, DocsInfoDotWork::count());
    }

    public function test_with_nobody_named_the_document_belongs_to_whoever_started_the_run(): void
    {
        $this->send(order: ['assignee' => null, 'kind' => null])->assertCreated();

        $this->assertSame($this->owner->id, $this->document()->owner_id);
    }

    public function test_the_status_check_answers_for_this_business_only(): void
    {
        $this->send()->assertCreated();
        $pass = $this->hub->pass(['aud' => 'docs', 'scope' => 'work.read']);

        $this->withToken($pass)->postJson('/api/connect/v1/work/status', ['company' => self::COMPANY, 'sources' => [$this->source]])
            ->assertOk()->assertJsonPath("work.{$this->source}.status", 'open');
        $this->withToken($pass)->postJson('/api/connect/v1/work/status', ['company' => '99999999-9999-4999-8999-999999999999', 'sources' => [$this->source]])
            ->assertOk()->assertJsonPath('work', []);
    }

    public function test_only_a_step_from_infodot_has_help(): void
    {
        $this->send()->assertCreated();
        $work = DocsInfoDotWork::where('source', $this->source)->firstOrFail();
        $this->assertSame($this->help(), $work->stepHelpUrl());

        foreach ([['link' => null], ['link' => 'http://infodot.test/x'], ['link' => 'javascript:alert(1)'], ['source' => 'brain:action:'.Str::uuid()]] as $change) {
            $this->assertNull((clone $work)->forceFill($change)->stepHelpUrl());
        }
    }

    private function help(): string
    {
        return 'https://infodot.test/steps/'.Str::afterLast($this->source, ':').'/help';
    }
}
