#!/bin/bash
# The remote half of deploy.yml's "Deploy the code" step. The workflow streams this file over ssh (bash -s) from the
# runner's checkout of the exact commit CI tested, so it is pinned like the rest of the release. It lives in a file
# because GitHub refuses to start a workflow whose run block holds expressions and exceeds 21,000 characters.
# Inputs arrive as environment variables on the ssh command line.
set -euo pipefail
cd "$DEPLOY_PATH"
PHP=php
DOCROOT="$(dirname "$DEPLOY_PATH")"
APPDIR="$(basename "$DEPLOY_PATH")"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
# An explicit refspec: a checkout made with --single-branch only maps
# its own branch, and `git fetch origin <branch>` alone would then
# leave origin/<branch> unresolved.
REFSPEC="+refs/heads/$BRANCH:refs/remotes/origin/$BRANCH"
# Paths in this log are relative to the home folder (~/...), never /home/<cPanel account>/... (audit O-06).
tilde() { case "$1" in "$HOME"/*) printf '~/%s' "${1#"$HOME"/}" ;; *) printf '%s' "$1" ;; esac; }
SHOW_PATH="$(tilde "$DEPLOY_PATH")"
envval() { grep -E "^$1=" .env | tail -1 | cut -d= -f2- | tr -d "\"' " || true; }

[ -f .env ] || { echo "::error::$SHOW_PATH has no .env. This pipeline updates a LIVE install; a first install needs its own bootstrap (docs/deployment.md)."; exit 1; }
[ -d public/build.incoming ] || { echo "::error::the staged frontend (public/build.incoming) is missing -- the upload step did not run."; exit 1; }
# The run's own commit: the one the CI gate tested and the frontend was built from (audit Q-02/O-03).
case "${SHA:-}" in
  ""|*[!0-9a-f]*) echo "::error::no valid commit to deploy (SHA='${SHA:-}'); nothing was changed."; exit 1 ;;
esac

# ---- rollback copy, outside every web root; the newest three are kept
# It holds .env (APP_KEY) and every upload, so it is created owner-only (umask 077, then chmod 600; audit D-14).
# The live SQLite files are left out of it: a tar of a database the app and the queue worker are writing, with
# its -wal read a moment later, is not a consistent copy. Consistent copies are taken below, once maintenance
# mode has stopped the writes (audit Q-03).
BACKUP="$HOME/dot-analytics-$MODE-$STAMP.tgz"
( umask 077; tar czf "$BACKUP" --exclude=./vendor --exclude=./node_modules --exclude=./storage/logs --exclude=./public/build --exclude=./public/build.incoming --exclude='*.sqlite' --exclude='*-wal' --exclude='*-shm' . )
chmod 600 "$BACKUP"
ls -1t "$HOME"/dot-analytics-*.tgz | tail -n +4 | xargs -r rm -f
SHOW_BACKUP="$(tilde "$BACKUP")"
echo "== Rollback copy: $SHOW_BACKUP ($(du -h "$BACKUP" | cut -f1))  [restore: docs/runbook.md -- stop writes, tar xzf it over the app folder, then put the SQLite copies back]"
DBDRIVER="$(envval DB_CONNECTION)"
case "${DBDRIVER:-}" in
  sqlite) echo "== Database: sqlite. Consistent copies of the SQLite files are taken once maintenance mode starts (below)." ;;
  *) echo "== Database: ${DBDRIVER:-unset}. It is NOT inside the rollback copy: confirm a database backup exists before migrations run." ;;
esac

# ---- SQLite files: the main database (DB_DATABASE) and the public intelligence store (INTEL_DB_DATABASE)
MAIN_DB=""
if [ "${DBDRIVER:-}" = "sqlite" ]; then MAIN_DB="$(envval DB_DATABASE)"; MAIN_DB="${MAIN_DB:-database/database.sqlite}"; fi
INTEL_DB=""
INTEL_DRIVER="$(envval INTEL_DB_DRIVER)"
if [ "${INTEL_DRIVER:-sqlite}" = "sqlite" ]; then INTEL_DB="$(envval INTEL_DB_DATABASE)"; INTEL_DB="${INTEL_DB:-storage/intelligence/intelligence.sqlite}"; fi
case "$MAIN_DB" in ""|/*) ;; *) MAIN_DB="$DEPLOY_PATH/$MAIN_DB" ;; esac
case "$INTEL_DB" in ""|/*) ;; *) INTEL_DB="$DEPLOY_PATH/$INTEL_DB" ;; esac
# SQLite's own tools when the host has the sqlite3 binary, PHP's PDO otherwise. Both copy a consistent snapshot
# whatever sits in the -wal: `.backup` is the online backup API, VACUUM INTO writes a fresh, compacted file.
db_copy() {
  if command -v sqlite3 > /dev/null 2>&1; then
    sqlite3 -cmd ".timeout 15000" "$1" ".backup '$2'"
  else
    $PHP -r 'try { $db = new PDO("sqlite:".$argv[1]); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->exec("PRAGMA busy_timeout = 15000"); $db->exec("VACUUM INTO ".$db->quote($argv[2])); } catch (Throwable $e) { fwrite(STDERR, "sqlite: ".$e->getMessage()."\n"); exit(1); }' -- "$1" "$2"
  fi
}
db_pragma() {
  if command -v sqlite3 > /dev/null 2>&1; then
    sqlite3 -cmd ".timeout 15000" "$1" "PRAGMA $2;" | head -1
  else
    $PHP -r 'try { $db = new PDO("sqlite:".$argv[1]); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->exec("PRAGMA busy_timeout = 15000"); echo $db->query("PRAGMA ".$argv[2])->fetchColumn(), "\n"; } catch (Throwable $e) { fwrite(STDERR, "sqlite: ".$e->getMessage()."\n"); exit(1); }' -- "$1" "$2"
  fi
}
# Warning only (audit P-01): config/database.php puts the main file in WAL (DB_JOURNAL_MODE, default wal) on
# its next connection; this says what the file is in before the release.
report_journal_mode() {
  local MODE_NOW
  [ -n "$MAIN_DB" ] && [ -f "$MAIN_DB" ] || return 0
  MODE_NOW="$(db_pragma "$MAIN_DB" journal_mode 2>/dev/null || true)"
  echo "== SQLite journal mode $1: ${MODE_NOW:-unknown}"
  if [ "$MODE_NOW" != "wal" ]; then echo "::warning::the main SQLite database is in '${MODE_NOW:-unknown}' journal mode, not WAL. The app switches it on its next connection (DB_JOURNAL_MODE); check .env if this stays."; fi
}
report_journal_mode "(before the release)" || true
# Taken right after `artisan down`, before any code, dependency or migration changes. Each copy must pass
# PRAGMA integrity_check; a failure stops the deploy with the site DOWN and the copy named in the log.
DB_COPIES=""
snapshot_databases() {
  local PAIR LABEL SRC DST RESULT
  for PAIR in "main:$MAIN_DB" "intel:$INTEL_DB"; do
    LABEL="${PAIR%%:*}"; SRC="${PAIR#*:}"
    [ -n "$SRC" ] || continue
    if [ ! -f "$SRC" ]; then echo "== SQLite copy ($LABEL): no file at $(tilde "$SRC") yet; nothing to copy"; continue; fi
    DST="$HOME/dot-analytics-$MODE-$STAMP.$LABEL.sqlite"
    rm -f "$DST"
    if ! ( umask 077; db_copy "$SRC" "$DST" ); then
      rm -f "$DST"; echo "::error::SQLite copy ($LABEL): the backup of $(tilde "$SRC") failed."; return 1
    fi
    chmod 600 "$DST"
    RESULT="$(db_pragma "$DST" integrity_check 2>/dev/null || true)"
    if [ "$RESULT" != "ok" ]; then
      echo "::error::SQLite copy ($LABEL): PRAGMA integrity_check on $(tilde "$DST") did not answer ok."; return 1
    fi
    ls -1t "$HOME"/dot-analytics-*."$LABEL".sqlite 2> /dev/null | tail -n +4 | xargs -r rm -f
    DB_COPIES="$DB_COPIES $(tilde "$DST")"
    echo "== SQLite copy ($LABEL): $(tilde "$DST") ($(du -h "$DST" | cut -f1)), integrity ok  [restore: docs/runbook.md]"
  done
}
SNAPSHOT_FAILED="The deploy stopped: a consistent copy of a SQLite database could not be made or failed its integrity check (see above). The site was left DOWN on purpose; no code, dependency or migration has changed yet. Rollback copy: $SHOW_BACKUP. Fix the cause and run this workflow again, or bring the previous release back with: php artisan up"

# ---- application-folder guard
# The application folder (the one that holds artisan, .env, database/, storage/, vendor/) sits inside the docroot,
# beside public/. Where it has no `.htaccess` that denies access, the web server serves it: on 2026-10-20 four
# platforms answered 200 for database/database.sqlite, storage/logs/laravel.log, composer files and
# vendor/autoload.php. This writes the deny file the same way the manual app-folder-guard.yml workflow does.
# It runs BEFORE any `artisan down` and can never fail the deploy: the body is a subshell with `set +e`, and
# every outcome (including a failed write) is one line in the log. The file is not tracked, so `git reset --hard` leaves it alone.
guard_app_folder() (
  set +e
  F="$DEPLOY_PATH/.htaccess"
  # Once the subdomain's document root is <app>/public (the docroot move, InfoDot docs S-2e) the app
  # folder is not served at all, and a deny file in it would block the whole site: do not write one.
  # The host's own answer decides; a marker file is the fallback if the lookup fails.
  APP_REAL="$(cd "$DEPLOY_PATH" 2>/dev/null && pwd -P)" || APP_REAL=""
  CURRENT_DOCROOT="$(uapi --output=json DomainInfo single_domain_data domain=analytics.infodot.co.za 2>/dev/null | sed -n 's/.*"documentroot" *: *"\([^"]*\)".*/\1/p' | head -1)"
  if [ -n "$APP_REAL" ] && { [ "$CURRENT_DOCROOT" = "$APP_REAL/public" ] || [ -f "$DEPLOY_PATH/.docroot-is-public" ]; }; then
    echo "== app-folder guard: skipped (the document root is $(tilde "$APP_REAL")/public; the app folder is not served)"
    exit 0
  fi
  if [ ! -f "$DEPLOY_PATH/artisan" ]; then echo "== App-folder guard: skipped (no artisan in $SHOW_PATH)"; exit 0; fi
  # An app folder directly in the home folder may itself BE the docroot: denying it would take the site down.
  if [ "$(dirname "$DEPLOY_PATH")" = "$HOME" ]; then echo "== App-folder guard: skipped ($SHOW_PATH is directly in the home folder, it may be the docroot)"; exit 0; fi
  if [ -f "$F" ] && grep -q 'Require all denied' "$F"; then
    echo "== App-folder guard: already present"
  elif [ -f "$F" ]; then
    if cp "$F" "$F.before-guard" && printf '\n# Dot: the application folder is never served.\nRequire all denied\n' >> "$F"; then
      echo "== App-folder guard: appended to the existing .htaccess (original kept as .htaccess.before-guard)"
    else
      echo "::warning::App-folder guard: could not append to $(tilde "$F") (deploy continues)"
    fi
  else
    if printf '# Dot: the application folder is never served.\nRequire all denied\n' > "$F"; then
      echo "== App-folder guard: written (new .htaccess)"
    else
      echo "::warning::App-folder guard: could not write $(tilde "$F") (deploy continues)"
    fi
  fi
  exit 0
)
guard_app_folder || true

