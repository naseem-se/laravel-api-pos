#!/usr/bin/env bash
# Publishes a version of RestaurantOS on this server. Run it in the backend folder.
#
#   bash deploy/release.sh [backend commit] [frontend commit]   publish, by default the newest of origin/main
#   bash deploy/release.sh --back [--restore-database]          return to the version before the last release
#
# The site is closed while it works. If any step fails, the old version and its data come back by themselves.
# Settings: BACKUP_DIR (default ~/restaurantos-backups), SCREENS_SOURCE (default ../frontend, skipped when missing).
set -uo pipefail
umask 022

say()  { printf '%s  %s\n' "$(date +%H:%M:%S)" "$*" || true; }
stop() { say "STOPPED: $*"; exit 1; }

read_settings() {
    # Reads .env itself, not a cached copy, and checks what would make a live site unsafe.
    APP_CONFIG_CACHE=storage/framework/none.php php -- "$CNF" <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$name = config('database.default');
$db = config("database.connections.$name");
$wrong = array_keys(array_filter([
    'APP_ENV must be production' => config('app.env') !== 'production',
    'APP_DEBUG must be false' => (bool) config('app.debug'),
    'APP_KEY is empty, run: php artisan key:generate' => ! config('app.key'),
    'APP_URL must be the full address of this site, without a path' => ! preg_match('~^https?://[^/]+/?$~', (string) config('app.url')),
    'DB_CONNECTION must be mysql or mariadb' => ! in_array($db['driver'] ?? '', ['mysql', 'mariadb'], true),
]));
if (! $wrong) {
    try {
        DB::connection()->getPdo();
    } catch (Throwable $e) {
        $wrong[] = 'the database does not answer: '.$e->getMessage();
    }
}
if ($wrong) {
    fwrite(STDERR, '  '.implode("\n  ", $wrong)."\n");
    exit(1);
}
$quote = fn ($value) => '"'.addcslashes((string) $value, '"\\').'"';
$lines = ['[client]', 'user='.$quote($db['username']), 'password='.$quote($db['password'])];
$lines = [...$lines, ...(empty($db['unix_socket']) ? ['host='.$quote($db['host']), 'port='.(int) $db['port']] : ['socket='.$quote($db['unix_socket'])])];
file_put_contents($argv[1], implode("\n", $lines)."\n");
echo $db['database'], "\n", rtrim(config('app.url'), '/'), "\n";
PHP
}

sql()    { "$MYSQL" --defaults-extra-file="$CNF" --default-character-set=utf8mb4 -N "$DB" "$@"; }
updates() { sql -e 'select count(*) from migrations' 2>/dev/null | tr -d '\r' || true; }

back_up() {
    BACKUP="$BACKUP_DIR/before-release-$(date +%Y-%m-%d-%H%M%S).sql.gz"
    (umask 077; "$DUMP" --defaults-extra-file="$CNF" --single-transaction --quick --routines --no-tablespaces --default-character-set=utf8mb4 "$DB" | gzip > "$BACKUP.part") &&
        gunzip -c "$BACKUP.part" | tail -n 1 | grep -q 'Dump completed' && mv "$BACKUP.part" "$BACKUP"
}

restore() { php artisan db:wipe --force --quiet && gunzip -c "$1" | sql; }

