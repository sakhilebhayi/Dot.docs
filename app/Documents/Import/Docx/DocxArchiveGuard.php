<?php

namespace App\Documents\Import\Docx;

use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Refuse a decompression bomb, or a file that breaks off half way, BEFORE PhpWord unpacks it.
 *
 * IOFactory::load() unzips the whole archive and DOM-parses it with no
 * size guard of its own, and a PHP memory-limit fatal cannot be caught —
 * so a file inside DocumentImportController's 20 MB upload cap, filled
 * with highly compressible XML, takes the worker down instead of getting
 * the 422 the import path promises. ZipArchive reads each entry's
 * declared uncompressed size straight out of the central directory
 * without inflating anything, which is what makes this cheap enough to
 * run on every import. (A lying central directory buys an attacker
 * little: libzip stops reading an entry at the size it declared.)
 *
 * Not a zip at all is NOT this class's business — IOFactory's own
 * failure is already answered with a 422 by the controller.
 */
final class DocxArchiveGuard
{
    public function __construct(
        private int $maxEntryBytes,
        private int $maxTotalBytes,
    ) {}

    public function check(string $path): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            return;
        }

        $total = 0;
        $parts = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $total += $size = is_array($stat) ? $stat['size'] : 0;

            if ($size > $this->maxEntryBytes || $total > $this->maxTotalBytes) {
                $zip->close();

                abort(422, 'This file is too large to import.');
            }

            $name = is_array($stat) ? $stat['name'] : '';
            if (preg_match('#^/?(word/.*\.xml|.*\.rels)$#i', $name) === 1) {
                $parts[] = $name;
            }
        }

        $zip->close();

        foreach ($parts as $part) {
            $this->assertReadable($path, $part);
        }
    }

    /**
     * Since 1.4 PhpWord reads with libxml's errors switched off, so a part that breaks off half way comes back as a
     * shorter document, not as a failure, and importing it would replace what the writer had. Read it to the end first
     * (streaming, constant memory); the caller answers this exception like any other file it cannot read.
     */
    private function assertReadable(string $path, string $part): void
    {
        $before = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader;

        try {
            // LIBXML_NONET: never fetch anything named inside the file.
            if (! $reader->open('zip://'.$path.'#'.$part, null, LIBXML_NONET | LIBXML_COMPACT)) {
                throw new RuntimeException("The part {$part} could not be opened.");
            }
            while ($reader->read()) {
                // to the end, or to the first thing that is not XML
            }
            foreach (libxml_get_errors() as $error) {
                if ($error->level === LIBXML_ERR_FATAL) {
                    throw new RuntimeException("The part {$part} is not readable XML.");
                }
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }
    }
}
