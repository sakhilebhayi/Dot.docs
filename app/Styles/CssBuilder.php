<?php

namespace App\Styles;

use App\Models\DocumentStyle;
use Database\Seeders\DocumentStyleSeeder;

/**
 * Turns one DocumentStyle's token array into a CSS string for one of three
 * surfaces: 'canvas' (editor, a fixed A4-shaped .paper), 'print'
 * (export/PDF, with an at-page rule) or 'share' (the published page at
 * /d/{slug}). Every selector renders from CSS custom properties set on
 * .paper so a style switch is a single stylesheet swap.
 *
 * 'share' is canvas with the editor's own chrome taken off: the reader gets
 * the same A4-shaped paper, but a page break is a plain rule that actually
 * breaks the page when the print button is pressed, not the editor's dashed
 * line labelled "page break".
 *
 * Callouts always get a full hairline border plus a tone-coloured title
 * (never a thick single-side border) - a design constraint, not a token.
 *
 * A team-owned DocumentStyle's tokens are arbitrary JSON a team member can
 * set (unlike the fourteen system styles, which are literal PHP arrays
 * this codebase controls) - every free-form value (colours, font names,
 * lengths, the leading number, the font-import URL) is read through
 * TokenGuard before it is interpolated into CSS, falling back to the
 * 'report' style's equivalent token when a value doesn't pass.
 */
class CssBuilder
{
    /** @var array<string,mixed> */
    private array $tokens;

    /** @var array<string,mixed> The 'report' style's tokens - the fallback for every guarded value. */
    private array $fallback;

    /** Modes that lay the content out on a fixed A4-shaped sheet. */
    private const PAPER_MODES = ['canvas', 'share'];

    public function __construct(private DocumentStyle $style, private string $mode)
    {
        $this->tokens = $style->tokens;
        $this->fallback = DocumentStyleSeeder::STYLES['report']['tokens'];
    }

    public function build(): string
    {
        $parts = [];

        $import = TokenGuard::fontImport($this->tokens['fonts']['import'] ?? null, $this->fallback['fonts']['import']);
        if ($import !== '') {
            $parts[] = "@import url({$import});";
        }

        $parts[] = $this->paperRule();
        $parts[] = $this->headingRules();
        $parts[] = $this->paragraphRule();
        $parts[] = $this->listRules();
        $parts[] = $this->tableRules();
        $parts[] = $this->figureRules();
        $parts[] = $this->tocRules();
        $parts[] = $this->calloutRules();
        $parts[] = $this->numRules();
        $parts[] = $this->columnsRule();
        $parts[] = $this->pageBreakRule();
        $parts[] = $this->paginationRule();

        if ($this->mode === 'print') {
            $parts[] = $this->pageRule();
            $parts[] = '.paper .toc-empty{display:none}';
        }

        return implode("\n", array_filter($parts));
    }

    private function fontStack(string $name): string
    {
        $fallback = match (true) {
            str_contains($name, 'Mono') => 'monospace',
            str_contains($name, 'Serif') => 'serif',
            default => 'sans-serif',
        };

        return "'{$name}', {$fallback}";
    }