# A failure leaves the site exactly as it is -- DOWN if maintenance
# mode had started -- and says which, with the way back.
trap 'if [ -f storage/framework/down ]; then echo "::error::The deploy failed AFTER maintenance mode started. The site was left DOWN on purpose. Rollback copy: $SHOW_BACKUP; SQLite copies:${DB_COPIES:- none taken}. Inspect the log above (or the newest storage/logs/laravel-*.log on the host) and run this workflow again, or restore the copy and run: php artisan up"; else echo "::error::The deploy failed BEFORE maintenance mode started; the site is still serving the previous release. Rollback copy: $SHOW_BACKUP."; fi' ERR

# Git hooks on the host never run during a release. The Forms host's old
# checkout carried a Git LFS post-checkout hook but no git-lfs, so its
# first adopt died on `git checkout` AFTER maintenance mode started.
export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=core.hooksPath GIT_CONFIG_VALUE_0=/dev/null

# ---- code
# The host checks out exactly the run's commit ($SHA: the code the CI gate tested and the frontend was built
# from), never whatever origin/$BRANCH points at by the time this runs (audit Q-02/O-03). It must be on the
# branch; the check runs before maintenance mode, so a refusal leaves the site serving.
pin_release() {
  git cat-file -e "$SHA^{commit}" 2> /dev/null && git merge-base --is-ancestor "$SHA" "origin/$BRANCH"
}
NOT_ON_BRANCH="Commit ${SHA:0:12} (this run's) is not on origin/$BRANCH; refusing to deploy it. The site was not taken down and nothing was changed."
if [ ! -d .git ]; then
  if [ "$MODE" != "adopt" ]; then
    echo "::error::$SHOW_PATH is not a git checkout yet. Run drift.yml, read it, then run this workflow once with confirm=adopt."; exit 1
  fi
  git init -q
  git remote add origin "$REPO_URL"
  git fetch -q origin "$REFSPEC"
  pin_release || { rm -rf .git; echo "::error::$NOT_ON_BRANCH"; exit 1; }
  $PHP artisan down --retry=30 || true
  snapshot_databases || { echo "::error::$SNAPSHOT_FAILED"; exit 1; }
  git reset -q "$SHA"
  echo "== Tracked files that differ on the host (replaced by $BRANCH at ${SHA:0:12}; copies are in the rollback tar):"
  git status --short | grep -v '^??' || echo "   (none)"
  git checkout -q -- .
  git checkout -q -B "$BRANCH" "$SHA"
