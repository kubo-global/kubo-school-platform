#!/usr/bin/env bash
#
# Deploy KUBO on a server (nginx + php-fpm).
#
# Pulls the latest committed code and its prebuilt front-end assets, installs
# PHP dependencies, runs migrations, warms the caches, and reloads php-fpm.
# Front-end assets are built in CI and committed (see
# .github/workflows/build-assets.yml), so this never needs Node on the server.
#
# Run as the app user (e.g. `kubo`) from anywhere:
#
#     ./deploy.sh                     # deploy origin/main
#     ./deploy.sh <branch>            # deploy a specific branch
#     ./deploy.sh <branch> <commit>   # deploy exactly that commit, which must be on the branch
#     ./deploy.sh --back              # only undo an update that stopped halfway, if there is one
#
# `kubo deploy` passes the commit its preview showed, so what goes live is what
# was approved, even if someone merged in between.
#
# An update finishes or goes back. The new code and a copy of the PHP packages are
# made ready while KUBO is open; then KUBO closes, the data is copied, and the
# switch is made. When a step fails, the code, the packages and the data from
# before are put back and KUBO opens again. If that fails too, KUBO stays closed,
# because a half updated KUBO can damage marks. After a power cut KUBO is closed
# as well, and the next run first goes back. Exit code 3: KUBO is still closed.
#
# Pupils and marks are counted before and after the switch, while KUBO is closed.
# An update that loses or changes any of them counts as failed, so it goes back.
#
# It prints one line per step: what changed and how long it took. What the
# commands themselves print goes to storage/logs/deploy.log, and the end of it
# is shown when a step fails.
#
# For the school Pis only, which are plain checkouts. The public demo on Forge
# deploys itself on every push to main (zero-downtime releases under
# releases/<id>, `current` a symlink, one shared storage/); this script assumes a
# single checkout and must not run there. On 2026-09-11 it did: `artisan down`
# wrote the flag into the shared storage, the reset --hard hit one release while
# nginx served another, and no later `artisan up` could find the flag, so the
# demo stayed on "Down for maintenance" after the deploy had long finished.

set -euo pipefail

BRANCH="${1:-main}"
COMMIT="${2:-}"
# What is needed to go back. $SAFE/from is there only during the switch, and
# $SAFE/done from the end of the switch until KUBO is open again.
SAFE=storage/app/deploy
cd "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if [ -t 1 ]; then
    TTY=1
    C_BLUE=$'\033[38;5;67m'; C_DIM=$'\033[38;5;239m'; C_GREY=$'\033[38;5;244m'
    C_RED=$'\033[38;5;167m'; C_BOLD=$'\033[1m'; C_OFF=$'\033[0m'
else
    TTY=0; C_BLUE=; C_DIM=; C_GREY=; C_RED=; C_BOLD=; C_OFF=
fi

LOG=storage/logs/deploy.log
OUT=""
NOTE=""

bar()  { printf '%s│%s\n' "$C_DIM" "$C_OFF"; }
line() { printf '%s│%s  %s\n' "$C_DIM" "$C_OFF" "$*"; }

# step <label> <function>: runs the function with its output in the log, and
# prints one line for it. The function leaves a short result in NOTE.
step() {
    local label="$1" fn="$2" t0=$SECONDS rc=0
    NOTE=""
    [ "$TTY" = 1 ] && printf '%s◇%s  %-14s%s  ...%s' "$C_DIM" "$C_OFF" "$label" "$C_GREY" "$C_OFF"
    printf '\n==> %s\n' "$label" >>"$LOG"
    "$fn" >"$OUT" 2>&1 || rc=$?
    cat "$OUT" >>"$LOG"
    [ "$TTY" = 1 ] && printf '\r\033[K'
    if [ "$rc" -ne 0 ]; then
        printf '%s✗%s  %-14s%s%3ss%s  %sfailed%s\n' "$C_RED" "$C_OFF" "$label" "$C_GREY" $((SECONDS - t0)) "$C_OFF" "$C_RED" "$C_OFF"
        bar
        grep -v '^[[:space:]]*$' "$OUT" | tail -n 20 | sed "s/^/${C_DIM}│${C_OFF}    /"
        bar
        line "Full output: $PWD/$LOG"
        exit "$rc"
    fi
    # The time in a fixed column after the name: a result of any length fits after it.
    printf '%s●%s  %-14s%s%3ss%s  %s\n' "$C_BLUE" "$C_OFF" "$label" "$C_GREY" $((SECONDS - t0)) "$C_OFF" "$NOTE"
}

