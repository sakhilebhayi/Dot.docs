<?php

namespace App\Documents\Render;

use App\Documents\Schema\DocumentSchema;

/**
 * Renders a Dot.Doc JSON document (see App\Documents\Schema\DocumentSchema)
 * into an HTML string for the editor, share, or print surface.
 *
 * @phpstan-import-type PmNode from DocumentSchema
 * @phpstan-import-type PmMark from DocumentSchema
 */
class HtmlRenderer
{
    /** @param PmNode $doc */
    public function render(array $doc, RenderContext $ctx): string
    {
        $content = $doc['content'] ?? [];

        return $this->renderNodes(is_array($content) ? $content : [], $ctx, null);
    }

    /** @param array<int,array<string,mixed>> $nodes */
    private function renderNodes(array $nodes, RenderContext $ctx, ?string $parentId): string
    {
        return implode('', array_map(fn (array $n) => $this->renderNode($n, $ctx, $parentId), $nodes));
    }

    /** @param PmNode $node */
    private function renderChildren(array $node, RenderContext $ctx, ?string $parentId = null): string
    {
        $content = $node['content'] ?? [];

        return $this->renderNodes(is_array($content) ? $content : [], $ctx, $parentId);
    }

    /** @param PmNode $node */
    private function renderNode(array $node, RenderContext $ctx, ?string $parentId): string
    {
        $type = $node['type'] ?? '';

        return match ($type) {
            'paragraph' => $this->renderParagraph($node, $ctx),
            'heading' => $this->renderHeading($node, $ctx),
            'bulletList' => $this->wrapBlock('ul', $node, $ctx, $this->renderChildren($node, $ctx)),
            'orderedList' => $this->renderOrderedList($node, $ctx),
            'listItem' => $this->wrapBlock('li', $node, $ctx, $this->renderChildren($node, $ctx)),
            'taskList' => $this->wrapBlock('ul', $node, $ctx, $this->renderChildren($node, $ctx), ['class' => 'tasks']),
            'taskItem' => $this->renderTaskItem($node, $ctx),
            'blockquote' => $this->renderBlockquote($node, $ctx),
            'codeBlock' => $this->renderCodeBlock($node, $ctx),
            'horizontalRule' => $this->renderVoidBlock('hr', $node),
            'image' => $this->renderImage($node, $ctx),
            'figure' => $this->renderFigure($node, $ctx),
            'caption' => $this->renderCaption($node, $ctx, $parentId),
            'table' => $this->renderTable($node, $ctx),
            'tableRow' => $this->wrapBlock('tr', $node, $ctx, $this->renderChildren($node, $ctx)),
            'tableHeader' => $this->renderTableCell('th', $node, $ctx),
            'tableCell' => $this->renderTableCell('td', $node, $ctx),
            'toc' => $this->renderToc($node, $ctx),
            'pageBreak' => $this->renderVoidBlock('div', $node, ['class' => 'page-break']),
            'sectionBreak' => $this->renderSectionBreak($node),
            'callout' => $this->renderCallout($node, $ctx),
            'columns' => $this->renderColumns($node, $ctx),
            'column' => $this->wrapBlock('div', $node, $ctx, $this->renderChildren($node, $ctx), ['class' => 'column']),
            'crossRef' => $this->renderCrossRef($node, $ctx),
            'variable' => $this->renderVariable($node, $ctx),
            'hardBreak' => '<br>',
            'text' => $this->renderText($node),
            default => '',
        };
    }