else
  echo "== Current release: $(git rev-parse --short HEAD)"
  if [ "$MODE" = "adopt" ]; then
    # The folder is already a checkout, but of the host's own history
    # (commits that were never pushed). Keep that history on a branch
    # before the new code replaces the files, so nothing is lost even
    # if the rollback copy is later deleted.
    KEEP="host-before-adopt-$STAMP"
    git branch -f "$KEEP" HEAD
    echo "== Host history kept on local branch $KEEP (also inside the rollback copy)."
    echo "== Remote before: $(git remote get-url origin 2>/dev/null | sed 's#//[^@/]*@#//#' || echo none)"
    if git remote get-url origin >/dev/null 2>&1; then git remote set-url origin "$REPO_URL"; else git remote add origin "$REPO_URL"; fi
    echo "== Tracked files that differ or are deleted on the host (replaced by origin/$BRANCH; copies are in the rollback tar):"
    git status --short | grep -v '^??' | head -40 || echo "   (none)"
  fi
  git fetch -q origin "$REFSPEC"
  pin_release || { echo "::error::$NOT_ON_BRANCH"; exit 1; }
  $PHP artisan down --retry=30 || true
  snapshot_databases || { echo "::error::$SNAPSHOT_FAILED"; exit 1; }
  git reset --hard "$SHA"
  git checkout -q -B "$BRANCH" "$SHA"