    private function paperRule(): string
    {
        $fonts = $this->tokens['fonts'] ?? [];
        $sizes = $this->tokens['sizes'] ?? [];
        $spacing = $this->tokens['spacing'] ?? [];
        $colours = $this->tokens['colours'] ?? [];
        $fb = $this->fallback;

        $vars = [
            '--doc-font-body' => $this->fontStack(TokenGuard::fontName($fonts['body'] ?? null, $fb['fonts']['body'])),
            '--doc-font-heading' => $this->fontStack(TokenGuard::fontName($fonts['heading'] ?? null, $fb['fonts']['heading'])),
            '--doc-font-mono' => $this->fontStack(TokenGuard::fontName($fonts['mono'] ?? null, $fb['fonts']['mono'])),
            '--doc-size-body' => TokenGuard::length($sizes['body'] ?? null, $fb['sizes']['body']),
            '--doc-size-h1' => TokenGuard::length($sizes['h1'] ?? null, $fb['sizes']['h1']),
            '--doc-size-h2' => TokenGuard::length($sizes['h2'] ?? null, $fb['sizes']['h2']),
            '--doc-size-h3' => TokenGuard::length($sizes['h3'] ?? null, $fb['sizes']['h3']),
            '--doc-size-small' => TokenGuard::length($sizes['small'] ?? null, $fb['sizes']['small']),
            '--doc-leading' => (string) TokenGuard::number($this->tokens['leading'] ?? null, (float) $fb['leading']),
            '--doc-space-paragraph' => TokenGuard::length($spacing['paragraph'] ?? null, $fb['spacing']['paragraph']),
            '--doc-space-heading-top' => TokenGuard::length($spacing['headingTop'] ?? null, $fb['spacing']['headingTop']),
            '--doc-space-heading-bottom' => TokenGuard::length($spacing['headingBottom'] ?? null, $fb['spacing']['headingBottom']),
            '--doc-ink' => TokenGuard::colour($colours['ink'] ?? null, $fb['colours']['ink']),
            '--doc-heading' => TokenGuard::colour($colours['heading'] ?? null, $fb['colours']['heading']),
            '--doc-accent' => TokenGuard::colour($colours['accent'] ?? null, $fb['colours']['accent']),
            '--doc-rule' => TokenGuard::colour($colours['rule'] ?? null, $fb['colours']['rule']),
            '--doc-muted' => TokenGuard::colour($colours['muted'] ?? null, $fb['colours']['muted']),
        ];

        if (in_array($this->mode, self::PAPER_MODES, true)) {
            $vars['width'] = '210mm';
            $vars['min-height'] = '297mm';
            $vars['padding'] = $this->margins();
        }

        $decls = implode(';', array_map(fn ($prop, $value) => "{$prop}:{$value}", array_keys($vars), $vars));

        return ".paper{background:#fff;{$decls}}".$this->sheetVariables($vars);
    }

    /**
     * The editor draws each page's header and footer on the sheets behind the text, outside .paper
     * (resources/js/editor/pagination/sheets.js): they need the style's fonts, sizes and colours too.
     *
     * @param  array<string,string>  $vars
     */
    private function sheetVariables(array $vars): string
    {
        if ($this->mode !== 'canvas') {
            return '';
        }

        $custom = array_filter($vars, fn (string $prop): bool => str_starts_with($prop, '--'), ARRAY_FILTER_USE_KEY);

        return '.page-sheet{'.implode(';', array_map(fn ($prop, $value) => "{$prop}:{$value}", array_keys($custom), $custom)).'}';
    }

    private function margins(): string
    {
        $m = $this->tokens['page']['margins'] ?? [];
        $fb = $this->fallback['page']['margins'];

        $top = TokenGuard::length($m['top'] ?? null, $fb['top']);
        $right = TokenGuard::length($m['right'] ?? null, $fb['right']);
        $bottom = TokenGuard::length($m['bottom'] ?? null, $fb['bottom']);
        $left = TokenGuard::length($m['left'] ?? null, $fb['left']);

        return "{$top} {$right} {$bottom} {$left}";
    }

    /**
     * Weight per level defaults to 700/600/500; a style may set
     * fonts.headingWeight to override ALL levels uniformly (marketing
     * wants its bold weight at every heading level, not the gradient).
     */
    private function headingRules(): string
    {
        $upper = ($this->tokens['headingCase'] ?? 'none') === 'upper';
        $rawWeight = $this->tokens['fonts']['headingWeight'] ?? null;

        $rules = '';
        foreach (['h1' => 700, 'h2' => 600, 'h3' => 500] as $tag => $default) {
            $weight = $rawWeight === null ? $default : (int) TokenGuard::number($rawWeight, (float) $default, 100, 900);
            $transform = $tag === 'h1' && $upper ? 'uppercase' : 'none';
            $rules .= ".paper {$tag}{font-family:var(--doc-font-heading);font-size:var(--doc-size-{$tag});".
                "font-weight:{$weight};color:var(--doc-heading);text-transform:{$transform};".
                'margin:var(--doc-space-heading-top) 0 var(--doc-space-heading-bottom)}';
        }

        return $rules;
    }

