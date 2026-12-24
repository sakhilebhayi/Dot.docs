<?php

namespace App\Documents\Export\Docx;

use App\Documents\DocumentMedia;
use App\Documents\Schema\DocumentSchema;
use PhpOffice\PhpWord\Element\Cell;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\Element\TextRun;
use PhpOffice\PhpWord\Shared\Converter;
use Throwable;

/**
 * Embeds an `image` node's picture, block-level or inline.
 *
 * @phpstan-import-type PmNode from DocumentSchema
 */
final class DocxImageWriter
{
    public function __construct(private DocxContext $context) {}

    /**
     * Only images this application actually stores are embedded: a remote
     * `https://` src would make the export fetch an arbitrary URL server-side
     * on every download, and a missing local file must not abort the whole
     * document.
     *
     * @param  PmNode  $node
     */
    public function writeImage(array $node, Section|Cell|TextRun $container): void
    {
        $src = $node['attrs']['src'] ?? null;
        if (! is_string($src)) {
            return;
        }
        // A detached run (DocxBlockWriter::writeHeading()'s Title run) is not
        // in the document's element tree, so an image added to it would never
        // reach the media collection and would write a picture reference
        // pointing at nothing. getPhpWord() is documented as never null, but
        // an element never added to a container has none.
        // @phpstan-ignore identical.alwaysFalse
        if ($container->getPhpWord() === null) {
            return;
        }
        $path = DocumentMedia::exportPath($src, $this->context->mediaOwner);
        if ($path === null) {
            return;
        }

        $style = [];
        $width = $node['attrs']['width'] ?? null;
        if (is_numeric($width) && (float) $width > 0) {
            $style['width'] = Converter::pixelToPoint((float) $width);
        }

        try {
            $container->addImage($path, $style);
        } catch (Throwable) {
            // An unreadable or unsupported picture is not a reason to fail
            // the export; the rest of the document still exports.
        }
    }
}
