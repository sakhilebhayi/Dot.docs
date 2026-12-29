<?php

namespace Tests\Unit\Search;

use App\Search\FullTextIndex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which words MariaDB's index can answer, and which are looked for in the text itself. */
class WordsOnMariaDbTest extends TestCase
{
    /** @return array<string, array{string, list<string>, list<string>}> */
    public static function searches(): array
    {
        return [
            'words the index holds' => ['Supplier octob', ['supplier', 'octob'], []],
            'a word of two letters' => ['HR policy', ['policy'], ['hr']],
            'a small word' => ['who we are', [], ['who', 'we', 'are']],
            'search signs are not read as such' => ['+cash* -flow "(x)"', ['cash', 'flow'], []],
            'a single letter is left out' => ["don't", ['don'], []],
            'a word longer than the index holds' => [str_repeat('a', 85), [], [str_repeat('a', 85)]],
            'nothing' => ['+ - *', [], []],
        ];
    }

    /**
     * @param  list<string>  $held
     * @param  list<string>  $others
     */
    #[DataProvider('searches')]
    public function test_words_are_sorted_by_who_can_find_them(string $typed, array $held, array $others): void
    {
        $this->assertSame([$held, $others], FullTextIndex::wordsOnMariaDb($typed));
    }
}
