# Enterprise readiness audit: final report (Dot.Analytics)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26). Baseline: `docs/programme/EA_ENTERPRISE_AUDIT.md` (EA-0, 2026-12-01).

This repository is public. Exploit detail is kept in the owner's private audit folder, and this report describes findings at the level of what was
wrong and what was done. The trunk is `feature/ecosystem-sso` (the default branch); `main` is stale.

## 1. Executive summary

| | |
| --- | --- |
| Baseline (EA-0) | **6.3 / 10**, no Critical, 6 High |
| Independent re-score (EA-8, `4eb9b55`) | **6.9 / 10**, scored by three reviewers who had not seen this report or any earlier audit note |
| After the re-score | The findings code can close are fixed and retested in the EA-8 PR. Not re-scored again |
| Target | 9.5 to 10. **Not reached**, and not claimed |
| Deployed | **No.** Nothing from EA-1 to EA-8 is live; the production deploy is manual and waits for the owner |
| Legal wording (EA-7, #70) | **Draft, not merged**: needs the owner's confirmation of the entity name, an Information Officer with an address, Anthropic's data-processing terms and the two mailboxes |

No Critical is open. The reviewers found tenant isolation held under test (another company's API calls refused, viewer tokens refused every write, Livewire
actions given another company's ids did nothing), the signed snapshot ingest correct (a wrong secret, a stale timestamp and an unknown platform all got the same
refusal; twelve concurrent identical posts made one record and eleven replays), InfoDot sign-in strict (RS256 only, nonce, state, PKCE, single-use logout token),
a public library that counts visitors without keeping anyone, and a release pipeline that deploys the exact tested commit with a checked SQLite copy.

**Why the target is not reached.**

1. **Performance (5.8) and functional correctness (6.3).** Three defects the reviewers measured are fixed in EA-8: the hourly metrics run never found its own
   existing rows on SQLite and attempted about 1,200 failing inserts per team per run, each taking the write lock; the AI engines re-called the model every six
   hours on unchanged data, so a two-platform team spent its monthly allowance by about day 18 and then had briefings and Ask refused; and the anomaly detector
   raised a critical alert and an email every weekend for any metric with a weekly rhythm, and every day for ten days after one level shift. Still open: the
   engine jobs for 500 teams all land in one queue behind one cron worker, and the hourly compute re-reads 90 days of payloads per team.
2. **The signed-in workspace is two design languages (UX 6.6).** The overview, `/me` and the public library follow DESIGN.md; the other panels (figures,
   insights, briefing, ask, reports, sources, search) are older, with about 370 inline styles, jargon headings, and chart text that scales with the picture
   (4 px on a phone, 28 px on a desktop). That is design work through the design skills, not a quick fix.
3. **Backups and retention (O-01, S-05).** No scheduled or off-host backup runs, and the retention prunes are not in the essential cron list, so the retention
   the policy describes is not enforced. These are owner decisions.
4. **Entitlement is enforced on browser routes only (S-02)** and one per-platform ingest secret can write to any company (S-04).
5. **The privacy policy is out of date (S-06)**; the fix is the owner-approved wording in draft #70.

## 2. Phases delivered

| Phase | PR | What it closed |
| --- | --- | --- |
| EA-0 audit and plan | #67 | Baseline 6.3, findings register, plan |
| EA-1 security and data protection | #68 | A company survives its owner's deletion, guarded team deletion, SSO re-check, export and erase, report limit cap |
| EA-3 data integrity and operations | #69 | Consistent SQLite copy, pinned deploy, heartbeats, idempotent engine runs |
| EA-2 cron and communication | #71 | Notifying jobs essential (owner approved), unsubscribe, preferences, company-aware links |
| CI reuse | #72 | A deploy reuses a green CI run for the exact commit |
| EA-4 performance and retention | #73 | `analytics:prune` with a retention per table, masked search questions, AI usage index |
| EA-5 UX and accessibility | #74 | Legal pages on the public layout, chart role, axe sweep in CI |
| EA-6 code quality and CI | #75 | PHPStan, Pint and `composer validate` gated, AI client on `Http` with retry, no stray HTTP in tests, Dependabot, pinned actions |
| EA-7 legal wording | #70 | **Draft** (owner approval) |
| EA-8 independent re-score and fixes | this PR | Re-score by three fresh reviewers; their fixable findings closed |

## 3. Final scorecard

Scores are the independent reviewers' scores on `4eb9b55`. The EA-8 fixes landed after scoring and are not credited.

| Area | Weight | Final | Reviewer | Evidence |
| --- | ---: | ---: | --- | --- |
| Security and data protection | 20% | **7.8** | Security and operations | Isolation, signed ingest, strict SSO, private library all held; deducted for a workspace policy that allows inline and eval script, entitlement only on browser routes, a shared AI budget that self-provisioned accounts can drain, an ingest secret not bound to a company, an out-of-date policy, an audit log covering one table |
| Functional correctness | 15% | **6.3** | Functional | Ingest and replay solid; anomaly alerts every weekend and daily after a shift, engines re-called on unchanged data, `period_date` filter empty on SQLite, export drops currency, scheduled reports deliver nothing |
| UX/UI quality | 15% | **6.6** | UX and code | Strong public library and overview; the other signed-in panels are an older design with jargon, chart text that scales, search results that all open the dashboard |
| Accessibility | 10% | **7.4** | UX and code | Skip link, focus rings, menus and charts work by keyboard, no violations on public pages; account button name mismatch, silent Ask and generate results, Jetstream pages without an h1 and with low contrast |
| Email and notifications | 10% | **6.6** | Functional | In-app copy first, opt-outs honoured, one-click digest unsubscribe; alert mails had no preference link and went to the dashboard, one mail per anomaly per member, invitation addresses case-sensitive on SQLite |
| Performance and scalability | 10% | **5.8** | Functional | Fast pages and ingest at 730,000 snapshots; the hourly compute wrote failing inserts, 5,000 engine jobs into one queue, no retention running |
| Code quality and architecture | 10% | **7.0** | UX and code | Pint clean, PHPStan zero over a 76-entry baseline, 1,432 tests; the suite ran out of PHP's default memory, inline styles forced `unsafe-inline`, duplicated chart code, stale docs |
| Infrastructure and operations | 10% | **7.0** | Security and operations | Exact-commit deploy, checked SQLite copies, locked cron, heartbeat; no running backup, no rollback, no approval gate on production, thin monitoring |
| **Weighted total** | 100% | **6.9** | | 6.3 at baseline |

## 4. Findings from the re-score, and what happened

| ID | Sev | Finding | Status |
| --- | --- | --- | --- |
| P-01 | High | The metrics run's existing-row lookup never matched on SQLite (dates stored with a time), so every run tried to insert every row again | **Fixed**: the day is compared, not the string. Test added: a second run inserts nothing |
| F-03 | High | Scheduled engine runs re-called the model on unchanged data, exhausting the AI allowance | **Fixed**: a scheduled run skips an engine that completed within a day and has seen no newer snapshot; an engine asked for by name, new data, or a day passing still runs. Test added |
| F-01 | High | A weekly rhythm raised a critical alert and email every weekend | **Fixed**: with at least four earlier points on the same weekday the latest is compared with those. Test added |
| F-02 | High | A persistent level shift raised an alert a day for about ten days | **Fixed**: a later point no further out than 25% beyond an open alert's value, in the same direction within a week, is the same shift; a materially worse one still raises its own. Tests added |
| E-02, E-01 | Medium | Alert and briefing mails went to the dashboard, never named the company, and had no way to stop them | **Fixed**: they link to the company-open address, name the company and point to the preferences. Test added. Open: a List-Unsubscribe header on these mails |
| E-04 | Medium | Invitation addresses were case-sensitive on SQLite: a mixed-case invitation could never be accepted | **Fixed**: kept lower case; lookup case-insensitive. Test added |
| U-02 | High | Jetstream pages requested avatars from a third party (leaking the name) and CSP then blocked them | **Fixed**: the default avatar is drawn locally. Test added |
| U-15 | Low | Forgot-password reused the sign-in title and had no h1 | **Fixed**. Test added |
| A-02, A-05 | High/Med | Ask results and briefing states were silent to screen readers; period toggles had no pressed state | **Fixed** for the Ask answer and error and the briefing panel; the other panels' results are open |
| C-01 | High | The suite ran out of PHP's default memory | **Fixed**: `phpunit.xml` sets 1 GB |
| O-08 | Low | The detailed health reply returned raw exception text | **Fixed**: the cause goes to the log |
| O-10 | Low | Env file variants were not ignored in a public repo | **Fixed** |
| C-05 | Medium | The wiki named the wrong framework, PHP and database | **Fixed** (wiki); other stale docs open |
| A-01 | High | The account button's name does not contain its visible initials | Open: the component is the shared Dot UI one, copied on every platform; the fix belongs in Dot UI |
| U-01 | High | Chart text scales with the picture | Open: needs the chart redrawn with its labels outside the scaled drawing |
| P-02 | High | 5,000 engine jobs per cycle at 500 teams in one queue behind one cron worker | Open: needs queue separation or staggering; worker cadence is an owner decision |
| P-03, P-05, F-05, F-06, F-09 | Medium | Hourly compute re-reads 90 days per team; unbounded alert lists; the `period_date` API filter is empty on SQLite; the export drops currency and truncates; alerts never auto-resolve | Open |
| S-01 | Medium | The workspace policy allows inline and eval script | Open: needs Alpine's strict build, a dependency change that needs approval |
| S-02, S-03, S-04 | Medium | Entitlement only on browser routes; the shared AI budget can be drained by self-provisioned accounts; an ingest secret can write to any company | Open |
| S-05, P-04 (S-05/P-04) | Medium | The retention prunes are not in the essential cron list | **Owner**: cron scope |
| O-01, O-02, O-03 | High/Med | No running or off-host backup; no automatic rollback; no approval gate on the production deploy | **Owner** |
| S-06 | Medium | The privacy policy omits the library, the search log and watchlists, and its retention text disagrees with `config/retention.php` | **Owner**: wording in draft #70 |
| F-07 | Medium | Scheduled reports deliver nothing and are paused in production | **Owner**: cron scope and what a report should do |
| F-08 | Medium | A member invited locally to an InfoDot-linked company is detached at the next sign-in | Open: needs the invitation to go through InfoDot |
| U-03..U-14, A-03, A-04, A-06..A-12, C-02..C-11 | Med/Low | Older-design panels, jargon, search results that open the dashboard, first-run copy written for developers, native confirm dialogs, targets under 24 px, Jetstream pages, inline styles, duplicated chart code, dead Jetstream parts, Tailwind 3 and 4 together | Open: design work through the design skills |
| Remaining Low items | Low | The rest of the reviewers' reports | Open |

## 5. Regression check

The compute fix only changes which existing row is found; the unique index and the race fallback are untouched. The engine skip applies to scheduled runs only
and runs again after a day, so no engine goes more than 24 hours without a run. The anomaly changes can only suppress alerts: the weekday comparison needs four
earlier same-weekday points and falls back to the whole window otherwise, and an alert that goes materially further out is still raised. Invitation
addresses are normalised on the way in and matched case-insensitively on the way out. The full suite (1,441 tests), PHPStan (the baseline did not grow), Pint and
the accessibility job pass. Not re-measured: the compute fix against a real host database (the first run after deploy will show it in the log), the weekday
rule against real company data, and the screen-reader announcements with a real screen reader.

## 6. What the owner needs to do

1. Confirm the four items in draft #70 (entity name, Information Officer and address, Anthropic's terms, the two mailboxes) so the legal wording can merge.
2. Decide the cron scope so `analytics:prune` and `intelligence:prune` run (retention), and whether scheduled reports should run and what they should deliver.
3. Decide a backup that runs and leaves the host, a restore drill, and an approval gate on the production deploy.
4. Decide whether the shared AI budget needs a per-person limit, and whether one ingest secret per platform is enough or each should be bound to a company.
5. Approve (or not) Alpine's strict build so the workspace can drop inline and eval script, and plan the older-design panels through the design skills.
6. Deploy the merged trunk after a verified backup (InfoDot `backups.yml`, key `analytics`), watching the first compute run: it should log no failing inserts.
