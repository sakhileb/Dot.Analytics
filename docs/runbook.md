# Dot.Analytics operations runbook

For whoever has to deploy, roll back, restore or check on `analytics.infodot.co.za`. The host is a shared cPanel
account (no daemons, no root): PHP runs from Apache, the scheduler and the queue worker run from cron, and both
databases are SQLite files. Setup and the host `.env` are in [deployment.md](deployment.md).

In this runbook `~` is the cPanel account's home folder and `<app>` is the app folder (`DEPLOY_PATH`, normally
`~/analytics.infodot.co.za/analytics`). The deploy log prints paths the same way, never with the account name.

## 1. Deploy

1. Merge to `feature/ecosystem-sso` (the trunk; there is no `main`).
2. Run the **Deploy to Production** workflow from that branch: Actions, or
   `gh workflow run deploy.yml --ref feature/ecosystem-sso -f confirm=deploy`.
3. What it does, in order: the CI gate; the frontend build on the runner; a rollback tar; `artisan down`;
   consistent copies of both SQLite databases (section 2); the code reset to **exactly the run's commit**
   (`github.sha`, refused if it is not on `origin/feature/ecosystem-sso`); `composer install`; production
   invariants; migrations; caches; `artisan up`; the cron lines; the smoke check.
4. Read the log. Every host line starts with `==`, `::warning::` or `::error::`. A red run says which of these
   happened:
   * "failed BEFORE maintenance mode started": the site still serves the previous release. Fix and re-run.
   * "Commit ... is not on origin/feature/ecosystem-sso": the run was started from a commit that is not on the
     trunk (a force-push, or the branch moved). Nothing changed. Re-run from the trunk.
   * "The deploy stopped: a consistent copy of a SQLite database could not be made ...": the site is **down**,
     nothing else changed yet. See section 4 (a copy that fails `integrity_check` usually means the live file is
     damaged: treat it as an incident, not a retry).
   * "failed AFTER maintenance mode started": the site is **down** on purpose. Fix and re-run, or roll back
     (section 3).
   * A failure in "Install the cron lines" or the smoke check happens after `artisan up`: the new release is
     serving; read the error.

## 2. What a deploy keeps for rollback

Created before anything changes, outside every web root, in `~`, newest three of each kind kept:

| File | Holds | Taken |
|---|---|---|
| `~/dot-analytics-<mode>-<stamp>.tgz` | the app folder (code, `.env`, `storage/` without logs, uploads), **without** `vendor/`, `node_modules/`, `public/build`, and **without** the live `*.sqlite`, `*-wal`, `*-shm` | before `artisan down` |
| `~/dot-analytics-<mode>-<stamp>.main.sqlite` | the main database (`DB_DATABASE`, default `database/database.sqlite`) | right after `artisan down` |
| `~/dot-analytics-<mode>-<stamp>.intel.sqlite` | the public intelligence store (`INTEL_DB_DATABASE`, default `storage/intelligence/intelligence.sqlite`) | right after `artisan down` |

