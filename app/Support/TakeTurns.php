<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Changes to the same thing, one after the other. Two people can work in one business at the same moment, so whoever reads, decides
 * and then writes has to hold the thing (or the person, or the business) first.
 *
 * When two changes block each other the database undoes one of them, and that one starts again. A changed model still holds the values of the try
 * that was undone and would save nothing the second time: name it, and it is read again.
 */
final class TakeTurns
{
    public const TRIES = 5;

    /**
     * @template T
     *
     * @param  Closure(): T  $change  may run more than once, so nothing that cannot be undone belongs in it
     * @param  Model  ...$changed  the models $change saves
     * @return T
     */
    public static function on(Model $row, Closure $change, Model ...$changed): mixed
    {
        return self::again(function () use ($row, $change) {
            self::hold($row->getTable(), $row->getKey());

            return $change();
        }, ...$changed);
    }

    /**
     * A turn on one thing, which is read again first: the decision is made on what is saved now, not on what the page showed.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public static function fresh(Model $row, Closure $change, Model ...$changed): mixed
    {
        return self::on($row, function () use ($row, $change) {
            $row->refresh();

            return $change();
        }, ...$changed);
    }

    /**
     * A turn in the whole business, for what has to be the only one of its kind there.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public static function inBusiness(int $teamId, Closure $change, Model ...$changed): mixed
    {
        return self::again(function () use ($teamId, $change) {
            self::hold('teams', $teamId);

            return $change();
        }, ...$changed);
    }

    /**
     * The same without a turn, for changes that need none.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public static function again(Closure $change, Model ...$changed): mixed
    {
        $try = 0;

        return DB::transaction(function () use ($change, $changed, &$try) {
            if (++$try > 1) {
                foreach ($changed as $model) {
                    $model->exists = true;
                    $model->refresh();
                }
            }

            return $change();
        }, self::TRIES);
    }

    /** Written, not only locked: on SQLite, which has no row locks, the write is what makes the next person wait. */
    private static function hold(string $table, mixed $id): void
    {
        DB::table($table)->where('id', $id)->update(['id' => $id]);
    }
}
