<?php

namespace App\Print;

use App\Models\Document;
use App\Models\DocumentStyle;
use App\Styles\TokenGuard;

/**
 * A document's resolved print/PDF page shape: paper size, orientation,
 * margins and the header/footer templates. fromDocument() merges the
 * document's own $doc->page_setup (Task 1's per-document override, set via
 * DocumentSettings::savePageSetup()) OVER its DocumentStyle's 'page' tokens
 * (see DocumentStyleSeeder) - the document always wins when it sets a
 * value, and unknown/invalid size or orientation values fall back to the
 * defaults below rather than reaching dompdf's @page rule unvalidated.
 */
final class PageSetup
{
    /** @var list<string> */
    public const SIZES = ['A4', 'A3', 'Letter'];

    /** @var list<string> */
    public const ORIENTATIONS = ['portrait', 'landscape'];

    /** @var list<string> */
    public const ALIGNMENTS = ['left', 'center', 'right'];

    /** Where a header or footer stands between the margins unless the document says otherwise. */
    public const DEFAULT_ALIGNMENT = 'left';

    /** Portrait width and height in points: the same sizes as PAGE_SIZES_MM in resources/js/editor/pagination/geometry.js. */
    private const POINTS = [
        'A4' => [210 * self::POINTS_PER_MM, 297 * self::POINTS_PER_MM],
        'A3' => [297 * self::POINTS_PER_MM, 420 * self::POINTS_PER_MM],
        'Letter' => [612.0, 792.0],
    ];

    private const POINTS_PER_MM = 72 / 25.4;

    /** The smallest body a page is left with, whatever its margins say: MIN_BODY_PX in geometry.js. */
    private const MIN_BODY_POINTS = 72.0;

    private const DEFAULT_SIZE = 'A4';

    private const DEFAULT_ORIENTATION = 'portrait';

    /** @var array{top:string,right:string,bottom:string,left:string} */
    private const DEFAULT_MARGINS = ['top' => '25mm', 'right' => '20mm', 'bottom' => '25mm', 'left' => '20mm'];

    /**
     * @param  array{top:string,right:string,bottom:string,left:string}  $margins
     */
    public function __construct(
        public readonly string $size,
        public readonly string $orientation,
        public readonly array $margins,
        public readonly string $header,
        public readonly string $footer,
        public readonly string $headerAlign = self::DEFAULT_ALIGNMENT,
        public readonly string $footerAlign = self::DEFAULT_ALIGNMENT,
    ) {}

    public static function fromDocument(Document $doc, DocumentStyle $style): self
    {
        /** @var array<string,mixed> $styleTokens */
        $styleTokens = $style->tokens['page'] ?? [];
        /** @var array<string,mixed> $override */
        $override = $doc->page_setup ?? [];

        $merged = array_merge($styleTokens, $override);

        $size = $merged['size'] ?? null;
        $size = (is_string($size) && in_array($size, self::SIZES, true)) ? $size : self::DEFAULT_SIZE;

        $orientation = $merged['orientation'] ?? null;
        $orientation = (is_string($orientation) && in_array($orientation, self::ORIENTATIONS, true))
            ? $orientation
            : self::DEFAULT_ORIENTATION;

        $styleMargins = is_array($styleTokens['margins'] ?? null) ? $styleTokens['margins'] : [];
        $overrideMargins = is_array($override['margins'] ?? null) ? $override['margins'] : [];
        $margins = array_merge($styleMargins, $overrideMargins);

        $resolvedMargins = [
            'top' => TokenGuard::length($margins['top'] ?? null, self::DEFAULT_MARGINS['top']),
            'right' => TokenGuard::length($margins['right'] ?? null, self::DEFAULT_MARGINS['right']),
            'bottom' => TokenGuard::length($margins['bottom'] ?? null, self::DEFAULT_MARGINS['bottom']),
            'left' => TokenGuard::length($margins['left'] ?? null, self::DEFAULT_MARGINS['left']),
        ];

        $header = is_string($merged['header'] ?? null) ? $merged['header'] : '';
        $footer = is_string($merged['footer'] ?? null) ? $merged['footer'] : '';

        return new self(
            $size,
            $orientation,
            $resolvedMargins,
            $header,
            $footer,
            self::alignment($merged['headerAlign'] ?? null),
            self::alignment($merged['footerAlign'] ?? null),
        );
    }

    private static function alignment(mixed $value): string
    {
        return is_string($value) && in_array($value, self::ALIGNMENTS, true) ? $value : self::DEFAULT_ALIGNMENT;
    }

    /**
     * The page in points: the PDF's side of the geometry the editor draws from (resolveGeometry() in geometry.js).
     * Both must give the same page, margins that leave no body included, or the export stops matching the screen.
     *
     * @return array{width:float,height:float,top:float,right:float,bottom:float,left:float}
     */
    public function points(): array
    {
        [$width, $height] = self::POINTS[$this->size];
        if ($this->orientation === 'landscape') {
            [$width, $height] = [$height, $width];
        }

        [$top, $bottom] = self::fitMargins(self::toPoints($this->margins['top'], $width), self::toPoints($this->margins['bottom'], $width), $height);
        [$left, $right] = self::fitMargins(self::toPoints($this->margins['left'], $width), self::toPoints($this->margins['right'], $width), $width);

        return ['width' => $width, 'height' => $height, 'top' => $top, 'right' => $right, 'bottom' => $bottom, 'left' => $left];
    }

    /**
     * Two opposite margins, scaled down together when they would leave no body between them.
     *
     * @return array{0:float,1:float}
     */
    private static function fitMargins(float $start, float $end, float $extent): array
    {
        $available = $extent - self::MIN_BODY_POINTS;
        $total = $start + $end;

        return $total > $available ? [$start / $total * $available, $end / $total * $available] : [$start, $end];
    }

    /** A length TokenGuard::length() let through, in points. A percentage is of the page width, as in CSS. */
    public static function toPoints(string $length, float $percentOf = 0.0): float
    {
        if (preg_match('/^(\d+(?:\.\d+)?)(pt|px|mm|cm|in|em|rem|%)$/', $length, $m) !== 1) {
            return 0.0;
        }
        $value = (float) $m[1];

        return match ($m[2]) {
            'px' => $value * 0.75,
            'mm' => $value * self::POINTS_PER_MM,
            'cm' => $value * 10 * self::POINTS_PER_MM,
            'in' => $value * 72,
            'em', 'rem' => $value * 12,
            '%' => $value / 100 * $percentOf,
            default => $value,
        };
    }

    /** @return array{size:string,orientation:string,margins:array{top:string,right:string,bottom:string,left:string},header:string,footer:string,headerAlign:string,footerAlign:string} */
    public function toArray(): array
    {
        return [
            'size' => $this->size,
            'orientation' => $this->orientation,
            'margins' => $this->margins,
            'header' => $this->header,
            'footer' => $this->footer,
            'headerAlign' => $this->headerAlign,
            'footerAlign' => $this->footerAlign,
        ];
    }
}
