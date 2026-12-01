# Deploying Dot.Analytics (shared cPanel host)

Dot.Analytics runs on the same cPanel account as the other Dot apps, on SQLite to start with. The code is
portable (the suite runs on SQLite); PostgreSQL is only used by the optional data-source connectors
(`AiSqlService`, `DatabaseConnector`) that read the *customer's* databases, not by Analytics itself.
Docker and `docker-compose.yml` are for local development only.

**Branch.** Dot.Analytics has no `main`. Its trunk and default branch is `feature/ecosystem-sso`, and that is the
branch the host runs (`DEPLOY_BRANCH` in `.github/workflows/deploy.yml`). Start every run from that branch.

## One-time setup (owner)

1. The cPanel subdomain `analytics.infodot.co.za` must exist with docroot `~/analytics.infodot.co.za`
   (DNS already points at the account).
2. Repository secrets (from InfoDot: `tools/set-deploy-secrets.sh analytics`): `DEPLOY_HOST`, `DEPLOY_USER`,
   `DEPLOY_SSH_KEY`, `DEPLOY_KNOWN_HOSTS`, `DEPLOY_PATH` = `/home/<user>/analytics.infodot.co.za/analytics`.
3. First install (InfoDot: `tools/prepare-host.sh analytics`): clones the branch, writes a production `.env`
   on SQLite with the shared secrets from `~/dot-ecosystem-secrets.env`, `APP_KEY`, composer packages, the docroot
   `index.php` shim and `.htaccess`.
4. Run the workflow: `gh workflow run deploy.yml --ref feature/ecosystem-sso -f confirm=adopt -f migrate=migrate`,
   then `-f confirm=deploy` for every release after that.

## Layout on the host

```
~/analytics.infodot.co.za/        docroot (index.php shim -> analytics/public/index.php, .htaccess, build -> ...)
~/analytics.infodot.co.za/analytics/   the app = DEPLOY_PATH (artisan, .env, database/database.sqlite)
```

The smoke check requests `/`, `/login`, `/up`, the built CSS and JS, `POST /up` (must be 405) and fails if
`/analytics/.env`, `/analytics/artisan` or `/analytics/database/database.sqlite` are downloadable.

## What the host `.env` needs

- `INFODOT_PLATFORM_KEY=analytics`, `INFODOT_SERVICE_SECRET` (= `ECOSYSTEM_SECRET_ANALYTICS` in InfoDot's `.env`).
- `ANALYTICS_BUSINESS_PLATFORMS=true` only once InfoDot serves `GET /api/ecosystem/companies/{team uuid}/platforms`
  (the "Your business platforms" panel; off by default, signed with `INFODOT_SERVICE_SECRET`).
- One `ANALYTICS_INGEST_SECRET_<KEY>` per publishing app (auction, design, ehail, emall, hr, notify, projects,
  pulse, sheet, tasks, tutor); each app holds the same value as `ANALYTICS_INGEST_SECRET`.
- `QUEUE_CONNECTION=database`, `SESSION_DRIVER=database`, `CACHE_STORE=database`, `BROADCAST_CONNECTION=log`.
- `MAIL_*` before relying on email, and `ANTHROPIC_API_KEY`-style AI keys only if you want AI features
  (without a key they are unavailable, never faked).

## Scheduler and queue

The deploy installs two cron lines in the account's shared crontab (marker `# dot-analytics`): `schedule:run`
(metrics hourly, intelligence engines every six hours, briefings, DNA, scheduled reports) and a cron-driven
`queue:work --stop-when-empty`. Without them the dashboards go stale silently.

**Essential-only cron.** While `DOT_CRON_ESSENTIAL_ONLY` is true (the default, owner order 2026-11-27; see
`config/dot_cron.php`), `schedule:run` skips every job except email/notification work (`library:digest`), the
queue worker and the heartbeat. `php artisan dot:cron-status` lists what runs and what is paused. To run everything:
`DOT_CRON_ESSENTIAL_ONLY=false` in the host `.env`, then `php artisan config:cache`.

**Heartbeat.** `dot:heartbeat` runs every minute (kept under essential-only) and queues a worker heartbeat;
`GET /up/scheduler` answers 200 with the scheduler and queue ages and the queue depth, or 503 once the scheduler is
older than 180 s or the queue older than 600 s. See [runbook.md](runbook.md) section 5.

## Backups taken by a deploy

Before anything changes, the deploy writes to the home folder, owner-only (`umask 077`, `chmod 600`), newest three
of each kept:

- `~/dot-analytics-<mode>-<stamp>.tgz`: the app folder with `.env` and uploads, but **without** `vendor/`,
  `node_modules/`, `public/build` and the live `*.sqlite`, `*-wal`, `*-shm` files (a tar of a database being written is
  not a consistent copy).
- Right after `artisan down`: `~/dot-analytics-<mode>-<stamp>.main.sqlite` and `.intel.sqlite`, consistent copies of
  the main database and the intelligence store made with `sqlite3 .backup` (or `VACUUM INTO` through PHP when the
  host has no `sqlite3`). Each must pass `PRAGMA integrity_check`, or the deploy stops with the site down.

The host checks out exactly the run's commit (`github.sha`) and refuses one that is not on the trunk. The main SQLite
file runs in WAL (`DB_JOURNAL_MODE`, default `wal`; `DB_SYNCHRONOUS`, default `normal`); the deploy switches it while
the site is down and reports the mode. Restore steps: [runbook.md](runbook.md) sections 3 and 4.

## Known limits

- Reverb cannot run on shared cPanel; live "engine completed" pushes are off, the notification bell and briefing
  panel poll instead.
- SQLite is single-writer. Move to MySQL/PostgreSQL when ingest volume grows (set `DB_*` in the host `.env`).
- A failure after maintenance mode starts leaves the site down on purpose; fix and re-run, or restore the rollback
  copy and run `php artisan up` ([runbook.md](runbook.md)).
- `trustProxies` is not configured on purpose (Apache sees the real client); read runbook section 8 before putting a
  proxy or CDN in front.
