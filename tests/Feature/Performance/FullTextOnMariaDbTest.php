<?php

namespace Tests\Feature\Performance;

use App\Documents\DocumentStore;
use App\Models\Document;
use App\Models\User;
use App\Search\DocumentSearch;
use App\Search\FullTextIndex;
use Database\Seeders\DocumentStyleSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The same search on MariaDB. Its full-text index only sees rows that are saved for good, so these tests save for good (and the tables are emptied
 * again) instead of running inside a transaction that is undone. Skipped on SQLite: FullTextSearchTest is the one for that.
 */
class FullTextOnMariaDbTest extends TestCase
{
    use DatabaseTruncation;

    private User $user;

    protected function setUp(): void
    {
        if (! in_array(getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? 'sqlite'), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MariaDB only.');
        }

        parent::setUp();
        config(['docs.fulltext' => true]);
        app(FullTextIndex::class)->forget();
        $this->seed(DocumentStyleSeeder::class);
        $this->user = User::factory()->withPersonalTeam()->create();
    }

    private function doc(string $title, string $body): Document
    {
        $doc = app(DocumentStore::class)->create($this->user, $title);
        $doc->forceFill(['search_text' => $body])->save();

        return $doc;
    }

    /** @return list<string> */
    private function titles(string $query): array
    {
        app()->forgetScopedInstances();

        return app(DocumentSearch::class)->search($this->user, $query)->pluck('title')->all();
    }

    public function test_words_are_found_by_their_start_all_required_and_titles_first(): void
    {
        $this->assertTrue(app(FullTextIndex::class)->onMariaDb());
        $this->doc('Quarterly plan', 'The supplier invoices were reconciled in October by HR.');
        $this->doc('Invoices register', 'A list of every invoice we paid.');
        $notes = $this->doc('Holiday rota', 'Nothing about money here.');

        $this->assertSame(['Invoices register', 'Quarterly plan'], $this->titles('invoic'));
        $this->assertSame(['Quarterly plan'], $this->titles('supplier octob'));
        $this->assertSame([], $this->titles('supplier holiday'));
        $this->assertSame(['Holiday rota'], $this->titles('rota'));
        $this->assertSame(['Invoices register'], $this->titles('ster'), 'a title still matches inside a word');
        $this->assertSame(['Quarterly plan'], $this->titles('hr invoices'), 'words the index leaves out are looked for in the text');
        $this->assertSame(['Holiday rota'], $this->titles('about'));
        $this->assertSame([], $this->titles('"+-*()<>~@'));

        $notes->forceFill(['search_text' => 'plums only'])->save();
        $this->assertSame([], $this->titles('money'));
        $this->assertSame(['Holiday rota'], $this->titles('plums'));
    }

    public function test_the_indexes_can_be_taken_away_and_made_again(): void
    {
        $this->doc('Plan', 'zebrafinch');
        $index = app(FullTextIndex::class);
        $index->uninstall();
        $this->assertFalse($index->onMariaDb());
        $this->assertSame(['Plan'], $this->titles('zebrafinch'), 'without them the text itself is read');

        $this->artisan('search:rebuild')->assertSuccessful();
        $index->forget();
        $this->assertTrue($index->onMariaDb());
        $this->assertTrue(Schema::hasIndex('documents', 'documents_fulltext'));
    }
}