    private function paragraphRule(): string
    {
        // 'align' is a two-value enum (brief §token shape); any other
        // value collapses to the safe default rather than reaching CSS.
        $align = ($this->tokens['align'] ?? 'left') === 'justify' ? 'justify' : 'left';

        return '.paper p{font-family:var(--doc-font-body);font-size:var(--doc-size-body);'.
            'line-height:var(--doc-leading);color:var(--doc-ink);text-align:'.$align.';'.
            'margin:0 0 var(--doc-space-paragraph)}';
    }

    /**
     * Bullets, numbers and tick boxes. Tailwind's preflight takes them off every list on screen and dompdf draws its own, so the document's style
     * says them for all three surfaces: the pages the editor counts, the page a reader sees and the PDF agree.
     *
     * A task list is `ul[data-type=taskList]` with a real checkbox in the editor, and `ul.tasks` with none where a document is read
     * (HtmlRenderer), which gets a drawn box. Both are in every mode: a shared link and an HTML download read the document in 'canvas'. The item stays a plain block in both, so a page can still break inside it (units.js).
     */
    private function listRules(): string
    {
        $leading = TokenGuard::number($this->tokens['leading'] ?? null, (float) $this->fallback['leading']);
        // Where a .8em box stands to be in the middle of the first line.
        $top = round(($leading - .8) / 2, 3).'em';

        return '.paper ul,.paper ol{margin:0;padding:0 0 0 1.8em;font-family:var(--doc-font-body);font-size:var(--doc-size-body);line-height:var(--doc-leading);color:var(--doc-ink)}'.
            '.paper ul{list-style:disc}.paper ul ul{list-style:circle}.paper ul ul ul{list-style:square}.paper ol,.paper ul ol{list-style:decimal}'.
            '.paper ul.tasks,.paper ul[data-type="taskList"]{list-style:none;padding-left:0}'.
            '.paper li[data-checked]{position:relative;padding-left:1.8em}'.
            // The editor's checkbox.
            '.paper li[data-checked]>label{position:absolute;top:0;left:0;width:1.8em;height:'.$leading.'em}'.
            '.paper li[data-checked]>label input{display:block;width:.8em;height:.8em;margin:'.$top.' 0 0}'.
            // The reader's drawn box. The tick is in DejaVu Sans because the PDF's own fonts have none.
            '.paper ul.tasks li[data-checked]::before{content:"";position:absolute;top:'.$top.';left:0;width:.8em;height:.8em;border:1px solid var(--doc-ink);'.
            'font-family:"DejaVu Sans",sans-serif;font-size:1em;line-height:.8;text-align:center}'.
            '.paper ul.tasks li[data-checked="true"]::before{content:"\2713"}'.
            // Its own text only: a task inside it can still be open.
            '.paper ul.tasks li[data-checked="true"]>p{color:var(--doc-muted);text-decoration:line-through}';
    }

    private function tableRules(): string
    {
        $table = $this->tokens['table'];
        $header = $table['header'] === 'band'
            ? 'background-color:var(--doc-rule);color:var(--doc-ink);font-weight:600'
            : 'background:transparent;border-bottom:2px solid var(--doc-ink);font-weight:600';

        $border = match ($table['border']) {
            'grid' => '.paper .doc-table td,.paper .doc-table th{border:1px solid var(--doc-rule)}',
            'hairline' => '.paper .doc-table td,.paper .doc-table th{border-bottom:1px solid var(--doc-rule)}',
            default => '.paper .doc-table td,.paper .doc-table th{border:none}',
        };

        // #f2f0ea is the spec palette's light "Desk, raised" tone - a
        // subtle neutral tint that stays print-safe (no color-mix()).
        $zebra = $table['zebra']
            ? '.paper .doc-table tr:nth-child(even) td{background:#f2f0ea}'
            : '';
        if ($table['zebra'] && $this->mode === 'print') {
            // The print surface puts a header row in its own <thead> (HtmlRenderer::renderTable()), which restarts
            // the count: the same rows stay tinted.
            $zebra .= '.paper .doc-table thead+tbody tr:nth-child(even) td{background:transparent}'.
                '.paper .doc-table thead+tbody tr:nth-child(odd) td{background:#f2f0ea}';
        }

        return '.paper .doc-table{width:100%;border-collapse:collapse;font-size:var(--doc-size-small);font-family:var(--doc-font-body)}'.
            ".paper .doc-table th{{$header};text-align:left;padding:.5em .6em}".
            '.paper .doc-table td{padding:.5em .6em}'.
            $border.$zebra.
            '.paper .doc-table .num-cell{font-family:var(--doc-font-mono);text-align:right}';
    }

