# Dot.docs restore runbook

Enterprise audit EA-6 (findings O-01..O-05). Every command below runs in the cPanel Terminal (or SSH) as the account user,
from the app folder:

```bash
cd ~/doc.infodot.co.za/doc
```

Nothing here is run by a deploy. Read a section to the end before starting it.

## What exists

| Copy | Where | When | Kept |
| --- | --- | --- | --- |
| Nightly database | `storage/backups/doc-YYYY-MM-DD.sqlite` (`.enc` when encrypted) | 02:35 every night (`doc:backup-database`) | newest 14 |
| Nightly uploads (`storage/app`) | `storage/backups/doc-files-YYYY-MM-DD.tar.gz` (`.enc` when encrypted) | with the database | newest 14 |
| Pre-deploy database | `storage/backups/predeploy-<time>-<commit>.sqlite` | before every deploy changes anything | newest 5 |

Each database copy is checked with `PRAGMA integrity_check` when it is made; a copy that fails is deleted and the run
fails. `/up/scheduler` answers 503 when the newest database backup is more than 26 hours old, and the GitHub
watchdog emails the owner.

**Encryption.** With `BACKUP_PASSPHRASE` in `.env` the nightly copies are encrypted (libsodium, Argon2id key) and the
plain files removed. **Without the passphrase they cannot be restored**: keep it in a password manager. What encryption
protects is a copy that leaves this host: the passphrase sits in `.env` on the same host, so someone with access to the
host can decrypt. The pre-deploy copies are NOT encrypted (the deploy makes them before any of the release's code runs):
when you copy `storage/backups` off the host, copy only `doc-*.enc` and `doc-files-*.enc`, never `predeploy-*`.

**A new host** answers 503 on `/up/scheduler` until its first nightly backup exists (up to 26 hours): run
`php artisan doc:backup-database` once right after setting it up.

**Off the host.** All of the above sits on the same disk as the live database. A copy somewhere else is the owner's step
(owner list in `docs/programme/ENTERPRISE_AUDIT.md`): cPanel's backup to a remote destination, or a bucket.

## 1. Drill: restore to a scratch file (do this once now, then every quarter)

Nothing live is touched.

```bash
php artisan doc:backup-database
ls -lt storage/backups | head -5
php artisan doc:restore-backup "$(ls -t storage/backups/doc-2*.sqlite* | head -1)"
```

Expected last line: `Restored to …/storage/restore/doc-YYYY-MM-DD.sqlite: integrity ok, N documents, M users.` Compare N and M
with the live database:

```bash
sqlite3 database/database.sqlite "SELECT count(*) FROM documents; SELECT count(*) FROM users;"
```

Record the date, how long it took and the counts in the audit's owner list (O-02). Then remove the scratch copy:

```bash
rm -rf storage/restore
```

## 2. Put a database backup live (data was lost or damaged)

1. **Restore to a scratch file first** (section 1, with the backup you want; for a failed deploy that is the newest
   `predeploy-…sqlite` the deploy log names). It must say `integrity ok`.
2. **Stop writes:**

   ```bash
   php artisan down --retry=60
   ```

3. **Wait a minute** for any queue worker that started before maintenance mode to finish (it runs at most 55 s), then
   check nothing is left:

   ```bash
   sleep 60; pgrep -fa "queue:work" | grep -v pgrep || echo "no worker running"
   ```

4. **Keep the current file**, even if it is damaged:

   ```bash
   cp database/database.sqlite "storage/backups/before-restore-$(date -u +%Y%m%dT%H%M%SZ).sqlite"
   ```

5. **Swap it in** (copy beside, then rename over, so the live path is never half-written) and remove SQLite's side files
   of the old one:

   ```bash
   cp storage/restore/<the restored file>.sqlite database/database.sqlite.incoming
   mv -f database/database.sqlite.incoming database/database.sqlite
   rm -f database/database.sqlite-wal database/database.sqlite-shm
   sqlite3 database/database.sqlite "PRAGMA journal_mode=WAL; PRAGMA integrity_check;"
   ```

   Expected: `wal` then `ok`.
6. **Match the code to the data.** If the backup predates a deploy that added migrations, either deploy the release the
   backup came from, or run `php artisan migrate --force` to bring it forward (check `php artisan migrate:status` first).
7. **Go live and check:**

   ```bash
   php artisan config:cache && php artisan up
   curl -s -o /dev/null -w '%{http_code}\n' https://doc.infodot.co.za/up
   ```

   Then open a document in the browser.

Anything written between the backup and the restore is lost; say so to the people affected.

## 3. Restore uploaded files

```bash
F="$(ls -t storage/backups/doc-files-*.tar.gz* | head -1)"
php artisan doc:restore-backup "$F"
mkdir -p storage/restore/files && tar -xzf "storage/restore/$(basename "$F" .enc)" -C storage/restore/files
```

Inspect `storage/restore/files`, then copy back only what is missing (for example `cp -n -R storage/restore/files/public/.
storage/app/public/`). `-n` never overwrites a file that is there.

## 4. A deploy failed

- **The deploy put the previous release back itself** (log: "Deploy failed; putting release … back"): the site is up
  on the old code. If the log says the new release's migrations HAD run, the old code is on the newer schema: check
  the site, and restore the `predeploy-…` copy the log names (section 2) if it misbehaves. If a migration failed
  part-way, check `php artisan migrate:status` and restore the same copy.
- **A later step failed** (assets, crontab, going live): the last step, "Never leave the site in maintenance mode",
  takes the site out of maintenance mode; the new code is live. Read the failed step and redeploy (Actions > Deploy to
  Production > Run workflow) once it is fixed.
- **The health check failed after going live** (assets or pages broken): since R2-2 the deploy rolls itself back. The
  step "Roll back when the live site is unhealthy" puts the previous release's code, dependencies, caches and built
  assets back, takes the site out of maintenance mode and checks it again. Its log says which release is live and
  whether it is healthy. Migrations of the failed release are NOT reversed: if the log says the old release is not
  healthy either, restore the `predeploy-…` copy (section 2). Then fix forward with a new PR.
- **The host check says INCONCLUSIVE** (the app could not be reached: a firewall or challenge page, 403/429, no
  answer): nothing is rolled back, because nothing showed the release broken. The run is red: open the site in a
  browser; if it works, nothing more is needed.
- **CI failed on `main` for a flaky reason** (a download rate limit, say): nothing deploys until CI passes. Open that
  CI run on GitHub and choose "Re-run failed jobs"; its success starts the deploy.
- **The outside check is red but the host check passed:** the host's bot protection answered GitHub's runner with its
  own page. The step is advisory; nothing to do.

## 5. Reclaim free space (auto-vacuum, R2-9)

SQLite never gives a deleted row's space back to the disk on its own: the file only grows, and the freed pages are
reused for new rows. Since R2-9 a **new** database file is created in incremental auto-vacuum mode
(`config/database.php`, `DB_AUTO_VACUUM`), which lets the freed pages be handed back cheaply. The **existing**
production file was created before that and stays as it is (connecting with the new setting changes nothing in it)
until it is converted once, by hand. No deploy, migration or scheduled job ever does this.

See where it stands (reads only):

```bash
php artisan doc:vacuum
```

It prints the mode (`none` on the existing file) and how many MB are free inside the file. If the free part is small,
there is nothing worth doing.

**One-off conversion.** `VACUUM` rewrites the whole file under an exclusive lock: every save and every page waits until
it ends (seconds for a file of tens of MB), and it needs as much free disk again as the file. At a quiet time:

```bash
php artisan doc:backup-database          # a fresh, checked copy first
php artisan down
php artisan doc:vacuum --convert         # asks first; prints the mode (incremental) and the new size
php artisan up
```

If it fails part-way, the file is unchanged (VACUUM is atomic); `php artisan up` and leave it. If anything looks wrong
afterwards, section 2 puts the backup just taken live.

**After that**, return free pages to the disk whenever `doc:vacuum` shows a lot of free space (no lock worth noticing;
it only moves the free pages):

```bash
php artisan doc:vacuum --incremental
```

It is not scheduled: the cron runs essential jobs only, and the file reuses its free pages anyway.

## On MariaDB (not yet: production runs on SQLite)

The same commands and times apply. The copies are called `doc-YYYY-MM-DD.sql.gz` and `predeploy-<time>-<commit>.sql.gz`, and each is read back and checked
for every table when it is made.

To put one back, with the site down (`php artisan down --retry=60`, then wait a minute as in section 2):

1. `php artisan doc:restore-backup <file>` writes the readable copy to `storage/restore/`.
2. Take a copy of what is there now: `php artisan doc:backup-database --no-files`, and rename it so that tonight's does not replace it.
3. `gunzip -c storage/restore/<file>.sql.gz | mariadb <the database's name>` replaces every table with the copy's.
4. `php artisan up`, then open a document and search for a word in it.
