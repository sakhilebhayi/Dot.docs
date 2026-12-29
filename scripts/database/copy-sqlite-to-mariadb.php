<?php

/*
 * Copies every row of a SQLite database into an empty MariaDB (or MySQL) database whose tables were already made by `php artisan migrate`, then
 * compares the two. The SQLite file is opened read-only and is never changed.
 *
 *   SOURCE=/path/database.sqlite DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=name DB_USERNAME=user DB_PASSWORD=... \
 *       php scripts/database/copy-sqlite-to-mariadb.php [--verify]
 *
 * --verify compares only. The exit code is 0 only when every table has the same rows with the same values and no reference points nowhere. Table
 * names and counts are printed, never a value: the rows can be personal.
 *
 * Left behind on purpose: the cache and its locks, and SQLite's own full-text search tables (a virtual table and the ones it keeps its words in):
 * MariaDB makes its search index from the rows themselves. The target must be empty: a table with rows stops the copy before anything is written.
 * The migrations themselves put the shipped templates in; while nobody is in the target yet, those make way for the ones in the source.
 */

const LEFT_BEHIND = ['cache', 'cache_locks'];
const FILLED_BY_MIGRATIONS = ['document_templates'];
const BATCH = 200;

function stop(string $message): never
{
    fwrite(STDERR, "STOPPED: {$message}\n");
    exit(1);
}

function quoted(string $name): string
{
    return '`'.str_replace('`', '``', $name).'`';
}

