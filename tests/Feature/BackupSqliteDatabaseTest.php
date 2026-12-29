<?php

namespace Tests\Feature;

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schedule;
use Tests\TestCase;

/**
 * Documents, revisions and comments exist nowhere else, so the production SQLite file is copied
 * nightly by the scheduler. The copy uses SQLite's online backup API
 * (consistent even with writers active) and keeps the newest N files.
 */
class BackupSqliteDatabaseTest extends TestCase
{
    public function test_it_copies_a_file_database_and_prunes_old_copies(): void
    {
        $dir = sys_get_temp_dir().'/doc-backup-'.uniqid();
        mkdir($dir);
        $backups = $dir.'/backups';
        mkdir($backups);
        $db = $dir.'/database.sqlite';

        $source = new \SQLite3($db);
        $source->exec('create table t (id integer primary key, name text)');
        $source->exec("insert into t (name) values ('kept')");
        $source->close();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', $db);
        $this->app->useStoragePath($dir);

        foreach (['2020-01-01', '2020-01-02', '2020-01-03'] as $day) {
            touch($backups."/doc-{$day}.sqlite");
        }

        $this->artisan('doc:backup-database', ['--keep' => 2])
            ->expectsOutputToContain('Backup written to')
            ->assertSuccessful();

        $today = $backups.'/doc-'.now()->format('Y-m-d').'.sqlite';
        $this->assertFileExists($today);

        $copy = new \SQLite3($today, SQLITE3_OPEN_READONLY);
        $this->assertSame('kept', $copy->querySingle('select name from t'));
        $copy->close();

        $remaining = array_map('basename', glob($backups.'/doc-*.sqlite') ?: []);
        sort($remaining);
        $this->assertSame(['doc-2020-01-03.sqlite', basename($today)], $remaining);
    }

    public function test_it_does_nothing_for_an_in_memory_database(): void
    {
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');

        $this->artisan('doc:backup-database')
            ->expectsOutputToContain('nothing to back up')
            ->assertSuccessful();
    }

    /** The copy itself is made and restored on a real MariaDB in the rehearsal (.github/workflows/mariadb.yml). */
    public function test_on_mariadb_the_deploys_own_script_makes_the_copy_and_old_ones_go(): void
    {
        $dir = $this->onMariaDb();
        foreach (['2020-01-01', '2020-01-02'] as $day) {
            touch($dir."/backups/doc-{$day}.sql.gz");
        }
        Process::fake(function (PendingProcess $process) {
            file_put_contents($process->environment['OUT'], 'dump of '.$process->environment['DB_DATABASE']);

            return Process::result('31');
        });

        $this->artisan('doc:backup-database', ['--keep' => 2, '--no-files' => true])->assertSuccessful();

        $names = array_map('basename', glob($dir.'/backups/*') ?: []);
        sort($names);
        $this->assertSame(['doc-2020-01-02.sql.gz', 'doc-'.now()->format('Y-m-d').'.sql.gz'], $names);
        $this->assertSame('dump of docs_live', file_get_contents($dir.'/backups/'.$names[1]));
        Process::assertRan(fn (PendingProcess $process) => str_ends_with($process->command[1], 'scripts/deploy/mariadb-copy.php'));
    }

    public function test_a_failed_copy_on_mariadb_is_said_and_leaves_nothing_behind(): void
    {
        $dir = $this->onMariaDb();
        Process::fake(fn () => Process::result('', 'no connection', 1));

        $this->artisan('doc:backup-database')->expectsOutputToContain('no connection')->assertFailed();

        $this->assertSame([], glob($dir.'/backups/*'));
    }

    /** The probe must not stay silent about a missing copy only because the database is MariaDB. */
    public function test_the_probe_counts_copies_made_on_mariadb(): void
    {
        $dir = $this->onMariaDb();
        $probe = fn () => $this->getJson('/up/scheduler')->json('backup');
        $this->assertNull($probe()['age_seconds'] ?? null);
        $this->assertNotNull($probe());

        touch($dir.'/backups/doc-2020-01-01.sql.gz', now()->subHour()->timestamp);
        $this->assertEqualsWithDelta(3600, $probe()['age_seconds'], 5);
    }

    private function onMariaDb(): string
    {
        $dir = sys_get_temp_dir().'/doc-backup-'.uniqid();
        mkdir($dir.'/backups', recursive: true);
        config()->set('database.default', 'elsewhere');
        config()->set('database.connections.elsewhere', ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '1', 'database' => 'docs_live', 'username' => 'nobody', 'password' => '']);
        $this->app->useStoragePath($dir);

        return $dir;
    }

    public function test_it_is_scheduled_nightly(): void
    {
        // routes/console.php is only read once a console command has run.
        $this->artisan('schedule:list')->run();

        $events = collect(Schedule::events())->map(fn ($e) => [$e->command, $e->expression]);

        $this->assertTrue($events->contains(fn ($e) => str_contains((string) $e[0], 'doc:backup-database') && $e[1] === '35 2 * * *'));
    }
}