    private function figureRules(): string
    {
        $position = $this->tokens['caption']['position'] ?? 'below';
        $italic = ($this->tokens['caption']['style'] ?? 'italic') === 'italic' ? 'italic' : 'normal';

        $figure = $position === 'above'
            ? '.paper figure{display:flex;flex-direction:column-reverse;margin:1.5em 0}'
            : '.paper figure{margin:1.5em 0}';

        $captionMargin = $position === 'above' ? 'margin:0 0 .4em' : 'margin:.4em 0 0';

        return $figure.
            ".paper figcaption{font-style:{$italic};color:var(--doc-muted);font-size:var(--doc-size-small);{$captionMargin}}";
    }

    private function tocRules(): string
    {
        return '.paper .toc{margin:1.5em 0}'.
            '.paper .toc ol{list-style:none;padding-left:0;margin:0}'.
            '.paper .toc li{margin:.3em 0}'.
            '.paper .toc .num{color:var(--doc-muted)}';
    }

    private function calloutRules(): string
    {
        $tones = ['note' => ['#0f766e', 'Note'], 'warning' => ['#8a6d05', 'Warning'], 'success' => ['#2f7043', 'Success'], 'danger' => ['#a9352d', 'Danger']];
        $rules = '.paper .callout{border:1px solid var(--doc-rule);border-radius:2px;padding:.8em 1em;margin:1em 0;background:transparent}'.
            '.paper .callout::before{display:block;font-weight:600;font-size:var(--doc-size-small);text-transform:uppercase;letter-spacing:.05em;margin-bottom:.4em}';
        foreach ($tones as $tone => [$colour, $label]) {
            $rules .= ".paper .callout-{$tone}::before{content:\"{$label}\";color:{$colour}}";
        }

        return $rules;
    }

    private function numRules(): string
    {
        return '.paper .num{margin-right:.6em;color:var(--doc-muted)}'.
            '.paper h1 .num{color:var(--doc-accent)}';
    }

    private function columnsRule(): string
    {
        return '.paper .columns{display:grid;grid-template-columns:repeat(var(--cols,2),1fr);gap:1.5em}';
    }

    private function pageBreakRule(): string
    {
        if ($this->mode === 'print') {
            // As in the editor (units.js): leading, trailing and doubled breaks make no blank page.
            return '.paper .page-break,.paper .section-break{page-break-after:always;border:none;height:0;margin:0}'.
                '.paper .page-break:first-child,.paper .page-break:last-child,.paper .page-break+.page-break,.paper .section-break+.page-break,'.
                '.paper .section-break:first-child,.paper .section-break:last-child,.paper .section-break+.section-break,.paper .page-break+.section-break{page-break-after:auto}'.
                // The editor's other rules (paginate.js): a heading stays with its text; a row, picture or callout is whole.
                '.paper h1,.paper h2,.paper h3,.paper h4,.paper h5,.paper h6{page-break-after:avoid}'.
                '.paper .doc-table tr,.paper img,.paper .callout{page-break-inside:avoid}';
        }

        // A reader is not editing, so the break is a hairline rather than a
        // labelled one - and it still breaks the page on the way to paper.
        if ($this->mode === 'share') {
            return '.paper .page-break{border-top:1px solid var(--doc-rule);height:0;margin:2em 0}'.
                '@media print{.paper .page-break,.paper .section-break{page-break-after:always;border:none;margin:0}}';
        }

        return '.paper .page-break{border-top:1px dashed var(--doc-rule);text-align:center;margin:2em 0;position:relative}'.
            '.paper .page-break::after{content:"page break";position:relative;top:-.6em;background:#fff;padding:0 .6em;font-size:var(--doc-size-small);color:var(--doc-muted)}';
    }

