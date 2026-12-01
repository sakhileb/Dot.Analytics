# Enterprise readiness audit: Phase 1 baseline and remediation plan (Dot.Analytics)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26).
- Run on Dot.Analytics on 2026-12-01.
- Structure copied from InfoDot R-72 (`InfoDot/docs/programme/R72_ENTERPRISE_AUDIT.md`) and the Dot.Files and Dot.Design EA runs. Every finding here was measured afresh.
- `docs/enterprise-security-scorecard.md` (2026-07-14, 63.9/100) predates the brief. It was used as evidence only; this document replaces it as the audit.

## 0. Which branch is audited (read this first)

**Dot.Analytics has no working `main`.** Its trunk and GitHub default branch is **`feature/ecosystem-sso`** (`gh repo view` confirms). `main` is stale.

| Question | Answer | Evidence |
| --- | --- | --- |
| Default branch | `feature/ecosystem-sso` | `gh repo view --json defaultBranchRef` |
| Branch the deploy builds from | `feature/ecosystem-sso` only. Step 0 of `deploy.yml` refuses to run from any other ref (`DEPLOY_BRANCH: feature/ecosystem-sso`) | `.github/workflows/deploy.yml` |
| Branch production runs | `feature/ecosystem-sso` at **`a5e19bd`** (merge of #66, dot-sso-client 0.1.1) | deploy run 46027812387, 2026-11-27, success, head `a5e19bd` |
| Branch audited | `feature/ecosystem-sso` at `a5e19bd`, identical to production | this audit |
| Base of every EA PR | `feature/ecosystem-sso` | this plan |

Deploys are manual only (`workflow_dispatch` with `confirm=deploy`), so merging an EA PR does not deploy it.

## Method

- Four read-only audits in parallel:
  - security and tenant isolation;
  - privacy (POPIA) and data lifecycle;
  - performance, code quality, tests and CI;
  - email, notifications, cron, operations and functional journeys.
- The tooling, run on a copy of `a5e19bd`: the full PHPUnit suite, the frontend build, PHPStan, Pint, `composer audit` and `npm audit`.
- A synthetic large dataset (100 teams × 11 platforms × 365 days: 401,500 snapshots, 1.6 M computed metrics, 50,000 each of notifications, alerts, insights and recommendations; a 437 MB SQLite file). On it: timed queries with query plans, and a concurrency test of a polling reader against the hourly compute.
- Live checks from an ordinary client: headers, cookies, status codes, the SSO path, exposure probes, mail DNS.
- A rendered pass on the live public library (14 pages, DOM checks for headings, landmarks, labels, accessible names and alt text; 375 px overflow; screenshots), plus the Impeccable detector over `resources/views` and `resources/css`.
- Every High finding was re-checked against the code by hand.

Nothing in production was changed and no real data was touched. **The repository is public**, so exploit detail is kept out of it, in the owner's private folder `~/Dot/analytics-audit-private/SECURITY_DETAILS.md`.

**Not covered in EA-0:**
- A rendered, signed-in pass of the workspace (`/dashboard`, `/workspace/*`, `/me`). It needs a local seeded copy and is planned in EA-5.
- An automated axe sweep.
- Coverage: no xdebug or pcov locally; CI enforces `--min=80`.
- The production `.env` (mailer, `SESSION_*`, CORS).

## 1. Measured baseline

| Measure | Value | Source |
| --- | --- | --- |
| Size | 214 PHP files in `app/`, 14 Livewire components, 30 migrations, 128 PHP test files. Laravel **13.42.0**, Livewire 3.8.9, Jetstream 5.5.3, vendored `packages/dot-sso-client` 0.1.1 | file counts, `composer show` |
| PHP tests | **1,360 tests: 1,353 pass, 7 skipped** (Jetstream features switched off: API tokens, email verification, registration), 6,645 assertions | `phpunit -d memory_limit=1G` |
| Coverage | CI gate `artisan test --coverage --min=80`; not measurable locally | `ci.yml` |
| Frontend | `npm ci && npm run build` succeeds; JS 112.6 kB (36.8 kB gzip). No JS tests | build |
| Static analysis | **PHPStan level 5 fails with 135 errors. CI runs it with `\|\| true`**, so it never gates, although `deploy.yml` describes the gate as including static analysis | `phpstan analyse`, `ci.yml:113` |
| Style | `pint --test` passes | `pint --test` |
| Dependencies | `composer audit` clean. `npm audit --omit=dev`: 0. Two moderate dev-only advisories. Laravel 13.44.1 and Livewire 4 are available | audits |
| Live headers | Public pages: strict CSP (`script-src 'self'`, no inline), HSTS 1 year with `includeSubDomains; preload`, `X-Frame-Options: DENY`, nosniff, Referrer-Policy, Permissions-Policy. The signed-in workspace CSP allows `'unsafe-inline' 'unsafe-eval'` (S-05) | `curl -I` |
| Live cookies | Public library: **no cookies at all** (verified). `/login`: `dotanalytics-session` with secure, httponly and `samesite=lax`, 2 h; `XSRF-TOKEN` secure, lax | `curl -D -` |
| Live sign-in | `/login` and `/forgot-password` 302 to `/sso/login`. `/register` 302 to `/sso/login?screen=register`. `/sso/login` 302 to InfoDot's authorize URL with state, nonce and PKCE S256. `/dashboard` and `/me` 302 to `/login` | `curl` |
| Live exposure | `.env`, `.git/config` and `storage/logs/laravel.log` 403 (the host's "Access Denied" page; nothing leaked). `composer.json`, `vendor/*` and `phpinfo.php` 404. A bogus route gets a branded 404. `/api/user` and `/api/v1/metrics` 401. **`/.well-known/security.txt` 404.** `/api/docs` returns a developer note | `curl` |
| Live health | `/up` 200. `/up/scheduler` 404 (no scheduler or queue heartbeat exists) | `curl` |
| Production state | Database is **SQLite** (main file in rollback-journal mode; the separate intelligence file is WAL). Queue on the database driver, worker from a cron line every 2 min. **Cron is essential-only since 2026-11-27**: of 12 scheduled jobs only `library:digest daily` and `library:digest weekly` run | `config/database.php`, `deploy.yml`, `config/dot_cron.php` |
| Live content | The public library's newest newsroom and briefing items are dated 26–27 Nov. The home page reads "Collected 1 week ago … Next check due now" (F-01) | live pages |
| Mail DNS (infodot.co.za) | SPF `~all` (softfail). DMARC `p=none` with no reporting address | `dig` |
| Backups | InfoDot `backups.yml` takes nightly encrypted backups of every app at 02:40 host time, so this app is included; the app key is to be confirmed with `mode=inventory`. Nothing is copied off the host. The deploy's own rollback copy is a hot `tar` (Q-03) | InfoDot `backups.yml`, `deploy.yml` |

### Performance on the synthetic dataset

The machine's load average was 30–55 during the runs. Query counts, row counts, memory and plans are reliable; milliseconds are upper bounds.

| Path | Wall | Queries | Notes |
| --- | --- | --- | --- |
| Dashboard (`MetricReader::dashboard`) | 179 ms | 4 (29.5 ms SQL) | All indexed; about 4,000 models built per page load |
| 30-day series | 1.7 ms | 4 | |
| Notification bell poll (every 60 s) | 4.7 ms | 3 | Writes a session row each poll |
| Briefing poll (every 30 s) | 1.0 ms | 2 | Keeps polling after the briefing is ready |
| CSV export, `?limit=1000000` | **2.6 s, 98 MB peak** | | One team's 16,060 rows, built in memory |
| Hourly compute, steady state | **1.74 s per team** | 103 per team | Sequential over every team |
| Hourly compute, first pass | **5.3 s per team** | | About 4,000 single-row commits per team |

Concurrency (a polling reader during a 48,000-row compute):
- Production's rollback journal: p95 45 ms, p99 99 ms, max 204 ms.
- WAL: p95 15 ms, p99 35 ms, max 151 ms.
- No errors in either mode.

## 2. Initial scorecard (brief's weights)

| Area | Weight | Score | Weighted | Basis |
| --- | ---: | ---: | ---: | --- |
| Security and data protection | 20% | **6.5** | 1.30 | Tenant isolation and ingest are strong (§4). Held back by: one High (D-01, the owner's account deletion purges the company); identity and revocation Mediums (S-01, S-02, S-03); POPIA gaps (D-02 retention paused, D-03 salt, D-04 policy, D-06 export) |
| Functional correctness and regression stability | 15% | **6.5** | 0.98 | 1,353/1,360 pass, 0 failures, no dead controls found. But production is visibly frozen (F-01), scheduled reports and briefings never run (F-02), and there is a test date bomb (Q-04) |
| UX/UI quality and usability | 15% | **7.0** | 1.05 | The public library is coherent, purposeful and mobile-clean at 375 px (no overflow). Legal pages are titled "Sign in" with no h1. Stale "next check due now" copy. **Workspace not rendered in EA-0 (partially verified)** |
| Accessibility | 10% | **7.0** | 0.70 | 14 public pages: 1 h1 each (legal pages 0), no heading skips, `main` landmark and skip link everywhere, 0 unlabelled inputs, 0 unnamed controls, 0 images without alt, reduced-motion rules present. **No axe sweep, workspace not checked (partially verified)** |
| Email and notification reliability | 10% | **4.5** | 0.45 | Well built: queued, deduplicated, grounded in real data. But every notification-producing job is paused (E-01), the one "essential" job cannot send (E-02), and production mail transport is unverified (E-03) |
| Performance and scalability | 10% | **6.0** | 0.60 | Indexes match the hot queries and per-request paths are cheap. Rollback-journal SQLite under shared load (P-01), a sequential hourly compute (P-02), an unbounded export (P-03), no retention (P-04) |
| Code quality and architecture | 10% | **6.5** | 0.65 | Clean layering, fail-closed team scope, Pint clean. PHPStan's 135 errors are hidden (Q-01), engine retries repeat paid AI calls (Q-11), a missing unique index (P-11) |
| Infrastructure and operational reliability | 10% | **5.5** | 0.55 | A careful deploy pipeline (§4). But the pre-migration backup is a hot copy (Q-03), the deploy is not pinned to the tested SHA (Q-02), there is no heartbeat (O-02) and no security.txt (O-04) |
| **Total** | 100% | | **6.3 / 10** | |

**Baseline: 6.3 / 10. 0 Critical, 6 High.** The 9.5 target is far off and is not claimed. The High findings must be closed before any category can be scored above 8.

## 3. Findings register

Severity follows the brief:
- **Critical:** immediate security, data-integrity or production-failure risk.
- **High:** serious vulnerability, broken functionality or significant operational risk.
- **Medium:** material usability, maintainability or reliability issue.
- **Low:** minor.

**Owner** means it needs a decision or access only the owner has.

### Security and data protection

| ID | Sev | Finding | Fix | Phase |
| --- | --- | --- | --- | --- |
| **D-01** | **High** | **When a company's owner deletes their own account, the whole company's analytics data is deleted for every member.**<br>• Jetstream's `DeleteUser` purges every team the user owns, and company teams are owned by InfoDot's company owner (`SyncTeamsFromInfoDot.php:109-121`).<br>• 19 `team_id` cascades remove the company's snapshots, metrics, dashboards, reports, insights, briefings and AI usage.<br>• No audit entry is written. The next admin sign-in recreates an empty team.<br>• Account deletion is switched on and is exempt from the entitlement check.<br>• Deleting a member is already safe: #2026_11_09 made shared content `nullOnDelete`.<br>Same class as Projects, Engage and Tasks. | Purge only personal teams. Hand company teams to an admin heir with the existing hand-over logic, or suspend them; refuse the deletion if there is no heir. `knowledge_graph_queries.user_id` → `nullOnDelete`. Regression test. Reword the warning | EA-1 |
| S-01 | Medium | A profile email can be changed to any unused address with no verification, and the account stays "verified". That address's real owner can then no longer make their first SSO sign-in, and this account's mail goes to them | Make email read-only while SSO is on (InfoDot owns identity); update `ProfileInformationTest` | EA-1 |
| S-02 | Medium | The 12-hour InfoDot re-check (`ReverifyWithInfoDot`) is skipped whenever any bearer header is present, and it never runs on Livewire requests. Someone removed from a company at InfoDot keeps their membership for the life of their session | Skip only when a personal access token authenticated the request; add the middleware to Livewire's persistent middleware | EA-1 |
| S-03 / D-07 | Medium | A local owner can hard-delete an InfoDot company team with one confirmation: no password, no grace period, no audit entry | Deny delete for teams with an `infodot_team_uuid`, or require re-authentication plus a soft delete with a 30-day restore and an audit entry (owner chooses) | EA-1 |
| D-02 | Medium | Retention is paused: `intelligence:prune` is not essential, so visitor hashes (8-day promise) and search questions (90-day promise) are kept indefinitely since 27 Nov. Breaches POPIA s14 and the app's own text | Add `intelligence:prune` to the essential list (owner confirms) | EA-2 |
| D-03 | Medium | The weekly visitor-hash salt is derived from `APP_KEY`, so anyone holding the key can re-derive any week's salt and test guesses against stored hashes | A random salt per ISO week, kept for 8 days, then destroyed | EA-1 |
| D-04 | Medium | The privacy policy (6 Aug 2026) predates the library. It omits visitor counting, search logging, the personal library and digest, export and erase, and the AI transfer. The company name differs: the policy and terms say "BluePin Inc", the footer "BluPin Inc". The Information Officer is a role and mailbox only, with no name or address | Rewrite with owner-approved wording | EA-7 (**owner**) |
| D-05 | Medium | Single-sign-on users cannot delete their account: they have a random password, local reset is refused, and erase keeps the account. Deleting an InfoDot account does not reach this app | Deletion after InfoDot re-verification, keeping the D-01 guard. A signed deprovision hook from InfoDot is an ecosystem decision | EA-1 / **owner** |
| D-06 | Medium | The data export covers only the library. It omits memberships, invitations, sessions, audit rows, notifications, and the reports and dashboards the person wrote. Account deletion leaves notifications, sessions and audit IP data behind | Full account export; explicit erase of notifications and sessions; drop audit IP and user agent | EA-1 |
| D-08 | Medium | The audit log records only data-source changes. It keeps IP and user agent forever, is not tamper-evident, and nobody can read it in the app | Cover sign-in, roles, team and account deletion, export, erase and AI questions; hash chain; 90-day IP retention; read-only admin view | EA-4 |
| D-09 | Medium | Company figures and users' typed questions go to Anthropic in the USA. The cross-border transfer (POPIA s72) is not disclosed | Disclose it in the policy and under the Ask box. Owner: confirm Anthropic's retention terms | EA-7 (**owner**) |
| S-04 | Low | Sanctum v1 API: token abilities are never checked, there is no entitlement or re-check middleware, and CORS allows `*`. Dormant: no tokens can be issued today | `tokenCan` on writes, entitlement middleware, CORS origins, purge any old tokens | EA-1 |
| S-05 | Low | The workspace CSP allows `'unsafe-inline' 'unsafe-eval'` (the public CSP is strict). No XSS was found | Nonces plus the Alpine CSP build | EA-5 |
| S-07 | Low | The report `limit` is unbounded; a failed saved-report run returns the raw exception message | Clamp to 1–5,000; generic error message | EA-1 |
| S-08 | Low | No trusted-proxy setup. Fine if there is no proxy; if there is one, every user shares one throttle bucket | Confirm the host topology (**owner**) | EA-3 |
| S-09 | Low | One platform's ingest secret can write to any company and auto-create a connection; secrets are plaintext env values | Team opt-in for auto-connect; move secrets to a secret store | EA-4 |
| S-10 | Low | `MetricsPanel::$days` is not `#[Locked]`. AI actions in Livewire have no per-user throttle (only the monthly budget). A new webhook secret stays in the page snapshot until dismissed | `#[Locked]`, per-user throttle, clear the secret after display | EA-1 |
| D-11 | Low | No table has retention: snapshots, report runs, metrics, engine runs, AI usage, notifications, library alerts, audit logs and invitations all grow forever | Prunable models plus an essential prune job | EA-4 |
| D-12 | Low | The cookie policy gives the wrong session cookie name (`dot-analytics-session` vs `dotanalytics-session`) and the wrong remember-me duration, and does not say public pages set no cookies | Correct the wording | EA-7 |
| D-13 | Low | Free-text search questions can hold personal data. They are shown word for word to operators and appear in host access logs | Mask emails, SA ID numbers and phone numbers before storing. Owner: cPanel log retention | EA-4 |
| D-14 | Low | The deploy rollback tarballs hold `.env` (with `APP_KEY`) and both SQLite files unencrypted in `$HOME` | Encrypt, or move to the fleet backup | EA-3 |

### Functional correctness

| ID | Sev | Finding | Fix | Phase |
| --- | --- | --- | --- | --- |
| **F-01** | **High** | **The public library has been frozen since 27 Nov with no error shown.**<br>• `intelligence:collect` is paused by essential-only.<br>• Newest items are dated 26–27 Nov; the home page reads "Next check due now".<br>• Dashboards depend only on other platforms pushing snapshots, because the hourly recompute and the engines are paused too (F-03). | Owner decides which jobs to restore (E-01). Meanwhile show an honest "collection paused" state instead of "due now" | EA-2 |
| F-02 | Medium | Scheduled reports show "Runs on schedule" but `run-scheduled-reports` is paused | Same decision; show the paused state | EA-2 |
| F-03 | Medium | Dashboard freshness depends entirely on the publishers' pushes. Stale values are flagged after two periods, which is good | Same decision | EA-2 |
| F-04 | Low | A manual report run and the CSV download ignore the saved report's config; the `catch` in `run()` swallows the error without `report()` | Pass the config; report the exception | EA-2 |
| Q-04 | Medium | Test date bomb: `tests/Support/BuildsTeams.php:75` posts snapshots dated 2026-10-17 without freezing time. The contract rejects snapshots older than 400 days, so `WebhookTest` and `WebhookSecretTest` fail from about **2027-11-21** and block every deploy | Make the date relative to now | EA-6 |
| Q-05 | Medium | The test suite makes real HTTP calls to production platform URLs (`CollectionTest`, 23.6 s). The AI client is raw curl, so it cannot be faked. One test asserts each page loads in under 3 s | `Http::preventStrayRequests()` globally; move the AI client to the `Http` facade; drop the wall-clock assertion | EA-6 |

### UX/UI and accessibility

| ID | Sev | Finding | Fix | Phase |
| --- | --- | --- | --- | --- |
| U-01 | Medium | `/privacy-policy`, `/terms-of-service` and `/cookies` render in the guest (sign-in) layout. The browser title is "Sign in · Dot.Analytics" and there is no h1 | Give the legal pages the public layout with a real title and h1 | EA-5 |
| U-02 | Medium | The signed-in workspace and `/me` have not been rendered or swept yet | Seeded local copy; axe WCAG 2.2 A/AA sweep at 1440, 768 and 390 px, light and dark; screenshots; keyboard pass; fix all findings through the design skills (impeccable before calling it done) | EA-5 |
| U-03 | Low | Stale freshness copy: "Collected 1 week ago … Next check due now" reads as a fault | Covered by F-01 | EA-2 |
| U-04 | Low | Impeccable detector: 8 hits. The six on the vendor mail theme (`border-left/right: 18px` on buttons) and the one in a Blade comment in `header.blade.php` are false positives; `responsive-nav-link` uses `border-l-4` (a side-tab tell) | Review in the EA-5 finish pass | EA-5 |

### Email and notifications

| ID | Sev | Finding | Fix | Phase |
| --- | --- | --- | --- | --- |
| **E-01** | **High** | **Every job that produces notifications is paused.** `analytics:briefings` (ExecutiveBriefingReady), `analytics:run-engines` (CriticalAlertTriggered) and `analytics:compute-metrics` (anomaly alerts) match no needle in `config/dot_cron.php`. Since 27 Nov no scheduled briefing or periodic alert can fire. `EssentialCronTest` only checks that the listed needles exist | Owner decides the scope (AI cost of briefings, and the 27 Nov CPU incident). Then extend `essential` and add a test that every job known to notify is on the list | EA-2 (**owner** decision) |
| **E-02** | **High** | **The one "essential" job sends nothing.** `library:digest` emails only when there are new alerts, written by `library:scan`, which reads what `intelligence:collect` gathers. Both are paused, so subscribers silently stop getting email while the command logs "0 sent" | Make `library:scan` and `intelligence:collect` essential (both are bounded passes) | EA-2 (**owner** decision) |
| **E-03** | **High** | **Production mail transport is unverified.** The default mailer is `log`, and `canMail` treats `log` as valid. If the host is on `log`, SSO claim codes, invitations and digests go to `laravel.log` | **Owner:** set SMTP in the host `.env`, as done for Design and Files. Code: the deploy warns on `log`/`array`; a `mail-config` test send like Design's | EA-2 / **owner** |
| E-04 | Medium | Team notification emails have no opt-out. Every member, viewers included, gets every critical alert and every daily, weekly and monthly briefing | Per-user preferences; security mail stays mandatory | EA-2 |
| E-05 | Medium | One-click unsubscribe is advertised (`List-Unsubscribe-Post`) but `me.digest.stop` is GET-only, so RFC 8058 clients get 405 (also D-10) | Signed, CSRF-exempt POST | EA-2 |
| E-06 | Medium | Notification links go to `/dashboard` and ignore the alert's team, so a member of two companies can miss an alert | A link that switches to the alert's team after a membership check | EA-2 |
| E-07 | Medium | Invitation and claim-code mail is sent synchronously. An SMTP failure errors the request, leaves the invitation row, and blocks a re-invite | Queue the mail, or clean up on failure | EA-2 |
| E-08 | Low | The bell's `<a href>` with `wire:click="markAsRead"` usually navigates before the call lands, so items stay unread | Mark as read server-side on the target route | EA-2 |
| E-09 | Low | Notifications are never pruned and are missing from export and erase | EA-4 retention; EA-1 export | EA-1/4 |
| E-10 | Low | A digest re-run on the same day sends again (no `last_digest_at` guard). The plain-text part escapes `&` | Guard; raw text output | EA-2 |
| E-11 | Low | `docs/notifications.md` says nothing in the notification path needs a schedule | Correct it | EA-2 |

### Performance and scalability

| ID | Sev | Finding | Fix | Phase |
| --- | --- | --- | --- | --- |
| P-01 | Medium | The main SQLite file is in rollback-journal mode (`journal_mode => null`) while sessions, cache and queue share it. Measured p95 45 ms vs 15 ms on WAL under write load | WAL plus `synchronous=normal`. Consider file sessions and cache (as done on Tutor). Preflight check | EA-3 |
| P-02 | Medium | The hourly compute runs every team in sequence, one row per commit. At about 1,000 reporting teams one run takes about 29 minutes, which collides with the 30-minute overlap lock | Only teams with new snapshots, one job per team, batched `upsert` | EA-4 |
| P-03 | Medium | The report export builds the full CSV in memory from an unvalidated `limit` (`limit=-1` means unlimited on SQLite): 98 MB for one team | Cap it, and stream with `lazyById` | EA-1 (cap) / EA-4 (stream) |
| P-04 | Medium | No retention anywhere (see D-11). The database is tarred on every deploy, with three copies kept | EA-4 retention | EA-4 |
| P-05 | Medium | Insights are never de-duplicated. Every 6 hours each engine writes new rows and re-sends critical-insight notifications for patterns it already reported | Dedupe key per pattern and window | EA-3 |
| P-06 | Medium (estimate) | The cron-driven worker (50 s per minute) handles roughly 360–720 AI jobs per 6-hour window: not enough beyond about 50–100 active teams | Measure; batch engines per team; owner decides on worker cadence | EA-4 |
| P-11 | Medium | `business_dna_profiles.team_id` has no unique index, and no index at all (`->unique()` after `constrained()` does nothing). The nightly command and the queued job can both insert a profile for the same team | Migration: de-duplicate, then add the unique index; `updateOrCreate` | EA-3 |
| P-07 | Low | The monthly AI budget check scans `ai_model_usage.created_at`, which has no index | Index | EA-4 |
| P-08–P-10, P-12 | Low | About 4,000 models built per dashboard load. No pagination on the alerts, recommendations, saved-reports and dashboards panels, or on `/api/v1/metrics` (capped at 200). Every poll writes a session row; the briefing poll keeps running after the briefing is ready | Aggregate in SQL; paginate; stop polling when ready | EA-4 |

### Code quality

| ID | Sev | Finding | Fix | Phase |
| --- | --- | --- | --- | --- |
| Q-01 | Medium | PHPStan level 5: 135 errors hidden by `\|\| true` in CI. A few are real wrong types (`AiModelRouter::callAnthropic` can return null) | Baseline, remove `\|\| true`, fix the real ones, burn the baseline down | EA-6 |
| Q-10 | Low/Med | The AI client is hand-rolled curl with no retry on 429/529/5xx. The user-facing message tells people to set OpenAI, Google or DeepSeek keys that are not implemented | Laravel `Http` client with retry; truthful message | EA-6 |
| Q-11 | Medium | `RunIntelligenceEngineJob`: 3 tries, no backoff, no `failed()`. Each retry repeats the paid AI call and can insert duplicate insights. No job implements `failed()` | Idempotency key per run; backoff; `failed()` records the reason | EA-3 |
| Q-12 | Low | Generating recommendations makes a blocking AI call inside the Livewire request, then inserts several rows without a transaction | Queue it, or wrap it in a transaction | EA-4 |
| Q-13 | Low | Dependency freshness: Laravel 13.44.1, Sanctum 4.5, Reverb 1.14, Larastan 3.15 available | Update; enable Dependabot | EA-6 |
| Q-14–Q-17 | Low | Several leftovers:<br>• `StructuredLogger` is unused.<br>• Reverb is a production dependency the host cannot run.<br>• `.env.example` mixes SQLite with `DB_DATABASE=infodot` and Postgres values.<br>• Route closures duplicate `ReportController`.<br>• No drift test for `packages/dot-sso-client`'s `MANIFEST.sha256`. | Tidy up; add the drift test | EA-6 |

### Operations and CI

| ID | Sev | Finding | Fix | Phase |
| --- | --- | --- | --- | --- |
| **Q-03** | **High** | **The database backup taken before migrations is not a consistent copy.** `deploy.yml:260` tars the app folder, both SQLite files included, **before** `artisan down` (line 325), while the app and the queue worker are writing. For the WAL database it copies the `.sqlite` and `-wal` files at different moments. A migration that goes wrong would be restored from a possibly corrupt copy | After `down`: `sqlite3 .backup` (or `VACUUM INTO`) for both databases, `PRAGMA integrity_check` on the copy, and abort if it fails. As on Design EA-2 | EA-3 |
| Q-02 / O-03 | Medium | The deploy runs CI and builds the frontend on the run's SHA, but the host runs `git reset --hard origin/feature/ecosystem-sso`. A merge landing during the CI gate ships untested code with assets built from the older commit | Pass `github.sha` and reset to it | EA-3 |
| O-02 | Medium | Nothing reports whether the scheduler or the queue is alive: no heartbeat, `/up/scheduler` is 404, no failed-job alert, and `cron-scheduler.log` is overwritten every minute. The frozen library went unnoticed | Essential heartbeat; `/up/scheduler` returns 503 when stale and reports the oldest pending and failed jobs. **Owner:** an external uptime monitor | EA-3 |
| O-04 | Medium | No `/.well-known/security.txt` and no `SECURITY.md` | Add both, as on InfoDot R-21 | EA-1 |
| O-01 | Medium | Backups are on the same host only (the nightly fleet backup plus three rollback tarballs in `$HOME`); nothing is copied off the host | **Owner:** an off-host target | **owner** |
| Q-06 / Q-07 | Low | CI: an unused Postgres service, a migrate step whose database `phpunit.xml` overrides, a Docker build gating a deploy that never uses Docker, actions pinned to tags not SHAs | Tidy; pin to SHAs | EA-6 |
| O-06 / Q-08 | Low | The public Actions logs show the host app path (the cPanel account name), untracked file names and migration names. No secrets, `.env` or log contents are printed (checked) | Print paths relative to `$HOME` | EA-3 |
| O-07 | Low | The monitoring docs are an aspirational OpenTelemetry guide; there is no runbook; `docs/deployment.md` does not mention essential-only | Runbook: deploy, rollback, restore, cron status | EA-3 |
| O-08 / Q-09 | Low | `/api/docs` returns a developer note. Running the tests rewrites the tracked `public/api-docs/openapi.json`, whose server is `http://localhost` | Generate to a temp path in tests; production server URL | EA-6 |

## 4. Verified sound (positive evidence)

- **Tenant isolation:**
  - `HasTeamScope` and `TeamContext` fail closed on all 13 team-owned models (`AnalyticsTeamScopeTest`). `DashboardWidget` and `ReportRun` are reached only through a scoped parent.
  - Every Livewire action that takes an ID re-reads through the scoped model and checks a gate or policy (`Roles/ViewerRoleMatrixTest`, `Integrity/MemberReadOnlyTest`).
  - API saved-report `{id}` lookups are scoped (`SavedReportApiTest`). The web report download is scoped by `team_id` (`ReportDownloadTest`). Scout search is constrained by `team_id`, with LIKE wildcards escaped.
  - Broadcast channels require an ID or team match plus entitlement (`BroadcastChannelsTest`).
  - Caches are keyed by company UUID.
  - `is_platform_operator` is not mass-assignable (`PlatformHealthIsStaffOnlyTest`).
- **Ingestion endpoints:**
  - Server-to-server ingest:
    - HMAC over `{timestamp}.{body}` compared with `hash_equals`
    - a ±300-second window and constant work on failure
    - a per-platform secret and a generic 401
    - a 64 KB cap before parsing
    - an IP throttle before authentication, a per-platform limit after it, and a 48-per-day cap
    - idempotent on a unique key
  - User-token ingest: the HMAC is mandatory, and the webhook secret is cast `encrypted` and hidden (legacy plaintext migrated).
  - Contract validation is strict on keys, numbers, range, time and currency. Only numeric catalogue metrics are accepted, so no end-user personal data comes in.
  - Tests: `WebhookTest`, `WebhookSecretTest`, `ServerIngestTest`, `IngestContractTest`.
- **Injection and output:** every raw SQL fragment is a constant. Every model has an explicit `$fillable`. CSV formula injection is neutralised (`safeCell`). HTML reports escape every cell. The feed parser uses `LIBXML_NONET`.
- **SSRF:** sources come only from config, https plus a per-source host allowlist, no userinfo or port, redirects re-checked.
- **Authentication:**
  - The OIDC client uses PKCE, state and nonce, RS256 only, with issuer, audience, `azp` and token-age checks, single-use state, and a back-channel logout `jti` replay guard.
  - Local login is refused twice (`authenticateUsing` and `RefuseLocalSignIn`). Registration is closed.
  - The legacy `/auth/ecosystem` route:
    - reads the token from the body only and pins the Origin
    - is throttled, requires the `ecosystem:read` ability, and accepts each token once
    - regenerates the session and blocks open redirects
  - `/go/{kind}/{slug}` resolves configured URLs only.
- **Visitor privacy:**
  - Public library pages run in a `public` middleware group with no session, cookie or CSRF middleware, and the page cache refuses cookie-setting responses. Verified live: no `Set-Cookie`.
  - No raw IP or user agent is stored; bots and prefetch requests are excluded; search entries have no user link.
  - No third-party scripts, fonts or trackers on public pages, so no consent banner is needed.
  - Export and erase exist, and are never blocked by billing state.
  - The digest is opt-in with a signed stop link.
- **Account and member deletion of shared content:** removing a member, or deleting a non-owner account, keeps the reports and dashboards they wrote (`nullOnDelete`). An owner who leaves the company in InfoDot is handed over or suspended, not deleted. Only the owner's own account deletion (D-01) and team deletion (S-03) remain.
- **Notifications:**
  - Database first, mail last.
  - Minimal payload, with failures isolated per member.
  - Dedupe keys with unique-violation handling, sending only on creation.
  - Provenance and demo gating.
  - Bell scoped to the user and team.
- **Deploy pipeline:**
  - A branch guard, and the CI gate as a reusable workflow.
  - A manifest check and a staged build swap.
  - `APP_DEBUG` and `APP_ENV` forced.
  - Orphan migrations moved aside.
  - The crontab written under the shared flock with read-back and restore, then `queue:restart`.
  - A maintenance trap that leaves the site down deliberately, with the rollback name in the log.
  - Smoke checks with leak probes. The smoke check accepts `/login` 200 or 302, so deploys are not falsely red.
- **CI:** runs on every pull request and on pushes to `feature/**` (so on the trunk). `composer audit` gates. The coverage floor is 80%. Pint is clean. Nothing secret is printed.
- **Logs:** daily files kept 14 days at level `warning`, with no request bodies or secrets.
- **Contact domains:** every address in the legal pages and config is on `infodot.co.za`, an owner domain. None is parked or third-party (contrast Dot.Agents).

## 5. Remediation plan

One PR per phase, each based on **`feature/ecosystem-sso`**:
- merged on green CI with the owner's go-ahead;
- deployed one at a time, never overlapping another Dot deploy, after InfoDot `backups.yml` `mode=run` then `mode=verify`.

Every fix gets a regression test, and every phase re-runs the full suite. A fix that holds the SQLite write lock longer must be measured under concurrency before merging (the Design EA-4 lesson).

| Phase | Scope | Findings |
| --- | --- | --- |
| **EA-1** Security and data protection | Company teams survive their owner's account deletion; guard team deletion; email locked under SSO; fix the re-check bypass and Livewire gap; random weekly visitor salt; full account export and erase; SSO-user account deletion; cap the report limit; generic errors; Sanctum ability and entitlement checks; Livewire hardening; security.txt and SECURITY.md | D-01, S-03/D-07, S-01, S-02, D-03, D-06, D-05 (in-app part), S-07, P-03 (cap), S-04, S-10, E-09 (export), O-04 |
| **EA-2** Cron and communication | Restore the jobs the owner approves to the essential list, with a test that every notifying job is listed; honest paused or stale states in the library and scheduled reports; per-user notification preferences; RFC 8058 POST unsubscribe; team-aware alert links; queued invitation and claim mail with cleanup; bell read fix; digest guard; deploy mail warning plus a mail-config test send; docs | E-01, E-02, E-03 (code part), F-01, F-02, F-03, F-04, D-02, E-04–E-08, E-10, E-11, U-03 |
| **EA-3** Data integrity and operations | Consistent SQLite backup after `down` with an integrity check; deploy pinned to the tested SHA; WAL plus a preflight check; scheduler and queue heartbeat with `/up/scheduler`; unique DNA index; idempotent engine runs with `failed()`; insight dedupe; encrypted rollback copies; quieter Actions log paths; runbook | Q-03, Q-02/O-03, P-01, O-02, P-11, Q-11, P-05, D-14, O-06, O-07, S-08 (document) |
| **EA-4** Performance and retention | Incremental per-team compute jobs with batched upserts; streamed exports; retention and prune for every growing table (essential); audit-log coverage, hash chain and IP retention; search-text masking; pagination; SQL aggregation on the dashboard; polling trims; worker-cadence measurement; ingest auto-connect opt-in | P-02, P-03 (stream), P-04, D-11, D-08, D-13, P-06–P-10, P-12, Q-12, S-09 |
| **EA-5** UX/UI and accessibility | Legal pages in the public layout; a seeded local rendered pass of the workspace and `/me` with an axe WCAG 2.2 sweep at three widths in both themes, keyboard and focus pass, all through the design skills (impeccable before done); workspace CSP nonces; the axe sweep becomes a CI gate | U-01, U-02, U-04, S-05 |
| **EA-6** Code quality and CI | A real PHPStan gate (baseline, then burn down); date bomb fixed; stray HTTP prevented and the AI client moved to the `Http` facade with retry; truthful provider message; dependency updates and Dependabot; CI tidy-up and actions pinned to SHAs; OpenAPI generation; sso-client drift test; `.env.example` | Q-01, Q-04, Q-05, Q-10, Q-13, Q-06/Q-07, O-08/Q-09, Q-14–Q-17 |
| **EA-7** Legal wording (owner-approved) | Privacy policy, terms and cookie policy matched to what the code does, including the library, search log, digest and AI transfer; company name; Information Officer | D-04, D-09, D-12 |
| **EA-8** Independent re-score | Three fresh reviewers who did not build the fixes re-score on the merged trunk, checking that fixes did not add new problems; final report `docs/programme/EA_FINAL_REPORT.md` | all |

EA-1, EA-3 and EA-6 touch different files and can be built in parallel. EA-2 needs the owner's cron decision first. EA-5 follows EA-1 (the legal layout).

## 6. Owner items (not done here)

1. **Essential-only cron scope.** Which paused jobs to restore: briefings (AI cost), engines, metrics compute, `intelligence:collect` plus `library:scan` (without them the digest sends nothing), `intelligence:prune` (POPIA retention), scheduled reports. Mind the 27 Nov CPU incident. The code change is one config list (E-01, E-02, F-01, D-02).
2. **Production mail.** Confirm or set SMTP in the host `.env`. Infodot.co.za SPF is `~all` and DMARC `p=none` with no reporting address; tighten after delivery is confirmed (E-03). Confirm the `privacy@`, `support@` and `hello@infodot.co.za` mailboxes exist and are read.
3. **Legal.** Approve the privacy, terms and cookie wording (EA-7). Choose the legal entity name (BluePin Inc vs BluPin Inc), and name the Information Officer and a deputy with a physical address. Confirm Anthropic's data-retention terms for the cross-border transfer (D-04, D-09).
4. **Backups.** An off-host copy target (O-01). Confirm this app's key in InfoDot `backups.yml` `mode=inventory` before the first EA deploy.
5. **Monitoring.** An external uptime monitor on `/up` and, after EA-3, `/up/scheduler` (O-02).
6. **Branch protection.** Required status checks on `feature/ecosystem-sso` (Q-02).
7. **Ecosystem.** A signed InfoDot → platform account-deprovision hook (D-05). Company-team deletion policy: forbid it, or soft delete with a grace period (S-03).
8. **Host facts.** Whether a proxy or CDN sits in front, for throttles (S-08). cPanel access-log retention (D-13). Whether old Sanctum token rows exist (S-04).
9. **Typo check.** `config/ecosystem.php:37` gives Dot.Press as `pres.infodot.co.za`; confirm it is not meant to be `press.`.
