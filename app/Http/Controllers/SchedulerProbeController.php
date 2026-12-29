<?php

namespace App\Http\Controllers;

use App\Jobs\QueueHeartbeat;
use App\Support\EssentialCron;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Public liveness probe for the cron-driven scheduler and, where the platform runs one, its queue worker.
 *
 * Same contract as Dot.Central's /up/scheduler so one watchdog shape fits
 * every Dot platform: HTTP 200 + "ok" while every heartbeat is fresh,
 * HTTP 503 + "stale" otherwise. Each age is seconds since that heartbeat
 * was last written; null means none has ever been recorded (first deploy,
 * or the cache store was reset). .github/workflows/scheduler-watchdog.yml
 * asks this every 15 minutes from GitHub and fails loudly on anything but
 * 200, which is how a dead crontab reaches a person.
 */
class SchedulerProbeController extends Controller
{
    public const SCHEDULER_KEY = 'dot.scheduler_heartbeat';

    /** The heartbeat is written every minute; three missed minutes is stale. */
    public const SCHEDULER_STALE_SECONDS = 180;

    /** QueueHeartbeat is dispatched every five minutes; fifteen without one is stale. */
    public const QUEUE_STALE_SECONDS = 900;

    /**
     * The nightly backup (02:35) is overdue after 26 hours (EA-6 / O-05). A
     * failed backup used to tell nobody; now the watchdog's 503 does.
     */
    public const BACKUP_STALE_SECONDS = 26 * 3600;

    public function __invoke(): JsonResponse
    {
        $scheduler = $this->age(self::SCHEDULER_KEY);
        $queue = $this->age(QueueHeartbeat::KEY);
        $backup = $this->backupAge();
        $backupPaused = $this->backupPaused();

        $mailFailures = $this->mailGivenUpLastHour();

        // R2-9 / E-02: an email given up on also turns this probe 503, so the GitHub watchdog fails and GitHub emails
        // the owner - an alert that does not depend on the host's mail server, which may be the thing that failed.
        // One hour: a single incident alerts for at most four watchdog runs, then the probe is quiet again.
        $healthy = $scheduler !== null && $scheduler <= self::SCHEDULER_STALE_SECONDS
            && $queue !== null && $queue <= self::QUEUE_STALE_SECONDS
            && (! $this->backupsExpected() || $backupPaused || ($backup !== null && $backup <= self::BACKUP_STALE_SECONDS))
            && $mailFailures === 0;

        return response()->json([
            'status' => $healthy ? 'ok' : 'stale',
            'scheduler' => ['age_seconds' => $scheduler, 'stale_after' => self::SCHEDULER_STALE_SECONDS],
            'queue' => ['age_seconds' => $queue, 'stale_after' => self::QUEUE_STALE_SECONDS],
            // Age only: never a file name, size or path.
            'backup' => ['age_seconds' => $backup, 'stale_after' => self::BACKUP_STALE_SECONDS, 'paused' => $backupPaused],
            'mail' => ['given_up_last_hour' => $mailFailures],
        ], $healthy ? 200 : 503);
    }

    /** Emails whose job used all its tries in the last hour: the `mail` queue's rows in failed_jobs. */
    private function mailGivenUpLastHour(): int
    {
        try {
            return DB::table('failed_jobs')->where('queue', 'mail')->where('failed_at', '>=', now()->subHour())->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * True while the owner's essential-only scheduler mode skips the nightly backup (config/dot_cron.php - an accepted
     * risk, 2026-11-27; deploys still take their own backup). A paused job cannot be late: counting it as stale turned
     * this probe 503 for good about a day after the pause, so the watchdog failed every run and a real scheduler,
     * queue or mail failure looked like the same noise (R2-11). The age is still reported, and the moment the mode is
     * off - or the backup is made essential - the 26-hour rule applies again.
     */
    private function backupPaused(): bool
    {
        if (! config('dot_cron.essential_only')) {
            return false;
        }

        foreach (EssentialCron::needles() as $needle) {
            if (str_contains('doc:backup-database', $needle)) {
                return false;
            }
        }

        return true;
    }

    /** MariaDB and a real SQLite file are backed up (BackupSqliteDatabase); anything else has nothing to be late with. */
    private function backupsExpected(): bool
    {
        if (in_array(config('database.connections.'.config('database.default').'.driver'), ['mysql', 'mariadb'], true)) {
            return true;
        }

        $file = (string) config('database.connections.sqlite.database');

        return config('database.default') === 'sqlite' && $file !== ':memory:' && is_file($file);
    }

    /** Seconds since the newest database backup was written, or null when there is none. */
    private function backupAge(): ?int
    {
        $files = array_merge(glob(storage_path('backups/doc-*.sqlite*')) ?: [], glob(storage_path('backups/doc-*.sql.gz*')) ?: []);
        $newest = $files === [] ? null : max(array_map('filemtime', $files));

        return $newest === null ? null : max(0, time() - (int) $newest);
    }

    private function age(string $key): ?int
    {
        $value = Cache::get($key);

        return is_string($value) ? max(0, (int) floor(Carbon::parse($value)->diffInSeconds(now()))) : null;
    }
}