plural() { [ "$1" = 1 ] && echo "$1 $2" || echo "$1 ${2}s"; }

env_get() { grep "^$1=" .env | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"; }

# db <mysql or mysqldump> [options]: with the credentials in .env. It does not go
# through artisan, which cannot start on a half updated KUBO.
db() {
    local tool="$1" host port socket; shift
    host=$(env_get DB_HOST); port=$(env_get DB_PORT); socket=$(env_get DB_SOCKET)
    MYSQL_PWD=$(env_get DB_PASSWORD) "$tool" -h "${host:-127.0.0.1}" -P "${port:-3306}" ${socket:+--socket="$socket"} \
        -u "$(env_get DB_USERNAME)" "$@" "$(env_get DB_DATABASE)"
}

# Everything that needs time or the network and changes nothing yet.
prepare() {
    git fetch --prune origin || return
    TARGET="origin/$BRANCH"
    if [ -n "$COMMIT" ]; then
        git merge-base --is-ancestor "$COMMIT" "$TARGET" || { echo "$COMMIT is not on $TARGET"; return 1; }
        TARGET="$COMMIT"
    fi
    git rev-parse --verify "$TARGET^{commit}" || return
    rm -rf "$SAFE" && mkdir -p "$SAFE" && chmod 700 "$SAFE" && cp -a vendor "$SAFE/vendor" || return
    NOTE="downloaded"
}

safety_copy() {
    db mysqldump --single-transaction --routines --comments | gzip >"$SAFE/before.sql.gz" || return
    gunzip -c "$SAFE/before.sql.gz" | tail -n 1 | grep -q '^-- Dump completed' || { echo "the copy of the data is not complete"; return 1; }
    counts >"$SAFE/counts.before" || return
    sync   # on the disk before anything changes: the power can go
    git rev-parse HEAD >"$SAFE/from.new" && mv "$SAFE/from.new" "$SAFE/from" && sync || return
    NOTE="$(du -h "$SAFE/before.sql.gz" | cut -f1) of data"
}

# What an update must keep, one line each: a name and a number. KUBO is closed, so
# no one can save anything in between.
counts() {
    db mysql -N -B -e "select 'people', count(*) from users
        union all select 'places in a class', count(*) from enrollments
        union all select 'marks', count(*) from assessment_scores
        union all select 'points in all marks', coalesce(round(sum(score)), 0) from assessment_scores"
}

data_check() {
    counts >"$SAFE/counts.after" || return
    # More rows are fine. The points may differ by one, for how a sum is rounded.
    paste "$SAFE/counts.before" "$SAFE/counts.after" | awk -F'\t' '
        $2 !~ /^[0-9]+$/ || $4 !~ /^[0-9]+$/ { print $1 ": could not be counted"; bad = 1; next }
        $1 ~ /^points/ ? ($4 - $2 > 1 || $2 - $4 > 1) : $4 < $2 { print $1 ": " $2 " before the update, " $4 " after"; bad = 1 }
        END { exit (bad || NR != 4) }' || { echo "This update would damage the data of the school."; return 1; }
    NOTE="$(awk -F'\t' '{ n[$1] = $2 } END { print n["people"] " people, " n["marks"] " marks, all there" }' "$SAFE/counts.after")"
}

code() {
    local old new
    old=$(git rev-parse --short HEAD)
    git reset --hard "$TARGET" || return
    git clean -fd public/build || return   # remove any stale, untracked built assets
    new=$(git rev-parse --short HEAD)
    if [ "$old" = "$new" ]; then
        NOTE="already on $new"
    else
        NOTE="$old to $new, $(plural "$(git rev-list --count --no-merges "$old..$new" 2>/dev/null || echo '?')" commit)"
    fi
}

packages() {
    composer install --no-interaction --prefer-dist --optimize-autoloader --no-dev || return
    local n
    n=$(grep -cE '^  - (Installing|Upgrading|Downgrading|Removing)' "$OUT" || true)
    [ "$n" -gt 0 ] && NOTE="$(plural "$n" package) changed" || NOTE="nothing to install"
}

database() {
    touch "$SAFE/migrating" && sync || return
    php artisan migrate --force || return
    local n
    n=$(grep -c 'DONE' "$OUT" || true)
    [ "$n" -gt 0 ] && NOTE="$(plural "$n" migration) run" || NOTE="nothing new"
}

caches() {
    php artisan optimize:clear || return
    php artisan config:cache || return
    php artisan route:cache || return
    php artisan view:cache || return
    php artisan storage:link || true
    NOTE="rebuilt"
}

services() {
    local ok=() svc
    for svc in $(systemctl list-units --type=service --state=active --no-legend 'php*-fpm.service' 2>/dev/null | awk '{print $1}'); do
        sudo systemctl reload "$svc" && ok+=("${svc%.service}")
    done
    sudo systemctl reload nginx 2>/dev/null && ok+=(nginx)
    case "${#ok[@]}" in
        0) NOTE="nothing to reload" ;;
        1) NOTE="${ok[0]} reloaded" ;;
        *) NOTE="$(IFS=,; echo "${ok[*]:0:${#ok[@]}-1}" | sed 's/,/, /g') and ${ok[${#ok[@]}-1]} reloaded" ;;
    esac
}

# Closed for the switch, with a page that needs no PHP packages. A KUBO too broken
# to close itself is closed by hand.
close_kubo() {
    CLOSED=1
    php artisan down --retry=15 --render=errors::503 || php artisan down --retry=15 || true
    [ -f storage/framework/down ] || echo '{"retry":15,"status":503}' >storage/framework/down
}

open_kubo() {
    php artisan up || rm -f storage/framework/down storage/framework/maintenance.php
}

# Puts the data back as it was. All tables go first: one that the update made
# would stay, and stop the next update with "table already exists".
data_back() {
    local tables i
    for i in $(seq 60); do db mysql -e 'select 1' && break; [ "$i" -lt 60 ] || return 1; sleep 2; done   # after a power cut the database may still be starting
    gunzip -t "$SAFE/before.sql.gz" || return
    tables=$(db mysql -N -e "select concat('drop ', if(table_type = 'VIEW', 'view', 'table'), ' \`', table_name, '\`;') from information_schema.tables where table_schema = database()") || return
    { echo 'set foreign_key_checks = 0;'; printf '%s\n' "$tables"; } | db mysql || return
    gunzip -c "$SAFE/before.sql.gz" | db mysql
}

# Back to the version in $SAFE/from. It can be stopped and run again at any point.
go_back() {
    rm -f .git/index.lock   # left by a power cut; only one deploy runs at a time
    git reset --hard "$(cat "$SAFE/from")" && git clean -fd public/build || return
    if [ -d "$SAFE/vendor" ]; then rm -rf vendor && mv "$SAFE/vendor" vendor || return; fi
    if [ -f "$SAFE/migrating" ]; then data_back || return; fi
    rm -f bootstrap/cache/*.php   # may name packages that are gone again
    php artisan package:discover && caches || return
    sync
    rm -f "$SAFE/from" && rm -rf "$SAFE"
}

# Undoes a half update and says how that went. Fails when KUBO has to stay closed.
undo() {
    printf '\n==> Going back\n' >>"$LOG"
    line "Going back to the version from before the update..."
    if go_back >>"$LOG" 2>&1; then
        line "KUBO is as it was before the update, on $(git rev-parse --short HEAD). No marks are lost."
        return 0
    fi
    line "${C_RED}Going back did not work either. KUBO stays closed, so nothing can be damaged.${C_OFF}"
    line "The data from before the update: $PWD/$SAFE/before.sql.gz"
    line "To try going back again: ./deploy.sh --back"
    line "Full output: $PWD/$LOG"
    return 1
}

# Runs at every end, also when a step fails or the connection drops.
ended() {
    local rc=$?
    trap - EXIT; trap '' HUP INT TERM PIPE; set +e
    if [ -f "$SAFE/from" ]; then
        [ "$rc" -ne 0 ] || rc=1
        [ "$UNDO_FAILED" = 0 ] && undo || rc=3
    elif [ -f "$SAFE/done" ] && [ "$rc" -ne 0 ]; then
        line "The update itself is done, and KUBO opens."
    fi
    [ "$rc" = 3 ] || [ "$CLOSED" = 0 ] || open_kubo >>"$LOG" 2>&1
    [ "$rc" = 3 ] || rm -rf "$SAFE"
    rm -f "$OUT"
    exit "$rc"
}

# The newest change by a person: not a merge, not CI's asset build. A long
# title is cut at a word, with an ellipsis.
last_change() {
    local s
    s=$(git log -1 --no-merges --invert-grep --grep='\[skip ci\]' --format=%s)
    if [ "${#s}" -gt 60 ]; then s="${s:0:59}"; s="${s% *}…"; fi
    printf '%s' "$s"
}

# All in one function, called on the last line: bash reads the whole file before
# running any of it, so the reset below cannot change the script under its feet.
main() {
    [ -f artisan ] || { echo "error: run this from the KUBO app directory (no artisan found)."; exit 1; }

    # A Forge site: releases/<id> with `current` as a symlink beside a shared storage/.
    # The physical path, because `current` is that symlink and `$PWD` would hide it.
    if [[ "$(pwd -P)" == */releases/* ]] || [ -n "${FORGE_SITE_PATH:-}" ]; then
        echo "error: this looks like a Forge site ($(pwd -P))."
        echo "       Forge deploys it on every push to main; do not run deploy.sh here."
        echo "       To redeploy now, use the Deploy button in Forge or push to main."
        exit 1
    fi

    case "$(env_get DB_CONNECTION)" in
        mysql|mariadb) ;;
        *) echo "error: deploy.sh needs DB_CONNECTION=mysql or mariadb in .env, to copy the data first."; exit 1 ;;
    esac
    [ -f vendor/autoload.php ] || [ -f "$SAFE/from" ] || { echo "error: no PHP packages here yet. Run composer install first."; exit 1; }

    mkdir -p storage/logs storage/app
    # One at a time: a second run would take the first for one that stopped halfway.
    exec 9>storage/app/deploy.lock
    flock -n 9 || { echo "error: another deploy is running here."; exit 1; }
    printf 'deploy %s, %s\n' "$BRANCH" "$(date '+%Y-%m-%d %H:%M:%S')" >"$LOG"
    OUT=$(mktemp)

    printf '\n%s◆%s  %sKUBO deploy%s  %s%s, %s%s\n' "$C_BLUE" "$C_OFF" "$C_BOLD" "$C_OFF" "$C_GREY" "$BRANCH" "$PWD" "$C_OFF"
    bar

    CLOSED=0 UNDO_FAILED=0
    trap ended EXIT
    trap 'exit 129' HUP; trap 'exit 130' INT; trap 'exit 143' TERM; trap 'exit 141' PIPE

    if [ -f "$SAFE/from" ]; then
        line "The last update stopped halfway."
        CLOSED=1
        undo || { UNDO_FAILED=1; exit 3; }
        [ "$BRANCH" != --back ] || exit 0
    elif [ -f "$SAFE/done" ]; then
        line "The last update was done, but KUBO was not opened again yet."
        CLOSED=1
        [ "$BRANCH" != --back ] || exit 0
    elif [ "$BRANCH" = --back ]; then
        line "No update stopped halfway. Nothing was changed."
        exit 0
    fi

    step "Download" prepare
    close_kubo >>"$LOG" 2>&1
    step "Safety copy" safety_copy
    step "Code" code
    step "PHP packages" packages
    step "Database" database
    step "Data check" data_check
    step "Caches" caches
    sync
    mv "$SAFE/from" "$SAFE/done"   # from here on there is no way back, and no need for one

    # sudo asks on the terminal itself; say why before it does.
    if ! sudo -n true 2>/dev/null; then
        line "${C_GREY}sudo asks for your password, to reload php-fpm${C_OFF}"
        sudo -v
    fi
    step "Services" services

    open_kubo >>"$LOG" 2>&1
    CLOSED=0
    bar
    printf '%s◆%s  %sLive on %s%s  %s  %s%ss%s\n' "$C_BLUE" "$C_OFF" "$C_BOLD" "$(git rev-parse --short HEAD)" "$C_OFF" \
        "$(last_change)" "$C_GREY" "$SECONDS" "$C_OFF"
}

main "$@"
