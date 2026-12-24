<?php

namespace App\Print;

use App\Brand\Brand;
use App\Documents\DocumentMedia;
use App\Documents\DocumentStore;
use App\Documents\Outline\Outline;
use App\Documents\Render\HtmlRenderer;
use App\Documents\Render\RenderContext;
use App\Models\Document;
use App\Models\DocumentStyle;
use App\Styles\StyleEngine;
use App\Styles\TokenGuard;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Renders a Document to the print/PDF surface: PageSetup's @page rule
 * (overriding the style's own, see StyleEngine::css('print')), fixed
 * header/footer bands, and the body via HtmlRenderer with a 'print'
 * RenderContext (same numbering/TOC/variables pipeline as the editor -
 * see App\Documents\DocumentStore::fill()).
 *
 * Header/footer templates support {{ title }}, {{ date }}, {{ team }} and
 * every $doc->variables key, substituted server-side with htmlspecialchars.
 * {{ page }}/{{ pages }} cannot be resolved at HTML-build time (dompdf only
 * knows the page number while it paginates the PDF), so they are left for
 * dompdf: any header/footer template containing them renders as an empty
 * DOM band, and the real text - with {{ page }}/{{ pages }} rewritten to
 * {PAGE_NUM}/{PAGE_COUNT} - is instead drawn onto every page by a
 * <script type="text/php"> block calling Canvas::page_script() with
 * PageBandPainter, which measures the text so it can be aligned.
 */
class PrintRenderer
{
    public function __construct(
        private DocumentStore $store,
        private StyleEngine $engine,
        private Outline $outline,
        private HtmlRenderer $renderer,
        private HeaderFooterBands $bands,
    ) {}

    public function html(Document $doc): string
    {
        $style = $this->engine->resolve($doc);
        $setup = PageSetup::fromDocument($doc, $style);

        $json = $this->store->json($doc);
        $rules = $style->tokens['numbering'] ?? [];
        $result = $this->outline->build($json, $rules);
        $json = $this->outline->apply($json, $result);

        $ctx = RenderContext::print();
        $ctx->numbers = $result->numbers;
        $ctx->kinds = $result->kinds;
        $ctx->toc = $result->toc;
        $ctx->vars = $doc->variables ?? [];
        $ctx->picture = fn (string $src): ?string => self::pictureDataUri($src, (string) $doc->uuid ?: null);

        $body = $this->renderer->render($json, $ctx);
        $css = $this->engine->css($style, 'print');

        $vars = array_merge($doc->variables ?? [], [
            'title' => $doc->title,
            'date' => now()->format('Y-m-d'),
            'team' => (string) $doc->team?->name,
        ]);

        $header = $this->band($setup->header, $vars);
        $footer = $this->band($setup->footer, $vars);

        $page = $setup->points();
        $small = PageSetup::toPoints(TokenGuard::length($style->tokens['sizes']['small'] ?? null, '9pt'));
        $muted = TokenGuard::colour($style->tokens['colours']['muted'] ?? null, '#5d5e5a');

        return view('print.document', [
            'title' => $doc->title,
            'css' => $css,
            'setup' => $setup,
            'page' => array_map(fn (float $points): float => round($points, 2), $page),
            'bodyHeight' => round($page['height'] - $page['top'] - $page['bottom'], 2),
            'body' => $body,
            'headerHtml' => $header['html'],
            'footerHtml' => $footer['html'],
            'pageTexts' => array_values(array_filter([
                $this->pageText($header['pageText'], $setup->headerAlign, $page, $page['top'] / 2),
                $this->pageText($footer['pageText'], $setup->footerAlign, $page, $page['height'] - $page['bottom'] / 2),
            ])),
            'bandFont' => self::bandFont($style),
            'bandSize' => round($small, 2),
            'bandLine' => round($small * 1.2, 2),
            'bandColour' => $muted,
            'bandRgb' => implode(', ', self::rgb($muted)),
            'brand' => $this->brand($doc, $style),
        ])->render();
    }

    /**
     * A document's own picture as a data: URI, since the PDF renderer fetches nothing; null for any src the export may
     * not read (DocumentMedia::exportPath()), which prints as its alternative text.
     */
    private static function pictureDataUri(string $src, ?string $owner): ?string
    {
        $path = DocumentMedia::exportPath($src, $owner);
        $mime = $path === null ? '' : (mime_content_type($path) ?: '');
        // By its bytes, not its name.
        if ($path === null || ! in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($path));
    }

    /**
     * The company letterhead (page 1) and disclaimer (the end) for a document that uses its brand (R2-3c), or null.
     * Plain values: the view escapes them. The logo is a data: URI, since the PDF renderer fetches nothing.
     *
     * @return array{logo: string|null, name: string, contact: string, disclaimer: string, colour: string}|null
     */
    private function brand(Document $doc, DocumentStyle $style): ?array
    {
        $kit = Brand::forDocument($doc);
        if ($kit === null) {
            return null;
        }

        return [
            'logo' => Brand::logoDataUri($kit),
            'name' => (string) $kit->name,
            'contact' => Brand::contactLine($kit),
            'disclaimer' => trim((string) $kit->disclaimer),
            'colour' => TokenGuard::colour($style->tokens['colours']['heading'] ?? null, '#1f2023'),
        ];
    }

    public function pdf(Document $doc): string
    {
        $style = $this->engine->resolve($doc);
        $setup = PageSetup::fromDocument($doc, $style);
        $html = $this->html($doc);

        // Only grant dompdf's eval()-backed PHP evaluator (a security
        // surface - see .ai/rules/print.md) when html() actually emitted a
        // <script type="text/php"> block, i.e. a header/footer template
        // used {{ page }}/{{ pages }}. Most documents render with it off.
        $needsPhpEval = str_contains($html, 'type="text/php"');

        return Pdf::setOption(['isPhpEnabled' => $needsPhpEval])
            ->loadHTML($html)
            ->setPaper(strtolower($setup->size), $setup->orientation)
            ->output();
    }

    /**
     * Turns a header/footer template into either a fully-substituted HTML
     * string, or — when it contains {{ page }}/{{ pages }} — the raw text
     * PageBandPainter's canvas draw needs (with those two tokens
     * rewritten to {PAGE_NUM}/{PAGE_COUNT}).
     * HeaderFooterBands::segments() is the shared, field-injection-safe
     * split; this method only reassembles it into PrintRenderer's own
     * {html, pageText} shape, so a header/footer that mixes literal text
     * with a page number renders ENTIRELY on the canvas (dompdf only
     * knows the page number while it paginates the PDF, so the whole band
     * has to wait for that, not just the number itself) — exactly the
     * binary split this method already made before the extraction.
     *
     * @param  array<string,string>  $vars
     * @return array{html:string,pageText:?string}
     */
    private function band(string $template, array $vars): array
    {
        $segments = $this->bands->segments($template, $vars);

        if ($segments === []) {
            return ['html' => '', 'pageText' => null];
        }

        $hasField = collect($segments)->contains(fn (array $s) => $s['type'] === 'field');

        if ($hasField) {
            $pageText = implode('', array_map(
                fn (array $s) => $s['type'] === 'field'
                    ? ($s['value'] === 'PAGE' ? '{PAGE_NUM}' : '{PAGE_COUNT}')
                    : $s['value'],
                $segments,
            ));

            return ['html' => '', 'pageText' => $pageText];
        }

        $html = implode('', array_map(
            fn (array $s) => htmlspecialchars($s['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            $segments,
        ));

        return ['html' => $html, 'pageText' => null];
    }

    /**
     * Turns arbitrary text (header/footer templates are user-editable via
     * DocumentSettings::savePageSetup(), not a trusted literal) into a safe
     * single-quoted PHP string literal, for embedding into the
     * <script type="text/php"> block dompdf eval()-uates while rendering
     * (see PhpEvaluator::evaluate()). A single-quoted PHP literal only
     * treats \ and ' specially, so escaping those two is sufficient to stop
     * the text from breaking out of the string into arbitrary PHP.
     * "</script" is additionally neutralised so the text can't also break
     * out of the HTML <script> element itself and open a second
     * text/php block dompdf would then also execute.
     */
    private static function phpStringLiteral(string $text): string
    {
        $text = str_ireplace('</script', '<\\/script', $text);

        return "'".addcslashes($text, "\\'")."'";
    }

    /**
     * One header or footer PageBandPainter draws: its text as a PHP literal, and where it goes. All but the text are
     * numbers this class worked out, and an alignment from PageSetup's own list.
     *
     * @param  array{width:float,height:float,top:float,right:float,bottom:float,left:float}  $page
     * @return array{literal:string,align:string,left:float,width:float,middle:float}|null
     */
    private function pageText(?string $text, string $align, array $page, float $middle): ?array
    {
        if ($text === null) {
            return null;
        }

        return [
            'literal' => self::phpStringLiteral($text),
            'align' => $align,
            'left' => round($page['left'], 2),
            'width' => round($page['width'] - $page['left'] - $page['right'], 2),
            'middle' => round($middle, 2),
        ];
    }

    /** The PDF font family the document's body text falls back to, so both kinds of band look the same (CssBuilder::fontStack()). */
    private static function bandFont(DocumentStyle $style): string
    {
        $body = TokenGuard::fontName($style->tokens['fonts']['body'] ?? null, '');

        return match (true) {
            str_contains($body, 'Mono') => 'monospace',
            str_contains($body, 'Serif') => 'serif',
            default => 'sans-serif',
        };
    }

    /** @return array{0:float,1:float,2:float} red, green and blue, 0 to 1 */
    private static function rgb(string $hex): array
    {
        $digits = substr($hex, 1);
        if (strlen($digits) < 6) {
            $digits = implode('', array_map(fn (string $d): string => $d.$d, str_split($digits)));
        }

        return [
            round(hexdec(substr($digits, 0, 2)) / 255, 3),
            round(hexdec(substr($digits, 2, 2)) / 255, 3),
            round(hexdec(substr($digits, 4, 2)) / 255, 3),
        ];
    }
}