install_backend() {
    git reset -q --hard "$1" && rm -f bootstrap/cache/*.php &&
        composer install --no-dev --optimize-autoloader --no-interaction --no-progress --quiet
}

# The MSYS2 settings stop Git Bash on Windows from turning /screens/ and /api/v1 into Windows paths.
build_screens() {
    git -C "$SCREENS_SOURCE" reset -q --hard "$1" &&
        (cd "$SCREENS_SOURCE" && npm ci --no-audit --no-fund --loglevel=error &&
            MSYS2_ARG_CONV_EXCL='--base=' MSYS2_ENV_CONV_EXCL=VITE_API_BASE_URL VITE_API_BASE_URL=/api/v1 npm run build --silent -- --base=/screens/ --outDir "$APP/public/screens.new" --emptyOutDir --logLevel=warn) &&
        { grep -rqE "[\"'\`]/api/v1[\"'\`]" public/screens.new/assets || { say "The screens were built with a wrong API address"; return 1; }; } &&
        echo "$1" > public/screens.new/version
}

screens_version() { cat public/screens/version 2> /dev/null; }

answer() { curl -sS -m 60 -o /dev/null -w '%{http_code}' "$@" "$URL/api/v1/auth/setup"; }

# Through the real web server, while everybody else still sees the closed page.
# With "as before" it only has to answer what it answered before the release.
check_site() {
    local jar="$TMP/cookies" page file
    sleep "${SETTLE:-3}" # PHP keeps old code in memory for two seconds
    rm -f "$jar"
    curl -sS -m 30 -o /dev/null -c "$jar" "$URL/$SECRET" || return 1
    if [ "${1:-}" = 'as before' ]; then
        [ "$(answer -b "$jar")" = "$ANSWER_BEFORE" ] || { say "The site does not answer as before at $URL"; return 1; }
        return 0
    fi
    curl -sS -m 60 -b "$jar" "$URL/api/v1/auth/setup" | grep -q '"success":true' || { say "The site does not answer properly at $URL"; return 1; }
    for file in .env .git/config storage/logs/laravel.log composer.json ../.env; do
        if [ "$(curl -s -m 30 --path-as-is -b "$jar" -o "$TMP/leak" -w '%{http_code}' "$URL/$file")" = 200 ] && ! grep -q 'id="root"' "$TMP/leak"; then
            say "Anyone can download $URL/$file. Point the web address at the folder public"
            return 1
        fi
    done
    [ -f public/screens/index.html ] || return 0
    page="$(curl -sS -m 30 -b "$jar" "$URL/")" && file="$(grep -o 'src="/screens/assets/[^"]*\.js' <<< "$page" | head -n 1 | cut -c6-)" && [ -n "$file" ] &&
        curl -sS -m 30 -b "$jar" -o /dev/null -w '%{http_code} %{content_type}' "$URL$file" | grep -q '^200 .*javascript' || { say "The screens do not open at $URL"; return 1; }
}

remember() { declare -p OLD OLD_SCREENS ANSWER_BEFORE BACKUP SECRET DB_TOUCHED > "$STATE.part" && mv "$STATE.part" "$STATE"; }

close_site() { php artisan down --render=errors::503 --retry=15 --refresh=15 --secret="$SECRET" --quiet; }

open_site() { rm -f "$STATE" && php artisan up --quiet; } # in this order: while STATE exists, the next run puts the old data back

undo() {
    trap '' HUP INT TERM
    say "Putting the old version back"
    if [ -d public/screens.old ]; then
        rm -rf public/screens && mv public/screens.old public/screens
    elif [ "$(screens_version)" != "$OLD_SCREENS" ]; then
        rm -rf public/screens # there were none before
    fi
    if install_backend "$OLD" && { [ "$DB_TOUCHED" = no ] || restore "$BACKUP"; } && php artisan optimize --quiet && check_site 'as before' && open_site; then
        say "The old version works again, with the data from before. Nothing was published."
    else
        say "THE SITE IS STILL CLOSED. The old version is $OLD, the data is in $BACKUP."
        say "Solve the problem above, then run this script again: it first tries to put the old version back."
    fi
    exit 1
}

main() {
    APP="${APP:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
    cd "$APP" && [ -f artisan ] || stop "$APP is not the backend folder"
    [ -f .env ] || stop "there is no .env. Copy .env.example and fill it in"
    [ -f vendor/autoload.php ] || stop "run first: composer install --no-dev"
    local tool mode=publish restore_from='' line before
    for tool in php git composer curl gzip; do command -v "$tool" > /dev/null || stop "$tool is not installed or not on the PATH"; done
    MYSQL="$(command -v mariadb || command -v mysql)" && DUMP="$(command -v mariadb-dump || command -v mysqldump)" || stop "mysql and mysqldump are not on the PATH"

    LOCK=storage/app/release.lock STATE=storage/app/release-state LOG=storage/app/releases.log
    if ! mkdir "$LOCK" 2> /dev/null; then
        kill -0 "$(cat "$LOCK/pid" 2> /dev/null)" 2> /dev/null && stop "another release is running"
    fi
    echo $$ > "$LOCK/pid"
    TMP="$(mktemp -d)" && chmod 700 "$TMP" || exit 1
    trap 'rm -rf "$TMP" "$LOCK"; [ -f "$STATE" ] || rm -rf public/screens.new' EXIT
    CNF="$TMP/my.cnf"

    BACKUP_DIR="${BACKUP_DIR:-$HOME/restaurantos-backups}"
    (umask 077; mkdir -p "$BACKUP_DIR") && BACKUP_DIR="$(cd "$BACKUP_DIR" && pwd)" || stop "cannot write to $BACKUP_DIR"
    case "$BACKUP_DIR/" in "$APP"/*) stop "BACKUP_DIR must be outside the app, or the backups could be downloaded" ;; esac

    SCREENS_SOURCE="${SCREENS_SOURCE:-$APP/../frontend}"
    [ -f "$SCREENS_SOURCE/package.json" ] && SCREENS_SOURCE="$(cd "$SCREENS_SOURCE" && pwd)" || SCREENS_SOURCE=''
    [ -z "$SCREENS_SOURCE" ] || command -v npm > /dev/null || stop "npm is needed to build the screens"

    line="$(read_settings)" || stop "correct these settings in .env first"
    line="${line//$'\r'/}"; DB="$(sed -n 1p <<< "$line")" URL="$(sed -n 2p <<< "$line")"

    if [ -f "$STATE" ]; then
        [ -f storage/framework/down ] || stop "$STATE is left over but the site is open. Ask for help: putting the old data back would lose new orders"
        say "An earlier release was cut off."
        . "$STATE"
        undo
    fi

    git diff --quiet HEAD -- || stop "files were changed on this server: $(git diff --name-only HEAD | tr '\n' ' ')"
    [ -z "$SCREENS_SOURCE" ] || git -C "$SCREENS_SOURCE" diff --quiet HEAD -- || stop "files were changed in $SCREENS_SOURCE"
    ANSWER_BEFORE="$(answer)" || stop "this server cannot reach $URL. Check APP_URL and the web server"

    OLD="$(git rev-parse HEAD)" OLD_SCREENS="$(screens_version)" NEW='' NEW_SCREENS=''
    if [ "${1:-}" = --back ]; then
        mode=back
        line="$(tail -n 1 "$LOG" 2> /dev/null)" && [ -n "$line" ] || stop "there is no earlier release to return to"
        IFS=$'\t' read -r when _ NEW _ NEW_SCREENS changed restore_from <<< "$line"
        [ "$NEW_SCREENS" != - ] || NEW_SCREENS=''
        if [ "$changed" = no ]; then
            restore_from=''
        elif [ "${2:-}" != --restore-database ]; then
            say "The release of $when changed the database, and the older version may not work with it."
            say "Going back also puts back the data from before that release."
            say "EVERY ORDER, PAYMENT AND CHANGE SINCE $when WOULD BE LOST (a copy is kept in $BACKUP_DIR)."
            stop "to do it anyway: bash deploy/release.sh --back --restore-database"
        else
            [ -f "$restore_from" ] || stop "the backup $restore_from is gone"
        fi
    else
        git fetch -q origin || stop "cannot fetch the new version"
        NEW="$(git rev-parse -q --verify "${1:-origin/main}^{commit}")" || stop "unknown version ${1:-origin/main}"
        if [ -n "$SCREENS_SOURCE" ]; then
            git -C "$SCREENS_SOURCE" fetch -q origin || stop "cannot fetch the new screens"
            NEW_SCREENS="$(git -C "$SCREENS_SOURCE" rev-parse -q --verify "${2:-origin/main}^{commit}")" || stop "unknown version of the screens"
        fi
    fi
    git cat-file -e "$NEW:deploy/release.sh" 2> /dev/null || [ "$mode" = back ] || stop "$NEW is older than this script"

    # Files only on this server that the new version also has would be overwritten without a word.
    while IFS= read -r line; do
        mkdir -p "$BACKUP_DIR/replaced/$(dirname "$line")" && cp -p "$line" "$BACKUP_DIR/replaced/$line" && say "Kept your own $line in $BACKUP_DIR/replaced"
    done < <(comm -12 <(git ls-files --others | sort) <(git ls-tree -r --name-only "$NEW" | sort))

    rm -rf public/screens.new public/screens.old
    if [ -n "$NEW_SCREENS" ]; then
        say "Building the screens"
        build_screens "$NEW_SCREENS" || stop "the screens could not be built. The site was not touched"
    fi

    SECRET="$(php -r 'echo bin2hex(random_bytes(20));')" DB_TOUCHED=no BACKUP=''
    say "Closing the site"
    close_site || { php artisan up --quiet; stop "the site could not be closed. Nothing was changed"; }
    trap 'php artisan up --quiet; stop "interrupted before anything was changed"' HUP INT TERM
    say "Backing up the database"
    back_up || { rm -f "$BACKUP.part"; php artisan up --quiet; stop "the backup failed. Nothing was changed"; }
    before="$(updates)"
    remember || { php artisan up --quiet; stop "cannot write to storage/app. Nothing was changed"; }
    trap 'say "Interrupted"; undo' HUP INT TERM

    say "Installing $NEW"
    install_backend "$NEW" || undo
    if [ "$mode" = publish ] || [ -n "$restore_from" ]; then DB_TOUCHED=yes; remember || undo; fi
    if [ "$mode" = publish ]; then
        say "Updating the database"
        php artisan migrate --force --no-interaction --no-ansi || undo
    elif [ -n "$restore_from" ]; then
        say "Putting back the data of $when"
        restore "$restore_from" || undo
    fi
    if [ -n "$NEW_SCREENS" ]; then
        [ ! -d public/screens ] || mv public/screens public/screens.old || undo
        mv public/screens.new public/screens || undo
    fi
    # The address of uploaded menu photos. An empty folder of that name would be in the way.
    [ -L public/storage ] || { rmdir public/storage 2> /dev/null; php artisan storage:link --quiet; } || say "WARNING: menu photos will not show. Link public/storage to storage/app/public"
    php artisan optimize --quiet || undo
    say "Checking the site while it is still closed"
    check_site || undo

    changed=yes; [ "$(updates)" != "$before" ] || changed=no
    printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$(date '+%Y-%m-%d %H:%M')" "$NEW" "$OLD" "${NEW_SCREENS:--}" "${OLD_SCREENS:--}" "$changed" "$BACKUP" >> "$LOG" || undo
    trap '' HUP INT TERM
    open_site || stop "everything is ready but the site could not be opened. Run: php artisan up"
    rm -rf public/screens.old
    ls -1t "$BACKUP_DIR"/before-release-*.sql.gz | tail -n +11 | while IFS= read -r line; do rm -f "$line"; done # the newest ten stay
    say "Done. The site is open. Database backup: $BACKUP"
}

main "$@"; exit # on one line: git may replace this file while it runs
