<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>{{ $title }}</title>
    <style>
        {!! $css !!}
        @page {
            size: {{ $setup->size }} {{ $setup->orientation }};
            margin: {{ $page['top'] }}pt {{ $page['right'] }}pt {{ $page['bottom'] }}pt {{ $page['left'] }}pt;
        }
        /*
         * The header and footer stand between the left and right margins, in the middle of the top and bottom ones,
         * exactly as in the editor. One line each, placed by its own middle: the PDF renderer has no flex.
         */
        .print-header,
        .print-footer {
            position: fixed;
            left: 0;
            right: 0;
            overflow: hidden;
            white-space: nowrap;
            font-family: {{ $bandFont }};
            font-size: {{ $bandSize }}pt;
            height: {{ $bandLine }}pt;
            line-height: {{ $bandLine }}pt;
            color: {{ $bandColour }};
        }
        .print-header {
            top: -{{ $page['top'] / 2 + $bandLine / 2 }}pt;
            text-align: {{ $setup->headerAlign }};
        }
        .print-footer {
            bottom: -{{ $page['bottom'] / 2 + $bandLine / 2 }}pt;
            text-align: {{ $setup->footerAlign }};
        }
        /* No picture is wider or taller than the page it has to stand on. */
        .paper img { max-width: 100%; max-height: {{ $bodyHeight }}pt; }
        /* Company letterhead and disclaimer (R2-3c). A table, not flex: the PDF renderer lays tables out reliably. */
        .brand-letterhead { width: 100%; border-collapse: collapse; margin: 0 0 8mm; border-bottom: 0.5pt solid #d5d1c7; }
        .brand-letterhead td { vertical-align: middle; padding: 0 0 4mm; }
        .brand-letterhead .logo { width: 1%; padding-right: 5mm; }
        .brand-letterhead img { max-height: 16mm; max-width: 50mm; }
        .brand-letterhead .name { margin: 0; font-size: 14pt; font-weight: 600; }
        .brand-letterhead .contact { margin: 1mm 0 0; font-size: 8.5pt; color: #5d5e5a; }
        .brand-disclaimer { margin-top: 10mm; padding-top: 3mm; border-top: 0.5pt solid #d5d1c7; font-size: 8pt; font-style: italic; color: #5d5e5a; }
    </style>
</head>
<body>
    <div class="print-header">{!! $headerHtml !!}</div>

    <div class="paper">
        @if ($brand)
            <table class="brand-letterhead" role="presentation">
                <tr>
                    @if ($brand['logo'])
                        <td class="logo"><img src="{{ $brand['logo'] }}" alt="{{ $brand['name'] }}"></td>
                    @endif
                    <td>
                        <p class="name" style="color: {{ $brand['colour'] }}">{{ $brand['name'] }}</p>
                        @if ($brand['contact'] !== '')
                            <p class="contact">{{ $brand['contact'] }}</p>
                        @endif
                    </td>
                </tr>
            </table>
        @endif

        {!! $body !!}

        @if ($brand && $brand['disclaimer'] !== '')
            <p class="brand-disclaimer">{{ $brand['disclaimer'] }}</p>
        @endif
    </div>

    <div class="print-footer">{!! $footerHtml !!}</div>

    @if ($pageTexts !== [])
    <script type="text/php">
    if (isset($pdf)) {
        $pdf->page_script(function ($page, $pages, $canvas, $metrics) {
            @foreach ($pageTexts as $band)
            \App\Print\PageBandPainter::paint($canvas, $metrics, $page, $pages, {!! $band['literal'] !!}, '{{ $band['align'] }}', {{ $band['left'] }}, {{ $band['width'] }}, {{ $band['middle'] }}, '{{ $bandFont }}', {{ $bandSize }}, [{{ $bandRgb }}]);
            @endforeach
        });
    }
    </script>
    @endif
</body>
</html>
