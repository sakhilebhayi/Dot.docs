<?php

namespace App\Print;

use Dompdf\Canvas;
use Dompdf\FontMetrics;

/**
 * Draws a running header or footer that carries a page number onto one PDF page. The number is only known while
 * dompdf lays the pages out, so these bands cannot be HTML; they are drawn where PrintRenderer's HTML bands and the
 * editor's sheets (resources/css/paper.css .page-band) put theirs: between the left and right margins, in the middle
 * of the top or bottom one. The width of the text is only known here too, which is why the alignment is worked out
 * per page and "Page 9" and "Page 10" both end at the right margin.
 */
final class PageBandPainter
{
    /**
     * @param  string  $text  with {PAGE_NUM} and {PAGE_COUNT} where the numbers go
     * @param  float  $left  the left margin, in points
     * @param  float  $width  the space between the left and right margins, in points
     * @param  float  $middle  the middle of the margin the band stands in, in points from the top of the page
     * @param  array{0:float,1:float,2:float}  $colour  red, green and blue, 0 to 1
     */
    public static function paint(
        Canvas $canvas,
        FontMetrics $metrics,
        int $page,
        int $pages,
        string $text,
        string $align,
        float $left,
        float $width,
        float $middle,
        string $family,
        float $size,
        array $colour,
    ): void {
        $font = $metrics->getFont($family) ?? $metrics->getFont('Helvetica');
        if ($font === null) {
            return;
        }

        $text = str_replace(['{PAGE_NUM}', '{PAGE_COUNT}'], [(string) $page, (string) $pages], $text);
        $measure = fn (string $line): float => (float) $metrics->getTextWidth($line, $font, $size);
        $text = self::fit($text, $width, $measure);

        $canvas->text(
            self::start($align, $left, $width, $measure($text)),
            $middle - $metrics->getFontHeight($font, $size) / 2,
            $text,
            $font,
            $size,
            $colour,
        );
    }

    /** Where a line of `$textWidth` points starts so that it is aligned between the margins. */
    public static function start(string $align, float $left, float $width, float $textWidth): float
    {
        return $left + match ($align) {
            'center' => ($width - $textWidth) / 2,
            'right' => $width - $textWidth,
            default => 0.0,
        };
    }

    /**
     * A line too long for the space between the margins ends in an ellipsis, as it does in the editor: it never
     * runs off the paper.
     *
     * @param  callable(string): float  $measure
     */
    public static function fit(string $text, float $width, callable $measure): string
    {
        if ($measure($text) <= $width) {
            return $text;
        }
        while ($text !== '' && $measure($text.'…') > $width) {
            $text = mb_substr($text, 0, -1);
        }

        return rtrim($text).'…';
    }
}
