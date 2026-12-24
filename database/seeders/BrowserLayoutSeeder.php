<?php

namespace Database\Seeders;

use App\Documents\DocumentStore;
use App\Models\Document;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * One document per page-layout scenario, for tests/Browser/specs/k-pages.spec.ts:
 * one page, two pages, many pages, headings, tables and images, custom margins,
 * no header or footer, manual breaks, nested lists. Fixed text, so a page break
 * lands in the same place on every run.
 */
class BrowserLayoutSeeder extends Seeder
{
    private const SENTENCE = 'The quarterly figures show steady growth across every region, and the team expects the same pattern to hold through the coming year.';

    /** `$reader` may read the document with the table and the pictures, and change nothing. */
    public function run(User $owner, User $reader): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('BrowserLayoutSeeder never runs in production.');
        }

        $margins = ['top' => '40mm', 'right' => '15mm', 'bottom' => '30mm', 'left' => '35mm'];

        $this->make($owner, 'Layout one page', [$this->heading('One page'), $this->paragraph(3)]);
        $this->make($owner, 'Layout two pages', [$this->heading('Two pages'), ...$this->paragraphs(12)]);
        $this->make($owner, 'Layout long', [$this->heading('Long document'), ...$this->paragraphs(90)]);
        $this->make($owner, 'Layout headings', $this->sections(18));
        $shared = $this->make($owner, 'Layout tables and images', [
            $this->heading('Tables and images'),
            ...$this->paragraphs(3),
            $this->table(45),
            ...$this->paragraphs(2),
            $this->image(),
            ...$this->paragraphs(2),
            $this->image(),
            $this->image(),
            ...$this->paragraphs(2),
            ['type' => 'callout', 'attrs' => ['tone' => 'note'], 'content' => $this->paragraphs(2)],
        ]);
        $shared->collaborators()->create(['user_id' => $reader->id, 'role' => 'viewer']);
        $this->make($owner, 'Layout custom margins', [$this->heading('Custom margins'), ...$this->paragraphs(16)], [
            'size' => 'Letter', 'orientation' => 'landscape', 'margins' => $margins,
        ]);
        $this->make($owner, 'Layout no bands', [$this->heading('No header or footer'), ...$this->paragraphs(12)], ['header' => '', 'footer' => '']);
        $this->make($owner, 'Layout manual breaks', [
            $this->heading('Manual breaks'),
            $this->paragraph(2),
            ['type' => 'pageBreak'],
            $this->paragraph(2),
            ['type' => 'pageBreak'],
            $this->paragraph(1),
            ['type' => 'sectionBreak', 'attrs' => ['setup' => []]],
            $this->paragraph(4),
        ]);
        $this->make($owner, 'Layout lists', [
            $this->heading('Lists'),
            ...$this->paragraphs(4),
            ['type' => 'orderedList', 'content' => array_map(fn (int $i): array => ['type' => 'listItem', 'content' => [
                $this->paragraph(1 + $i % 4),
                ['type' => 'bulletList', 'content' => [
                    ['type' => 'listItem', 'content' => [$this->paragraph(1)]],
                    ['type' => 'listItem', 'content' => [$this->paragraph(2)]],
                ]],
            ]], range(1, 14))],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'End of the lists.']]],
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $content
     * @param  array<string, mixed>|null  $pageSetup
     */
    private function make(User $owner, string $title, array $content, ?array $pageSetup = null): Document
    {
        $document = app(DocumentStore::class)->create($owner, $title, ['type' => 'doc', 'content' => $content]);

        if ($pageSetup !== null) {
            $document->update(['page_setup' => $pageSetup]);
        }

        return $document;
    }

    /** @return array<string, mixed> */
    private function heading(string $text, int $level = 1): array
    {
        return ['type' => 'heading', 'attrs' => ['level' => $level], 'content' => [['type' => 'text', 'text' => $text]]];
    }

    /** @return array<string, mixed> */
    private function paragraph(int $sentences): array
    {
        return ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => implode(' ', array_fill(0, $sentences, self::SENTENCE))]]];
    }

    /** @return list<array<string, mixed>> */
    private function paragraphs(int $count): array
    {
        return array_map(fn (int $i): array => $this->paragraph(2 + $i % 4), range(1, $count));
    }

    /** @return list<array<string, mixed>> */
    private function sections(int $count): array
    {
        $blocks = [];
        foreach (range(1, $count) as $i) {
            $blocks[] = $this->heading("Section {$i}", 1 + $i % 3);
            $blocks[] = $this->paragraph(1 + $i % 5);
            $blocks[] = $this->paragraph(2);
        }

        return $blocks;
    }

    /** @return array<string, mixed> */
    private function table(int $rows): array
    {
        $cell = fn (string $type, string $text): array => ['type' => $type, 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]],
        ]];

        return ['type' => 'table', 'content' => [
            ['type' => 'tableRow', 'content' => array_map(fn (string $t): array => $cell('tableHeader', $t), ['Item', 'Owner', 'Amount'])],
            ...array_map(fn (int $i): array => ['type' => 'tableRow', 'content' => [
                $cell('tableCell', "Row {$i}"),
                $cell('tableCell', $i % 7 === 0 ? self::SENTENCE : 'Finance'),
                $cell('tableCell', (string) ($i * 125)),
            ]], range(1, $rows)),
        ]];
    }

    /** @return array<string, mixed> */
    private function image(): array
    {
        return ['type' => 'image', 'attrs' => ['src' => rtrim((string) config('app.url'), '/').'/dot_doc.png', 'alt' => 'A test picture']];
    }
}
