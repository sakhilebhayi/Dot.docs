<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** For undoing migrations. MariaDB needs an index behind every reference and refuses to drop the one it leans on. */
class ReferenceIndexes
{
    /**
     * Runs $undo, then gives every reference of these tables that lost its index a new one.
     *
     * @param  list<string>  $tables
     */
    public static function keptFor(array $tables, Closure $undo): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $undo();

            return;
        }

        Schema::withoutForeignKeyConstraints(function () use ($tables, $undo) {
            $undo();

            foreach (array_filter($tables, Schema::hasTable(...)) as $table) {
                $indexes = array_column(Schema::getIndexes($table), 'columns');

                foreach (Schema::getForeignKeys($table) as $key) {
                    $columns = $key['columns'];
                    $behind = array_filter($indexes, fn (array $index): bool => array_slice($index, 0, count($columns)) === $columns);

                    if ($behind === []) {
                        Schema::table($table, fn (Blueprint $t) => $t->index($columns, $key['name']));
                        $indexes[] = $columns;
                    }
                }
            }
        });
    }
}