    /**
     * What the editor's page views need beyond paper.css, which draws the pages themselves (.page-sheet, .page-band,
     * .page-spacer) from the one geometry in resources/js/editor/pagination/geometry.js. Nothing here may state a page
     * size or a margin: those are the document's (App\Print\PageSetup), and this class only knows the style's.
     */
    private function paginationRule(): string
    {
        if ($this->mode !== 'canvas') {
            return '';
        }

        return
            // Focus: the text with no pages and no chrome. The header, rail and dock are siblings of an ancestor of
            // .editor-main, which only :has() can reach. They are hidden, never closed: a panel the writer had open
            // comes back as it was (.ai/rules/editor.md). The header's grid row has a fixed height, so it goes too.
            '.shell:has(.editor-main.dotdoc-mode-focus) .shell-header,'.
            '.shell:has(.editor-main.dotdoc-mode-focus) .rail,'.
            '.shell:has(.editor-main.dotdoc-mode-focus) .dock{display:none}'.
            '.shell:has(.editor-main.dotdoc-mode-focus){grid-template-rows:0 auto minmax(0,1fr)}'.
            '.editor-main.dotdoc-mode-single{scroll-snap-type:y proximity}'.
            '.editor-main.dotdoc-mode-single .page-sheet{scroll-snap-align:start}'.
            // The overview and the print preview replace the document: they are mounted beside .page-frame in .canvas
            // (viewModes.js), a flex row, so each needs its width said.
            '.editor-main.dotdoc-mode-print-preview .page-frame{display:none}'.
            // Out of sight but laid out: the overview's copies take their column widths from the real tables.
            '.editor-main.dotdoc-mode-multi-page .page-frame{position:fixed;top:0;left:0;visibility:hidden}'.
            '.dotdoc-print-preview-frame{width:100%;height:80vh;border:none}'.
            '.dotdoc-multi-page-grid{width:100%;display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:var(--s4, 16px)}'.
            '.dotdoc-thumbnail-rail{display:grid;grid-template-columns:minmax(0,1fr);gap:var(--s3, 12px)}'.
            '.dotdoc-thumbnail{border:1px solid var(--line);border-radius:2px;overflow:hidden;position:relative;background:var(--paper)}'.
            '.dotdoc-thumbnail-open{position:absolute;inset:0;width:100%;height:100%;border:0;padding:0;background:none;cursor:pointer}'.
            '.dotdoc-thumbnail-open:focus-visible{outline:2px solid var(--ink);outline-offset:-4px}'.
            '.dotdoc-thumbnail.is-current{outline:2px solid var(--accent);outline-offset:2px}'.
            '.dotdoc-thumbnail-inner{position:absolute;top:0;left:0;width:var(--page-width);height:var(--page-height);transform:scale(var(--thumbnail-scale,.2));transform-origin:0 0;pointer-events:none}'.
            '.dotdoc-thumbnail-inner .page-sheet{top:0;box-shadow:none}'.
            '.dotdoc-thumbnail-number{position:absolute;bottom:4px;right:4px;font-size:11px;background:var(--surface);color:var(--ink-soft);padding:0 4px;border-radius:4px}';
    }

    private function pageRule(): string
    {
        $size = $this->tokens['page']['size'] ?? null;
        $size = (is_string($size) && preg_match('/^[A-Za-z0-9]{1,20}$/', $size)) ? $size : $this->fallback['page']['size'];

        return "@page{size:{$size} portrait;margin:{$this->margins()}}";
    }
}
