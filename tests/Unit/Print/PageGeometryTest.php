<?php

namespace Tests\Unit\Print;

use App\Print\PageBandPainter;
use App\Print\PageSetup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The PDF's side of the page geometry. Its twin is tests/js/pagination.geometry.test.js. */
class PageGeometryTest extends TestCase
{
    /** @return iterable<string, array{0:string, 1:float}> */
    public static function lengths(): iterable
    {
        yield 'points' => ['12pt', 12.0];
        yield 'pixels are not points' => ['96px', 72.0];
        yield 'millimetres' => ['25.4mm', 72.0];
        yield 'centimetres' => ['2.54cm', 72.0];
        yield 'inches' => ['1in', 72.0];
        yield 'percent of the width' => ['10%', 50.0];
        yield 'not a length' => ['wide', 0.0];
    }

    #[DataProvider('lengths')]
    public function test_a_length_in_points(string $length, float $points): void
    {
        $this->assertEqualsWithDelta($points, PageSetup::toPoints($length, 500), 0.001);
    }

    public function test_landscape_turns_the_page(): void
    {
        $setup = new PageSetup('Letter', 'landscape', ['top' => '1in', 'right' => '1in', 'bottom' => '1in', 'left' => '2in'], '', '');

        $this->assertSame(['width' => 792.0, 'height' => 612.0, 'top' => 72.0, 'right' => 72.0, 'bottom' => 72.0, 'left' => 144.0], $setup->points());
    }

    public function test_margins_always_leave_a_body(): void
    {
        $page = (new PageSetup('A4', 'portrait', ['top' => '400mm', 'right' => '20mm', 'bottom' => '400mm', 'left' => '20mm'], '', ''))->points();

        $this->assertEqualsWithDelta(72.0, $page['height'] - $page['top'] - $page['bottom'], 0.001);
    }

    public function test_a_line_is_aligned_between_the_margins(): void
    {
        $this->assertSame(50.0, PageBandPainter::start('left', 50, 400, 100));
        $this->assertSame(200.0, PageBandPainter::start('center', 50, 400, 100));
        $this->assertSame(350.0, PageBandPainter::start('right', 50, 400, 100));
    }

    public function test_a_line_too_long_for_the_page_ends_in_an_ellipsis(): void
    {
        $measure = fn (string $line): float => mb_strlen($line) * 10.0;

        $this->assertSame('Page 1', PageBandPainter::fit('Page 1', 60, $measure));
        $this->assertSame('Quart…', PageBandPainter::fit('Quarterly', 60, $measure));
    }
}