The SQLite copies are made with `sqlite3 .backup` (SQLite's online backup) or, where the host has no `sqlite3`
binary, `VACUUM INTO` through PHP's PDO. Either gives a transactionally consistent file whatever is in the `-wal`,
which a `tar` of a file being written does not. Each copy must answer `ok` to `PRAGMA integrity_check`, or the
deploy stops (section 1).

**These files are sensitive.** The tar holds `.env` (with `APP_KEY` and every secret) and both copies hold every
company's data. They are created owner-only (`umask 077`, then `chmod 600`). `.env` is deliberately not excluded:
a rollback needs it. Never move them under a docroot, never attach them to an issue, and delete any copy you make
of them when you are done.

## 3. Roll back a release

Use this when the new release is broken and a re-run cannot fix it quickly. Take the newest tar and the copies with
the **same stamp** (the deploy log names them).

```bash
cd <app>
php artisan down                                   # stop web writes (skip if the site is already down)
mv ~/.dot-cron.d/analytics.cron ~/.dot-cron.d/analytics.cron.paused 2>/dev/null || true   # runner mode only
# otherwise comment out the two "# dot-analytics" lines in cPanel > Cron Jobs for the duration

# 1. code, .env, uploads (the tar has no SQLite files, so it cannot overwrite the databases)
tar xzf ~/dot-analytics-deploy-<stamp>.tgz -C <app>
composer install --no-interaction --optimize-autoloader --no-dev

# 2. databases, ONLY if the bad release changed data (a migration, a broken job). Rolling the files back loses
#    every write made since the copy was taken: decide that first.
mv database/database.sqlite database/database.sqlite.broken-<date>
rm -f database/database.sqlite-wal database/database.sqlite-shm          # stale WAL of the old file
cp -p ~/dot-analytics-deploy-<stamp>.main.sqlite database/database.sqlite
chmod 600 database/database.sqlite
# same for the intel store if needed:
#   storage/intelligence/intelligence.sqlite  <-  ~/dot-analytics-deploy-<stamp>.intel.sqlite

php artisan config:cache && php artisan route:cache && php artisan view:cache && php artisan event:cache
sqlite3 database/database.sqlite 'PRAGMA integrity_check;'               # must print: ok
php artisan up
# put the cron lines back (rename analytics.cron.paused back, or uncomment the lines), then:
php artisan queue:restart
```

The public build (`public/build`) is not in the tar: the next deploy rebuilds it. The git checkout still points at
the bad commit after the tar is extracted (`git status` shows the difference); that is expected. The lasting fix is a
revert on the trunk and a normal deploy, which resets the folder to the reverted commit.

## 4. Restore from the host backups (InfoDot `backups.yml`)

The nightly encrypted backups of every Dot app are made by InfoDot's **Backups** workflow
(`InfoDot/.github/workflows/backups.yml`, tool `~/bin/dot-backup`, archives in `~/dot-backups/analytics/`,
procedure in `InfoDot/docs/programme/BACKUPS.md`). Use them when the deploy copies are too old or gone.

1. Check what exists: dispatch Backups with `mode=inventory` (ages and sizes), then `mode=verify keys=analytics`.
2. Look at the archive first, never straight into the app:
   `dot-backup --time restore analytics ~/dot-backups/analytics/<archive>.tar.gz.enc ~/restore-check/analytics`
   (`~/restore-check` must exist, the target must not). It prints `integrity=ok ...` for the database.
3. Stop the writers as in section 3, then replace only what is damaged: `mv` the live `database.sqlite` aside,
   remove its stale `-wal` and `-shm`, copy the restored file in, `chmod 600`, check `PRAGMA integrity_check`,
   `php artisan up`, restore the cron lines, `php artisan queue:restart`.
4. `rm -rf ~/restore-check/analytics` when done (it holds a plain copy of the data).

The archives are useless without the passphrase (`~/.dot-backup/passphrase`, also in the owner's password manager).

Note: under essential-only cron (section 6) each app's own scheduled backups are paused. Dispatch Backups with
`mode=run keys=analytics` by hand before a risky change.

## 5. Health: is the scheduler and the queue running?

`GET https://analytics.infodot.co.za/up/scheduler` (public, no sign-in, 60 requests a minute):

```json
{"status":"ok","scheduler_age_seconds":12,"queue_age_seconds":75,"pending_jobs":0,
 "oldest_pending_age_seconds":null,"failed_jobs":0,
 "scheduler":{"age_seconds":12,"stale_after":180},"queue":{"age_seconds":75,"stale_after":600}}
```

* `dot:heartbeat` runs every minute from `schedule:run`, records the scheduler's time and queues a `QueueHeartbeat`;
  the cron worker records the queue's time when it runs that job.
* **503** when the scheduler heartbeat is older than 180 s or the queue heartbeat older than 600 s (or never
  written: a fresh cache store answers 503 until the first minute has passed).
  * Scheduler stale: the `schedule:run` cron line is missing or failing. Check `crontab -l | grep dot-analytics`
    (or `~/.dot-cron.d/analytics.cron` in runner mode) and `<app>/storage/logs/cron-scheduler.log`.
  * Queue stale, scheduler fine: the `queue:work` line is missing or failing; check `cron-queue.log`.
    `pending_jobs` climbing with an old `oldest_pending_age_seconds` says the same.
  * `failed_jobs` rising: `php artisan queue:failed` lists them; `php artisan queue:retry <id>` after the cause is fixed.
* The same shape as the sibling Dot platforms' `/up/scheduler`, so one watchdog fits all of them. `/up` is the plain
  liveness check (the app boots and reaches its database).

## 6. Cron, and essential-only mode

`php artisan dot:cron-status` lists every scheduled job and whether it runs or is paused.

Owner order 2026-11-27: until the ecosystem is built, the shared host runs only scheduled work that sends email or
notifications, the queue workers and the heartbeats. `DOT_CRON_ESSENTIAL_ONLY` (default `true`, see
`config/dot_cron.php`) pauses everything else at `schedule:run` time: metrics, engines, briefings, DNA, scheduled
reports, the intelligence collection and pruning. `library:digest` (email), `queue:work` and anything named
`heartbeat` keep running. To run everything again: `DOT_CRON_ESSENTIAL_ONLY=false` in `<app>/.env`, then
`php artisan config:cache`. To run one paused job by hand: `php artisan <command>` (for example
`php artisan analytics:compute-metrics`; `php artisan list` has the names).

## 7. Where the logs are

| What | Where |
|---|---|
| Application | `<app>/storage/logs/laravel-YYYY-MM-DD.log` (`LOG_STACK=daily`) |
| Last scheduler run | `<app>/storage/logs/cron-scheduler.log` (overwritten every minute) |
| Last queue worker run | `<app>/storage/logs/cron-queue.log` |
| Failed jobs | `php artisan queue:failed` (the `failed_jobs` table) |
| Deploys | the workflow run in GitHub Actions |
| Host backups | `~/dot-backups/cron.log` and `~/dot-backups/<key>/...` |

Logs and `.env` are never served (the deploy probes that from outside) and must never be pasted into an issue:
job failures log the exception class only, but a framework stack trace can still carry data.

## 8. Proxies and client IPs (trustProxies)

`trustProxies` is **intentionally not configured**. Apache on the cPanel host receives visitors directly, so
`REMOTE_ADDR` is the real client and every per-IP limit (public pages 240/min, search 30/min, sign-in token
redemption 10/min, `/up/scheduler` 60/min, ingest) keys on the right address. Trusting `X-Forwarded-*` headers
here would let any client choose its own IP and scheme and walk around those limits.

If a proxy or CDN (Cloudflare, a load balancer) is ever put in front:

1. Every request would then come from the proxy's addresses: all visitors share one rate-limit bucket and the logs
   lose the client IP. Expect 429s right after the switch.
2. Trust **only that proxy's published address ranges**, never `*`, in `bootstrap/app.php`:
   `$middleware->trustProxies(at: ['<cidr>', ...], headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | ...)`.
3. Make the origin refuse traffic that does not come through the proxy, or the forwarded headers can be forged by
   calling the origin directly.
4. Check `APP_URL` stays `https://` and that `request()->ip()` shows real clients before the change is called done.