/** One value written the same way whichever database it came from. */
function normal(mixed $value, string $type): ?string
{
    if ($value === null) {
        return null;
    }
    if (preg_match('/^(decimal|float|double)/', $type)) {
        return rtrim(rtrim(sprintf('%.10F', (float) $value), '0'), '.');
    }
    if (preg_match('/^(datetime|timestamp)/', $type)) {
        // SQLite keeps what it was given, so a date can arrive with or without a time.
        return (new DateTimeImmutable((string) $value, new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }

    if ($type === 'date') {
        // Laravel gives SQLite a date with midnight behind it; MariaDB keeps the day. A real time behind it would be lost, so that counts as different.
        return preg_replace('/[ T]00:00(:00(\.0+)?)?$/', '', (string) $value);
    }

    return (string) $value;
}

$source = (string) getenv('SOURCE');
is_file($source) || stop('SOURCE is not a file');
$lite = new PDO('sqlite:'.$source, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
$name = (string) getenv('DB_DATABASE');
$maria = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', getenv('DB_HOST') ?: '127.0.0.1', getenv('DB_PORT') ?: '3306', $name),
    (string) getenv('DB_USERNAME'), (string) getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
// Strict, so that a value that does not fit stops the copy instead of being cut. UTC, as the application writes it.
$maria->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_VALUE_ON_ZERO', time_zone = '+00:00'");
$lite->exec('BEGIN');

$inSource = $lite->query("select name from sqlite_master m where type = 'table' and name not like 'sqlite_%' and not exists (select 1 from sqlite_master v where v.sql like 'create virtual table%' and (v.name = m.name or substr(m.name, 1, length(v.name) + 1) = v.name || '_')) order by name")->fetchAll(PDO::FETCH_COLUMN);
$columns = [];
$listed = $maria->prepare('select table_name t, column_name c, column_type y, extra e from information_schema.columns where table_schema = ? order by table_name, ordinal_position');
$listed->execute([$name]);
foreach ($listed as $row) {
    $columns[$row['t']][$row['c']] = ['type' => strtolower($row['y']), 'made' => str_contains(strtolower($row['e']), 'generated')];
}
$tables = array_values(array_diff($inSource, LEFT_BEHIND));
($missing = array_diff($tables, array_keys($columns))) === [] || stop('not in the target: '.implode(', ', $missing));

$shared = [];
foreach ($tables as $table) {
    $from = array_column($lite->query('pragma table_xinfo('.$lite->quote($table).')')->fetchAll(PDO::FETCH_ASSOC), 'hidden', 'name');
    $kept = array_keys(array_filter($from, fn ($hidden) => (int) $hidden === 0));
    ($lost = array_diff($kept, array_keys($columns[$table]))) === [] || stop("{$table}: columns not in the target: ".implode(', ', $lost));
    $shared[$table] = array_values(array_filter($kept, fn (string $column) => ! $columns[$table][$column]['made']));
}

if (! in_array('--verify', $argv, true)) {
    $new = (int) $maria->query('select count(*) from users')->fetchColumn() === 0;
    $makeWay = $new ? FILLED_BY_MIGRATIONS : [];
    foreach ($tables as $table) {
        if ($table !== 'migrations' && ! in_array($table, $makeWay, true) && (int) $maria->query('select count(*) from '.quoted($table))->fetchColumn() > 0) {
            stop("{$table} in the target already has rows");
        }
    }
    // The order of the tables does not matter while the checks are off. References are checked for every row afterwards.
    $maria->exec('SET SESSION foreign_key_checks = 0');
    $maria->beginTransaction();
    foreach (['migrations', ...$makeWay] as $table) {
        $maria->exec('delete from '.quoted($table));
    }
    foreach ($tables as $table) {
        $names = $shared[$table];
        $rows = $lite->query('select '.implode(', ', array_map('quoted', $names)).' from '.quoted($table));
        $rows->setFetchMode(PDO::FETCH_NUM);
        $into = 'insert into '.quoted($table).' ('.implode(', ', array_map('quoted', $names)).') values ';
        $one = '('.implode(', ', array_fill(0, count($names), '?')).')';
        // One statement holds at most 65,535 values.
        $size = max(1, min(BATCH, intdiv(60000, count($names))));
        $batch = [];
        $write = function () use (&$batch, $maria, $into, $one, $table): void {
            if ($batch === []) {
                return;
            }
            try {
                $maria->prepare($into.implode(', ', array_fill(0, count($batch), $one)))->execute(array_merge(...$batch));
            } catch (PDOException $e) {
                // The database's own message can quote a value.
                stop("{$table}: the target refused a row (".($e->errorInfo[1] ?? 'unknown').', '.preg_replace("/'[^']*'/", "'...'", (string) ($e->errorInfo[2] ?? '')).')');
            }
            $batch = [];
        };
        foreach ($rows as $row) {
            $batch[] = $row;
            if (count($batch) >= $size) {
                $write();
            }
        }
        $write();
    }
    $maria->commit();
    $maria->exec('SET SESSION foreign_key_checks = 1');
}

$wrong = [];
$total = 0;
foreach ($tables as $table) {
    $digest = function (PDO $db) use ($table, $shared, $columns): array {
        $rows = $db->query('select '.implode(', ', array_map('quoted', $shared[$table])).' from '.quoted($table));
        $rows->setFetchMode(PDO::FETCH_NUM);
        $marks = [];
        foreach ($rows as $row) {
            foreach ($row as $i => $value) {
                $row[$i] = normal($value, $columns[$table][$shared[$table][$i]]['type']);
            }
            $marks[] = hash('sha256', serialize($row), true);
        }
        // Rows in any order: sort their marks.
        sort($marks, SORT_STRING);

        return [count($marks), hash('sha256', implode('', $marks))];
    };
    [$there, $a] = $digest($lite);
    [$here, $b] = $digest($maria);
    $total += $here;
    if ($there !== $here || $a !== $b) {
        $wrong[] = $table;
        echo "DIFFERENT {$table}: {$there} rows in SQLite, {$here} in the target\n";
    } elseif ($here > 0) {
        echo "same      {$table}: {$here}\n";
    }
}

$keys = $maria->prepare('select constraint_name k, table_name t, column_name c, referenced_table_name rt, referenced_column_name rc from information_schema.key_column_usage where table_schema = ? and referenced_table_name is not null order by table_name, constraint_name, ordinal_position');
$keys->execute([$name]);
$references = [];
foreach ($keys as $key) {
    $references[$key['t'].'.'.$key['k']][] = $key;
}
foreach ($references as $label => $parts) {
    $on = implode(' and ', array_map(fn (array $p) => 'p.'.quoted($p['rc']).' = c.'.quoted($p['c']), $parts));
    $set = implode(' and ', array_map(fn (array $p) => 'c.'.quoted($p['c']).' is not null', $parts));
    $lost = (int) $maria->query('select count(*) from '.quoted($parts[0]['t']).' c where '.$set.' and not exists (select 1 from '.quoted($parts[0]['rt']).' p where '.$on.')')->fetchColumn();
    if ($lost > 0) {
        $wrong[] = $label;
        echo "LOST      {$label}: {$lost} rows point nowhere\n";
    }
}

echo count($tables).' tables, '.$total.' rows, '.count($references)." references checked\n";
$wrong === [] || stop(count($wrong).' differences');
echo "THE SAME\n";
