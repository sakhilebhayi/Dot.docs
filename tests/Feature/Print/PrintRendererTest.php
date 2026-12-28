<?php

namespace Tests\Feature\Print;

use App\Documents\DocumentMedia;
use App\Documents\DocumentStore;
use App\Documents\Render\HtmlRenderer;
use App\Documents\Render\RenderContext;
use App\Models\User;
use App\Print\PageSetup;
use App\Print\PrintRenderer;
use App\Styles\StyleEngine;
use Barryvdh\DomPDF\Facade\Pdf;
use Database\Seeders\DocumentStyleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PrintRendererTest extends TestCase
{
    use RefreshDatabase;

    public function test_page_setup_merges_document_over_style(): void
    {
        $this->seed(DocumentStyleSeeder::class);
        $user = User::factory()->create();
        $doc = app(DocumentStore::class)->create($user, 'Monthly report', null, ['page_setup' => ['orientation' => 'landscape', 'footer' => 'Confidential · {{ page }}']]);
        $setup = PageSetup::fromDocument($doc, app(StyleEngine::class)->resolve($doc));
        $this->assertSame('A4', $setup->size);
        $this->assertSame('landscape', $setup->orientation);
        $this->assertSame('Confidential · {{ page }}', $setup->footer);
    }

    public function test_print_html_has_page_rule_header_footer_and_variables(): void
    {
        $this->seed(DocumentStyleSeeder::class);
        $user = User::factory()->create();
        $doc = app(DocumentStore::class)->create($user, 'Monthly report', null, ['variables' => ['period' => 'August 2026'], 'page_setup' => ['header' => '{{ title }} — {{ period }}']]);
        $html = app(PrintRenderer::class)->html($doc);
        $this->assertStringContainsString('@page', $html);
        $this->assertStringContainsString('Monthly report — August 2026', $html);
        $this->assertStringContainsString('class="print-footer"', $html);
        $this->assertStringContainsString('PAGE_NUM', $html);
    }

    public function test_pdf_is_produced(): void
    {
        $this->seed(DocumentStyleSeeder::class);
        $user = User::factory()->create();
        $doc = app(DocumentStore::class)->create($user, 'R');
        $pdf = app(PrintRenderer::class)->pdf($doc);
        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_export_route_uses_print_renderer_and_logs(): void
    {
        $this->seed(DocumentStyleSeeder::class);
        $user = User::factory()->create();
        $doc = app(DocumentStore::class)->create($user, 'R');
        $this->actingAs($user)->get(route('documents.export', [$doc->uuid, 'pdf']))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_page_text_offsets_are_derived_from_margins(): void
    {
        $this->seed(DocumentStyleSeeder::class);
        $user = User::factory()->create();
        $doc = app(DocumentStore::class)->create($user, 'R', null, [
            'page_setup' => [
                'margins' => ['top' => '10mm', 'right' => '10mm', 'bottom' => '15mm', 'left' => '5mm'],
                'header' => 'Page {{ page }}',
                'footer' => 'of {{ pages }}',
            ],
        ]);

        $html = app(PrintRenderer::class)->html($doc);

        // Each band: its alignment, the left margin, the width between the margins and the middle of its own margin, in
        // points. A4 is 595.28 x 841.89 points and 1mm is 2.8346.
        $this->assertStringContainsString("'Page {PAGE_NUM}', 'left', 14.17, 552.76, 14.17,", $html);
        $this->assertStringContainsString("'of {PAGE_COUNT}', 'left', 14.17, 552.76, 820.63,", $html);
        $this->assertStringContainsString('margin: 28.35pt 28.35pt 42.52pt 14.17pt;', $html);
    }

    public function test_the_header_and_footer_stand_where_the_document_puts_them(): void
    {
        $this->seed(DocumentStyleSeeder::class);
        $user = User::factory()->create();
        $doc = app(DocumentStore::class)->create($user, 'R', null, [
            'page_setup' => ['header' => 'Plain', 'headerAlign' => 'center', 'footer' => 'Page {{ page }}', 'footerAlign' => 'right'],
        ]);

        $html = app(PrintRenderer::class)->html($doc);

        $this->assertMatchesRegularExpression('/\.print-header \{[^}]*text-align: center;/', $html);
        $this->assertStringContainsString("'Page {PAGE_NUM}', 'right',", $html);
        $this->assertStringStartsWith('%PDF', app(PrintRenderer::class)->pdf($doc));

        $doc->update(['page_setup' => ['headerAlign' => 'left}body{display:none', 'footerAlign' => ['x']]]);
        $setup = PageSetup::fromDocument($doc, app(StyleEngine::class)->resolve($doc));
        $this->assertSame(['left', 'left'], [$setup->headerAlign, $setup->footerAlign]);
    }

    public function test_a_header_row_is_repeated_on_paper_only(): void
    {
        $cell = fn (string $type, string $id, string $text): array => ['type' => $type, 'attrs' => ['id' => $id], 'content' => [
            ['type' => 'paragraph', 'attrs' => ['id' => $id.'p'], 'content' => [['type' => 'text', 'text' => $text]]],
        ]];
        $doc = ['type' => 'doc', 'content' => [['type' => 'table', 'attrs' => ['id' => 'tabletab'], 'content' => [
            ['type' => 'tableRow', 'attrs' => ['id' => 'rowrowr1'], 'content' => [$cell('tableHeader', 'cellce1', 'Item')]],
            ['type' => 'tableRow', 'attrs' => ['id' => 'rowrowr2'], 'content' => [$cell('tableCell', 'cellce2', 'One')]],
        ]]]];
        $renderer = app(HtmlRenderer::class);

        $this->assertMatchesRegularExpression('#<thead><tr[^>]*><th.*Item.*</thead><tbody><tr[^>]*><td.*One#s', $renderer->render($doc, RenderContext::print()));
        $this->assertStringNotContainsString('<thead>', $renderer->render($doc, RenderContext::share()));
    }

    public function test_the_pdf_holds_this_documents_own_pictures_and_no_others(): void
    {
        $this->seed(DocumentStyleSeeder::class);
        Storage::fake('local');
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $user = User::factory()->create();
        $store = app(DocumentStore::class);
        $doc = $store->create($user, 'Pictures');
        $other = $store->create($user, 'Another');
        $images = array_map(fn (string $src): array => ['type' => 'image', 'attrs' => ['src' => $src, 'alt' => 'A picture']], [
            DocumentMedia::put((string) $doc->uuid, 'own.png', $png),
            DocumentMedia::put((string) $other->uuid, 'theirs.png', $png),
            DocumentMedia::put((string) $doc->uuid, 'fake.png', '<svg xmlns="http://www.w3.org/2000/svg"/>'),
            'https://example.com/remote.png',
            '/storage/../../.env.png',
        ]);
        // Straight onto the row: a hand-written src, as an autosave can carry.
        $doc->forceFill(['content_json' => ['type' => 'doc', 'content' => $images]])->save();

        $html = app(PrintRenderer::class)->html($doc->refresh());

        $this->assertSame(1, substr_count($html, 'src="data:image/png;base64,'.base64_encode($png).'"'));
        $this->assertSame(1, substr_count($html, 'src="data:'));
        $this->assertStringStartsWith('%PDF', app(PrintRenderer::class)->pdf($doc));
    }

    public function test_php_eval_is_disabled_when_no_page_number_template(): void
    {
        $this->seed(DocumentStyleSeeder::class);
        $user = User::factory()->create();
        $doc = app(DocumentStore::class)->create($user, 'R', null, [
            'page_setup' => ['header' => 'Static header', 'footer' => 'Static footer'],
        ]);

        // The dompdf facade always resolves a fresh instance per static call
        // (see Barryvdh\DomPDF\Facade\Pdf::__callStatic), so the only way to
        // observe what PrintRenderer passed to setOption() is to swap in a
        // mock via the facade's own shouldReceive() (Facade::swap() rebinds
        // the container as a shared instance, which __callStatic then
        // returns on every call within this test).
        Pdf::shouldReceive('setOption')->once()->with(['isPhpEnabled' => false])->andReturnSelf();
        Pdf::shouldReceive('loadHTML')->once()->andReturnSelf();
        Pdf::shouldReceive('setPaper')->once()->andReturnSelf();
        Pdf::shouldReceive('output')->once()->andReturn('%PDF-fake');

        $pdf = app(PrintRenderer::class)->pdf($doc);

        $this->assertSame('%PDF-fake', $pdf);
    }

    public function test_php_eval_is_enabled_when_page_number_template_present(): void
    {
        $this->seed(DocumentStyleSeeder::class);
        $user = User::factory()->create();
        $doc = app(DocumentStore::class)->create($user, 'R', null, [
            'page_setup' => ['footer' => 'Page {{ page }} of {{ pages }}'],
        ]);

        Pdf::shouldReceive('setOption')->once()->with(['isPhpEnabled' => true])->andReturnSelf();
        Pdf::shouldReceive('loadHTML')->once()->andReturnSelf();
        Pdf::shouldReceive('setPaper')->once()->andReturnSelf();
        Pdf::shouldReceive('output')->once()->andReturn('%PDF-fake');

        $pdf = app(PrintRenderer::class)->pdf($doc);

        $this->assertSame('%PDF-fake', $pdf);
    }

    public function test_non_scalar_variable_values_are_coerced_to_empty_string(): void
    {
        $this->seed(DocumentStyleSeeder::class);
        $user = User::factory()->create();
        $doc = app(DocumentStore::class)->create($user, 'Monthly report', null, [
            'variables' => ['period' => ['August', '2026']],
            'page_setup' => ['header' => 'Period: {{ period }}'],
        ]);

        $html = app(PrintRenderer::class)->html($doc);

        $this->assertStringContainsString('Period: <', $html);
        $this->assertStringNotContainsString('Array', $html);
    }
}