fi
echo "== Code: $(git rev-parse --short HEAD) ($BRANCH, pinned to this run's commit)"

# ---- files on the host that the branch does not have
# Untracked files survive a takeover on purpose (.env, uploads, local
# state), so say what they are instead of only counting them.
UNTRACKED="$(git ls-files --others --exclude-standard | grep -vE '^(storage/|bootstrap/cache/|public/build|database/[^/]*[.]sqlite)' || true)"
if [ -n "$UNTRACKED" ]; then
  echo "== Files on the host that $BRANCH does not have (kept; first 40):"
  printf '%s\n' "$UNTRACKED" | head -40 | sed 's/^/   /'
fi
# A host-only MIGRATION is the exception: `migrate` would run it next to
# the branch's own files. On the real Dot.Projects host a leftover
# 2026_06_27_000001_create_projects_table sorts before the branch's
# create_projects migration, which is not guarded by hasTable, so a
# normal deploy would fail AFTER maintenance mode started (reproduced on a
# fake host). Move such files aside, never delete them; they are also
# in the rollback copy.
ORPHANS="$(git ls-files --others --exclude-standard -- database/migrations || true)"
if [ -n "$ORPHANS" ]; then
  QUARANTINE="$HOME/dot-analytics-quarantine-$STAMP"
  mkdir -p "$QUARANTINE"
  printf '%s\n' "$ORPHANS" | while IFS= read -r f; do mv "$f" "$QUARANTINE/"; done
  echo "== Moved host-only migration file(s) aside (not in $BRANCH; they would run beside its own):"
  printf '%s\n' "$ORPHANS" | sed 's/^/   /'
  echo "   now in $(tilde "$QUARANTINE")"