    private function esc(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** @param PmNode $node */
    private function id(array $node): string
    {
        return $this->esc($node['attrs']['id'] ?? '');
    }

    /**
     * @param  PmNode  $node
     * @param  array<string,string>  $extraAttrs
     */
    private function wrapBlock(string $tag, array $node, RenderContext $ctx, string $inner, array $extraAttrs = []): string
    {
        $attrs = ' data-id="'.$this->id($node).'"';
        foreach ($extraAttrs as $name => $value) {
            $attrs = " {$name}=\"{$this->esc($value)}\"".$attrs;
        }

        return "<{$tag}{$attrs}>{$inner}</{$tag}>";
    }

    /**
     * @param  PmNode  $node
     * @param  array<string,string>  $extraAttrs
     */
    private function renderVoidBlock(string $tag, array $node, array $extraAttrs = []): string
    {
        $attrs = '';
        foreach ($extraAttrs as $name => $value) {
            $attrs .= " {$name}=\"{$this->esc($value)}\"";
        }
        $attrs .= ' data-id="'.$this->id($node).'"';

        return "<{$tag}{$attrs}></{$tag}>";
    }

    /**
     * The `style` attribute for a node's alignment.
     *
     * Only the four values DocumentSchema::ALIGNMENTS lists are emitted:
     * anything else would be arbitrary text inside a `style` attribute, and
     * attrs reach this renderer straight from stored JSON (which an API
     * client, an importer, or a legacy document can have written).
     *
     * @param  PmNode  $node
     */
    private function alignStyle(array $node): string
    {
        $align = $node['attrs']['align'] ?? null;
        $align = is_string($align) ? strtolower(trim($align)) : null;

        return in_array($align, DocumentSchema::ALIGNMENTS, true)
            ? ' style="text-align:'.$align.'"'
            : '';
    }

    /** @param PmNode $node */
    private function renderParagraph(array $node, RenderContext $ctx): string
    {
        return '<p data-id="'.$this->id($node).'"'.$this->alignStyle($node).'>'.$this->renderChildren($node, $ctx).'</p>';
    }

    /** @param PmNode $node */
    private function renderHeading(array $node, RenderContext $ctx): string
    {
        $level = max(1, min(6, (int) ($node['attrs']['level'] ?? 1)));
        $id = $node['attrs']['id'] ?? '';
        $num = isset($ctx->numbers[$id]) ? '<span class="num">'.$this->esc($ctx->numbers[$id]).'</span>' : '';
        $style = $this->alignStyle($node);

        return "<h{$level} data-id=\"{$this->esc($id)}\"{$style}>{$num}".$this->renderChildren($node, $ctx)."</h{$level}>";
    }

    /** @param PmNode $node */
    private function renderOrderedList(array $node, RenderContext $ctx): string
    {
        $start = $node['attrs']['start'] ?? null;
        $extra = $start !== null ? ['start' => (string) $start] : [];

        return $this->wrapBlock('ol', $node, $ctx, $this->renderChildren($node, $ctx), $extra);
    }

    /** @param PmNode $node */
    private function renderTaskItem(array $node, RenderContext $ctx): string
    {
        $checked = ($node['attrs']['checked'] ?? false) ? 'true' : 'false';

        return $this->wrapBlock('li', $node, $ctx, $this->renderChildren($node, $ctx), ['data-checked' => $checked]);
    }

    /** @param PmNode $node */
    private function renderBlockquote(array $node, RenderContext $ctx): string
    {
        return $this->wrapBlock('blockquote', $node, $ctx, $this->renderChildren($node, $ctx));
    }

    /** @param PmNode $node */
    private function renderCodeBlock(array $node, RenderContext $ctx): string
    {
        $language = $node['attrs']['language'] ?? null;
        $class = $language ? ' class="language-'.$this->esc($language).'"' : '';

        return '<pre data-id="'.$this->id($node)."\"><code{$class}>".$this->renderChildren($node, $ctx).'</code></pre>';
    }

    /**
     * A src is valid iff it is an absolute http(s) URL, or a path served by
     * the app's own media or asset storage (`/media/...`, legacy `/storage/...`, or `/images/...`).
     * Any other value (relative paths, `javascript:`, `data:`, etc.) is rejected.
     */
    private function isValidImageSrc(mixed $src): bool
    {
        if (! is_string($src) || $src === '') {
            return false;
        }
        if (preg_match('#^https?://#i', $src) === 1 && filter_var($src, FILTER_VALIDATE_URL) !== false) {
            return true;
        }

        return str_starts_with($src, '/media/') || str_starts_with($src, '/storage/') || str_starts_with($src, '/images/');
    }

    /** @param PmNode $node */
    private function renderImage(array $node, RenderContext $ctx): string
    {
        $attrs = $node['attrs'] ?? [];
        $html = ' data-id="'.$this->id($node).'"';
        if ($this->isValidImageSrc($attrs['src'] ?? null)) {
            $src = $ctx->picture === null ? null : ($ctx->picture)($attrs['src']);
            $html .= ' src="'.$this->esc($src ?? $attrs['src']).'"';
        }
        if (isset($attrs['alt'])) {
            $html .= ' alt="'.$this->esc($attrs['alt']).'"';
        }
        if (isset($attrs['width'])) {
            $html .= ' width="'.$this->esc($attrs['width']).'"';
        }

        return "<img{$html}>";
    }

    /** @param PmNode $node */
    private function renderFigure(array $node, RenderContext $ctx): string
    {
        $id = $node['attrs']['id'] ?? '';
        $kind = $node['attrs']['kind'] ?? 'default';
        $inner = $this->renderChildren($node, $ctx, $id);

        return '<figure data-id="'.$this->esc($id).'" class="figure figure-'.$this->esc($kind).'">'.$inner.'</figure>';
    }

    /** @param PmNode $node */
    private function renderCaption(array $node, RenderContext $ctx, ?string $parentId): string
    {
        $number = $parentId !== null ? ($ctx->numbers[$parentId] ?? null) : null;
        $kindPrefix = ($parentId !== null && ($ctx->kinds[$parentId] ?? null) === 'table') ? 'Table ' : 'Figure ';
        $num = $number !== null ? '<span class="num">'.$kindPrefix.$this->esc($number).'</span>' : '';

        return '<figcaption data-id="'.$this->id($node)."\">{$num}".$this->renderChildren($node, $ctx).'</figcaption>';
    }

    /** @param PmNode $node */
    private function renderTable(array $node, RenderContext $ctx): string
    {
        $open = '<table class="doc-table" data-id="'.$this->id($node).'">';

        // On paper a header row is repeated on every page the table runs over, as in the editor. Only the print
        // surface marks it up as one: the stored and shared HTML keep the shape they have always had.
        if ($ctx->mode === 'print' && $this->hasHeaderRow($node)) {
            $rows = $node['content'] ?? [];
            $header = $this->renderChildren(['content' => array_slice($rows, 0, 1)] + $node, $ctx);
            $body = $this->renderChildren(['content' => array_slice($rows, 1)] + $node, $ctx);

            return $open.'<thead>'.$header.'</thead><tbody>'.$body.'</tbody></table>';
        }

        return $open.'<tbody>'.$this->renderChildren($node, $ctx).'</tbody></table>';
    }

    /**
     * Whether a table's first row is a header: every cell in it is a header cell of one row, and rows follow it. The
     * editor's own test is hasHeaderRow() in resources/js/editor/pagination/units.js.
     *
     * @param  PmNode  $node
     */
    private function hasHeaderRow(array $node): bool
    {
        $rows = $node['content'] ?? [];
        $cells = $rows[0]['content'] ?? [];
        if (count($rows) < 2 || $cells === []) {
            return false;
        }
        foreach ($cells as $cell) {
            if (($cell['type'] ?? null) !== 'tableHeader' || (int) ($cell['attrs']['rowspan'] ?? 1) !== 1) {
                return false;
            }
        }

        return true;
    }

    /** @param PmNode $node */
    private function renderTableCell(string $tag, array $node, RenderContext $ctx): string
    {
        $attrs = $node['attrs'] ?? [];
        $extra = ' data-id="'.$this->id($node).'"';
        if (isset($attrs['colspan'])) {
            $extra .= ' colspan="'.$this->esc($attrs['colspan']).'"';
        }
        if (isset($attrs['rowspan'])) {
            $extra .= ' rowspan="'.$this->esc($attrs['rowspan']).'"';
        }

        return "<{$tag}{$extra}>".$this->renderChildren($node, $ctx)."</{$tag}>";
    }

    /** @param PmNode $node */
    private function renderToc(array $node, RenderContext $ctx): string
    {
        $depth = $node['attrs']['depth'] ?? 3;
        $items = implode('', array_map(function (array $entry): string {
            $level = $entry['level'];
            $href = $this->esc($entry['id']);
            $number = $this->esc($entry['number']);
            $text = $this->esc($entry['text']);

            return '<li class="toc-level-'.$this->esc($level)."\"><a href=\"#{$href}\"><span class=\"num\">{$number}</span>{$text}</a></li>";
        }, $ctx->toc));

        return '<nav class="toc" data-id="'.$this->id($node).'" data-depth="'.$this->esc($depth)."\"><ol>{$items}</ol></nav>";
    }

    /** @param PmNode $node */
    private function renderSectionBreak(array $node): string
    {
        $attrs = $node['attrs'] ?? [];
        $setup = $attrs;
        unset($setup['id']);
        $json = $this->esc(json_encode($setup) ?: '{}');

        return '<div class="section-break" data-id="'.$this->id($node)."\" data-setup='{$json}'></div>";
    }

    /** @param PmNode $node */
    private function renderCallout(array $node, RenderContext $ctx): string
    {
        $tone = $node['attrs']['tone'] ?? 'info';

        return $this->wrapBlock('aside', $node, $ctx, $this->renderChildren($node, $ctx), ['class' => 'callout callout-'.$tone]);
    }

    /** @param PmNode $node */
    private function renderColumns(array $node, RenderContext $ctx): string
    {
        $count = $node['attrs']['count'] ?? count($node['content'] ?? []);
        // Clamped, not just escaped: the value lands inside a `style`
        // attribute and CssBuilder's grid only makes sense for 2-4 tracks,
        // which is also what the node's content expression (`column{2,4}`)
        // allows.
        $count = is_numeric($count) ? (int) $count : DocumentSchema::MIN_COLUMNS;
        $count = max(DocumentSchema::MIN_COLUMNS, min(DocumentSchema::MAX_COLUMNS, $count));
        $inner = $this->renderChildren($node, $ctx);

        return '<div class="columns" data-id="'.$this->id($node).'" style="--cols:'.$count.'">'.$inner.'</div>';
    }

    /** @param PmNode $node */
    private function renderCrossRef(array $node, RenderContext $ctx): string
    {
        $attrs = $node['attrs'] ?? [];
        $targetId = $this->esc($attrs['targetId'] ?? '');
        $label = $attrs['label'] ?? null;
        if ($label !== null && $label !== '') {
            return "<a class=\"xref\" href=\"#{$targetId}\">".$this->esc($label).'</a>';
        }

        $kindLabel = match ($attrs['kind'] ?? 'heading') {
            'figure' => 'Figure',
            'table' => 'Table',
            default => 'Section',
        };
        $number = $ctx->numbers[$attrs['targetId'] ?? ''] ?? null;
        if ($number !== null) {
            return "<a class=\"xref\" href=\"#{$targetId}\">".$this->esc("{$kindLabel} {$number}").'</a>';
        }

        return "<a class=\"xref xref-broken\" href=\"#{$targetId}\">?</a>";
    }

    /** @param PmNode $node */
    private function renderVariable(array $node, RenderContext $ctx): string
    {
        $key = $node['attrs']['key'] ?? '';

        return $this->esc($ctx->vars[$key] ?? "{{{$key}}}");
    }

    /** @param PmNode $node */
    private function renderText(array $node): string
    {
        $html = $this->esc($node['text'] ?? '');
        foreach ($node['marks'] ?? [] as $mark) {
            $html = $this->wrapMark($mark, $html);
        }

        return $html;
    }

    /** @param PmMark $mark */
    private function wrapMark(array $mark, string $html): string
    {
        return match ($mark['type'] ?? '') {
            'bold' => "<strong>{$html}</strong>",
            'italic' => "<em>{$html}</em>",
            'underline' => "<u>{$html}</u>",
            'strike' => "<s>{$html}</s>",
            'code' => "<code>{$html}</code>",
            'highlight' => "<mark>{$html}</mark>",
            'subscript' => "<sub>{$html}</sub>",
            'superscript' => "<sup>{$html}</sup>",
            'textStyle' => $this->wrapTextStyle($mark, $html),
            'link' => $this->wrapLink($mark, $html),
            default => $html,
        };
    }

    /** @param PmMark $mark */
    private function wrapTextStyle(array $mark, string $html): string
    {
        $color = $mark['attrs']['color'] ?? null;
        if (is_string($color) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $color) === 1) {
            return '<span style="color:'.$this->esc($color).'">'.$html.'</span>';
        }

        return $html;
    }

    /** @param PmMark $mark */
    private function wrapLink(array $mark, string $html): string
    {
        $href = $mark['attrs']['href'] ?? '';
        if (! is_string($href) || preg_match('#^(https?://|mailto:)#i', $href) !== 1) {
            return $html;
        }

        return '<a href="'.$this->esc($href).'" rel="noopener noreferrer">'.$html.'</a>';
    }
}
