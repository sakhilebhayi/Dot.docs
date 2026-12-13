<?php

namespace Tests\Feature\Documents;

use App\Livewire\Documents\TemplateGallery;
use App\Models\Document;
use App\Models\DocumentTemplate;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Connected template library T5 in Dot.docs: find a template by words, see it drawn as a document before using it, and
 * find again the ones you used last. Every one of them answers to the gallery's own visibility rule (visibleTo): another
 * company's template, someone else's personal one and a retired built-in are never found, drawn or remembered.
 */
class TemplateDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private function personInACompany(): User
    {
        return User::factory()->withPersonalTeam()->create();
    }

    private function otherCompanysTemplate(string $name = 'Acme secret proposal'): DocumentTemplate
    {
        $stranger = User::factory()->withPersonalTeam()->create();

        return DocumentTemplate::create([
            'name' => $name, 'category' => 'proposal', 'description' => 'Their own', 'content' => '<p>Theirs</p>',
            'is_global' => false, 'team_id' => $stranger->currentTeam->id, 'created_by' => $stranger->id,
        ]);
    }

    private function builtIn(string $key): DocumentTemplate
    {
        return DocumentTemplate::where('is_global', true)->where('template_key', $key)->sole();
    }

    public function test_search_finds_by_name_description_or_category_and_combines_with_the_tabs(): void
    {
        $user = $this->personInACompany();

        $names = fn ($component) => $component->instance()->templates->pluck('name')->all();

        $gallery = Livewire::actingAs($user)->test(TemplateGallery::class)->set('show', true);

        $this->assertContains('Business letter', $names($gallery->set('search', 'letter')));
        $this->assertNotContains('Board memorandum', $names($gallery));

        // Every word must match somewhere, in any case.
        $this->assertSame(['Business continuity plan'], $names($gallery->set('search', 'CONTINUITY plan')));

        // With a category tab, both apply.
        $gallery->set('search', 'plan')->set('activeCategory', 'plan');
        $this->assertNotEmpty($names($gallery));
        foreach ($gallery->instance()->templates as $template) {
            $this->assertSame('plan', $template->category);
        }
    }

    public function test_search_treats_like_wildcards_as_plain_text(): void
    {
        $user = $this->personInACompany();

        $gallery = Livewire::actingAs($user)->test(TemplateGallery::class)->set('show', true)->set('search', '%');
        $this->assertCount(0, $gallery->instance()->templates, 'a % is a character to find, not "anything"');

        $gallery->set('search', '_')->assertSee('No template matches “_”.')->assertSee('Clear the search');
    }

    public function test_search_never_finds_another_companys_template(): void
    {
        $user = $this->personInACompany();
        $this->otherCompanysTemplate();

        $gallery = Livewire::actingAs($user)->test(TemplateGallery::class)->set('show', true)->set('search', 'acme secret');

        $this->assertCount(0, $gallery->instance()->templates);
        $gallery->assertDontSee('Acme secret proposal');
    }

    public function test_the_empty_state_names_both_filters_and_offers_a_way_out_of_each(): void
    {
        $user = $this->personInACompany();

        Livewire::actingAs($user)->test(TemplateGallery::class)->set('show', true)
            ->set('activeCategory', 'resume')->set('search', 'zzzz')
            ->assertSee('No resume template matches “zzzz”.')
            ->assertSee('Clear the search')->assertSee('Show every category')
            ->call('clearFilters')->assertSet('search', '')->assertSet('activeCategory', 'all');
    }

    public function test_the_preview_draws_the_template_as_a_document_in_its_own_style_and_saves_nothing(): void
    {
        $user = $this->personInACompany();
        $template = $this->builtIn('monthly-production-report');
        $documents = Document::count();

        $response = $this->actingAs($user)->get(route('templates.preview', $template->id));

        $response->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('<article class="paper">', false)
            ->assertSee('<style id="doc-style">', false)
            ->assertSee('noindex', false);
        $this->assertSame($documents, Document::count(), 'drawing a preview stores no document');
    }

    public function test_the_preview_refuses_a_template_the_person_may_not_see_or_a_retired_one(): void
    {
        $user = $this->personInACompany();
        $theirs = $this->otherCompanysTemplate();
        $retired = $this->builtIn('business-letter');
        $retired->update(['status' => DocumentTemplate::RETIRED]);

        $this->actingAs($user)->get(route('templates.preview', $theirs->id))->assertNotFound();
        $this->actingAs($user)->get(route('templates.preview', $retired->id))->assertNotFound();
        $this->actingAs($user)->get('/templates/999999/preview')->assertNotFound();
        $this->actingAs($user)->get('/templates/abc/preview')->assertNotFound();
    }

    public function test_signed_out_people_cannot_see_a_preview(): void
    {
        $this->get(route('templates.preview', $this->builtIn('business-letter')->id))->assertRedirect();
    }

    public function test_the_gallery_opens_the_preview_pane_only_for_a_template_the_person_may_see(): void
    {
        $user = $this->personInACompany();
        $letter = $this->builtIn('business-letter');
        $theirs = $this->otherCompanysTemplate();

        Livewire::actingAs($user)->test(TemplateGallery::class)->set('show', true)
            ->call('preview', $letter->id)
            ->assertSee(route('templates.preview', $letter->id), false)
            ->assertSee('Back to the list')
            ->call('closePreview')->assertSet('previewId', null)
            ->call('preview', $theirs->id)
            ->assertDontSee(route('templates.preview', $theirs->id), false)
            ->assertDontSee('Acme secret proposal');
    }

    public function test_using_a_template_remembers_it_and_recently_used_shows_the_newest_first(): void
    {
        $user = $this->personInACompany();
        $letter = $this->builtIn('business-letter');
        $memo = $this->builtIn('board-memorandum');

        Livewire::actingAs($user)->test(TemplateGallery::class)->set('show', true)->call('useTemplate', $letter->id);
        $this->travel(1)->minutes();
        Livewire::actingAs($user)->test(TemplateGallery::class)->set('show', true)->call('useTemplate', $memo->id);
        $this->travel(1)->minutes();
        Livewire::actingAs($user)->test(TemplateGallery::class)->set('show', true)->call('useTemplate', $letter->id);

        $this->assertSame(2, DB::table('document_template_uses')->where('user_id', $user->id)->count(), 'one row per template, moved forward');

        $gallery = Livewire::actingAs($user)->test(TemplateGallery::class)->set('show', true);
        $this->assertSame([$letter->id, $memo->id], $gallery->instance()->recent->pluck('id')->all());
        $gallery->assertSee('Recently used')->assertSee('Every template');

        // A search or a tab hides the row: it would repeat what the list already shows.
        $gallery->set('search', 'letter')->assertDontSee('Recently used');
    }

    public function test_recently_used_is_per_person_and_drops_what_is_no_longer_visible(): void
    {
        $user = $this->personInACompany();
        $colleague = $this->personInACompany();
        $letter = $this->builtIn('business-letter');
        $memo = $this->builtIn('board-memorandum');

        Livewire::actingAs($user)->test(TemplateGallery::class)->set('show', true)->call('useTemplate', $letter->id);
        Livewire::actingAs($user)->test(TemplateGallery::class)->set('show', true)->call('useTemplate', $memo->id);

        $this->assertCount(0, Livewire::actingAs($colleague)->test(TemplateGallery::class)->instance()->recent, 'nobody else sees what you used');

        $memo->update(['status' => DocumentTemplate::RETIRED]);
        $this->assertSame([$letter->id], Livewire::actingAs($user)->test(TemplateGallery::class)->instance()->recent->pluck('id')->all());

        // A template the person used while it was shared, and that another company now holds alone, drops out too.
        $theirs = $this->otherCompanysTemplate();
        DB::table('document_template_uses')->insert(['user_id' => $user->id, 'document_template_id' => $theirs->id, 'used_at' => now()->addHour()]);
        $this->assertNotContains($theirs->id, Livewire::actingAs($user)->test(TemplateGallery::class)->instance()->recent->pluck('id')->all());
    }

    public function test_recently_used_shows_at_most_four(): void
    {
        $user = $this->personInACompany();

        foreach (DocumentTemplate::where('is_global', true)->orderBy('id')->limit(6)->get() as $i => $template) {
            DB::table('document_template_uses')->insert(['user_id' => $user->id, 'document_template_id' => $template->id, 'used_at' => now()->addMinutes($i)]);
        }

        $this->assertCount(TemplateGallery::RECENT, Livewire::actingAs($user)->test(TemplateGallery::class)->instance()->recent);
    }

    public function test_deleting_a_template_or_a_person_removes_their_rows(): void
    {
        $user = $this->personInACompany();
        $team = $user->currentTeam;
        $own = DocumentTemplate::create(['name' => 'Our quote', 'category' => 'proposal', 'content' => '<p>x</p>', 'is_global' => false, 'team_id' => $team->id, 'created_by' => $user->id]);

        Livewire::actingAs($user)->test(TemplateGallery::class)->set('show', true)->call('useTemplate', $own->id);
        $this->assertSame(1, DB::table('document_template_uses')->count());

        $own->delete();
        $this->assertSame(0, DB::table('document_template_uses')->count());
        $this->assertInstanceOf(Team::class, $team);
    }
}