fi

composer install --no-interaction --optimize-autoloader --no-dev

# ---- production invariants
# APP_DEBUG=true makes any error, even a harmless 405, answer every
# visitor with a ~840 KB debug page (ecosystem audit D9). Forced off
# BEFORE the config cache is built so a hand-edited .env cannot put
# it back.
if grep -q '^APP_DEBUG=' .env; then
  sed -i 's/^APP_DEBUG=.*/APP_DEBUG=false/' .env
else
  printf '\nAPP_DEBUG=false\n' >> .env
fi
echo "== APP_DEBUG forced to false: $(grep '^APP_DEBUG=' .env | tail -1)"
# APP_ENV=local on a live site mislabels errors and lets any package that
# branches on the environment behave as in development. Checked for
# Dot.Analytics: the only environment() call is the demo seeder
# (database/seeders/DemoMetricsSeeder.php), which must NOT run in production, so
# forcing it is safe here, as APP_DEBUG is above.
if grep -q '^APP_ENV=' .env; then
  sed -i 's/^APP_ENV=.*/APP_ENV=production/' .env
else
  printf '\nAPP_ENV=production\n' >> .env
fi
echo "== APP_ENV forced to production: $(grep '^APP_ENV=' .env | tail -1)"
# Not changed here (each is a choice about this host), but never silent.
if grep -qE '^APP_URL=http://' .env; then echo "::warning::APP_URL is http://, not https://; set it to the https address."; fi
if [ "$(envval BROADCAST_CONNECTION)" = "reverb" ]; then
  echo "::warning::BROADCAST_CONNECTION=reverb, but Reverb cannot run on shared cPanel: every broadcast is queued for a server that is not there and fails. Set BROADCAST_CONNECTION=log (live updates stay off either way)."
fi
for KEYNAME in QUEUE_CONNECTION CACHE_STORE SESSION_DRIVER; do
  if [ "$(envval "$KEYNAME")" = "redis" ]; then echo "::warning::$KEYNAME=redis, but this host has no Redis. Use database."; fi
done
if [ "$(envval QUEUE_CONNECTION)" = "sync" ]; then
  echo "::warning::QUEUE_CONNECTION=sync: queued jobs run inside the web request and the cron worker has nothing to do. Use database."
fi

# ---- frontend: swap the staged build in, keep the docroot copy in step
# public/build is gitignored, so git never refreshes it. The docroot
# may serve its own build/ (a symlink, or on this host sometimes a
# separate copy: Dot.Doc 404'd assets for days that way), and the
# browser reads THAT one while @vite reads this app's manifest.
rm -rf public/build.old
[ -d public/build ] && mv public/build public/build.old
mv public/build.incoming public/build
rm -rf public/build.old
LINK="$DOCROOT/build"
if [ -L "$LINK" ]; then
  echo "== docroot build/ is a symlink; nothing to copy"
elif [ -d "$LINK" ]; then
  rsync -a --delete public/build/ "$LINK/"
  echo "== docroot build/ is a real directory; mirrored from public/build"
else
  ln -s "$APPDIR/public/build" "$LINK"
  echo "== docroot build/ did not exist; linked to $APPDIR/public/build"
fi

# ---- the other static files the browser asks for (fonts, images, robots.txt, favicons)
# Like build/, the docroot may hold its own copy of these instead of serving public/. Roboto (public/dot-ui/fonts)
# is in public/dot-ui, so a docroot that does not have them would serve the pages in a fallback face. Tolerant:
# a failure here is a warning, and the smoke check below fails the run if the font does not answer 200.
(
  set +e
  if [ "$(cd "$DOCROOT" && pwd -P)" = "$(cd public && pwd -P)" ]; then echo "== static files: the docroot is public/ itself; nothing to copy"; exit 0; fi
  for STATIC in images dot-ui; do
    L="$DOCROOT/$STATIC"
    if [ -L "$L" ]; then echo "== docroot $STATIC/ is a symlink; nothing to copy"
    elif [ -d "$L" ]; then rsync -a public/$STATIC/ "$L/" && echo "== docroot $STATIC/ mirrored from public/$STATIC"
    else ln -s "$APPDIR/public/$STATIC" "$L" && echo "== docroot $STATIC/ did not exist; linked to $APPDIR/public/$STATIC"; fi
  done
  for F in robots.txt og-image.png favicon.ico favicon-16x16.png favicon-32x32.png apple-touch-icon.png; do
    if [ -f "public/$F" ] && [ ! -L "$DOCROOT/$F" ]; then cp -p "public/$F" "$DOCROOT/$F" && echo "== docroot $F refreshed"; fi
  done
) || echo "::warning::static files: could not refresh the docroot copies (deploy continues)"

# ---- PHP settings files: carry .user.ini / php.ini into public/ (tolerant, never fails the deploy)
# The owner is moving each subdomain's document root from ~/<host>/ to ~/<host>/<app>/public. The old docroot may hold
# cPanel/MultiPHP per-directory PHP settings (.user.ini and/or php.ini: upload sizes, memory limits). PHP reads
# .user.ini from the directory of the executed script, so after the move they would silently stop applying unless the
# files exist in public/. For each of the two names: a regular file in the docroot and nothing at public/<name> ->
# copy it with cp -p (never overwrite); already in public/ -> left alone; absent in the docroot -> silent. The docroot
# copy is never touched (the live site still uses it until the move) and contents are never printed. The copy is
# untracked, so `git reset --hard` leaves it alone, and this script runs no `git clean`. Skipped when the app folder
# sits directly in the home folder (no docroot above it), like the app-folder guard.
copy_php_ini() (
  set +e
  if [ "$DOCROOT" = "$HOME" ]; then echo "== php ini: skipped ($APPDIR is directly in the home folder, no docroot above it)"; exit 0; fi
  if [ ! -d "$DEPLOY_PATH/public" ]; then echo "== php ini: skipped (no public/ in $APPDIR)"; exit 0; fi
  for INI in .user.ini php.ini; do
    SRC="$DOCROOT/$INI"
    DST="$DEPLOY_PATH/public/$INI"
    if [ -e "$DST" ] || [ -L "$DST" ]; then
      if [ -f "$SRC" ] && [ ! -L "$SRC" ]; then echo "== php ini: $INI already in public/ (left alone)"; fi
      continue
    fi
    if [ -f "$SRC" ] && [ ! -L "$SRC" ]; then
      if cp -p "$SRC" "$DST" 2>/dev/null; then
        echo "== php ini: copied $INI to public/"
      else
        rm -f "$DST" 2>/dev/null
        echo "::warning::php ini: could not copy $INI to public/ (deploy continues)"
      fi
    fi
  done
  exit 0
)
copy_php_ini || true

# ---- database
echo "== Pending migrations:"
$PHP artisan migrate:status --pending 2>&1 | tail -25 || true
if [ "$MIGRATE" = "yes" ]; then
  $PHP artisan migrate --force
  # The public library's reference data (industries, places, sources, series). Idempotent. Without it the front
  # page would list no industries until the first scheduled collection ran.
  $PHP artisan intelligence:install || echo "::warning::intelligence:install failed; the next scheduled collection installs it."
else
  echo "== Migrations NOT run (takeover). Read the list above; the next confirm=deploy runs them, or re-run with migrate=migrate."
fi
# Switch the main file to WAL now, while the site is down and nothing else holds it, rather than on the first
# busy request after `up` (the switch needs the file to itself). WAL is stored in the file, so later
# connections find it already set. Only when .env asks for WAL (DB_JOURNAL_MODE unset or wal); never fails the deploy.
case "$(envval DB_JOURNAL_MODE | tr '[:upper:]' '[:lower:]')" in
  ""|wal) if [ -n "$MAIN_DB" ] && [ -f "$MAIN_DB" ]; then db_pragma "$MAIN_DB" "journal_mode = wal" > /dev/null 2>&1 || true; fi ;;
esac
report_journal_mode "(after the release)" || true

# Targeted clears, NOT optimize:clear: that also empties the cache
# store, which here is the database. If the host database lacks the
# cache table the deploy would crash with the site in maintenance
# mode (found by running this script against a fake host), and a
# release has no business flushing sessions' companions anyway.
$PHP artisan config:clear
$PHP artisan route:clear
$PHP artisan view:clear
$PHP artisan event:clear
$PHP artisan config:cache
$PHP artisan route:cache
$PHP artisan view:cache
$PHP artisan event:cache

$PHP artisan up
trap - ERR
echo "== Deployed: $(git rev-parse --short HEAD)"
