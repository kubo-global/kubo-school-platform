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
#
# `kubo deploy` passes the commit its preview showed, so what goes live is what
# was approved, even if someone merged in between.
#
# The script is safe to re-run and always brings the site back up, even on error.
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
        line "The site is brought back up."
        exit "$rc"
    fi
    # The time in a fixed column after the name: a result of any length fits after it.
    printf '%s●%s  %-14s%s%3ss%s  %s\n' "$C_BLUE" "$C_OFF" "$label" "$C_GREY" $((SECONDS - t0)) "$C_OFF" "$NOTE"
}

plural() { [ "$1" = 1 ] && echo "$1 $2" || echo "$1 ${2}s"; }

code() {
    local old new
    old=$(git rev-parse --short HEAD)
    git fetch --prune origin || return
    if [ -n "$COMMIT" ]; then
        git merge-base --is-ancestor "$COMMIT" "origin/$BRANCH" || { echo "$COMMIT is not on origin/$BRANCH"; return 1; }
        git reset --hard "$COMMIT" || return
    else
        git reset --hard "origin/$BRANCH" || return
    fi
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

    mkdir -p storage/logs
    printf 'deploy %s, %s\n' "$BRANCH" "$(date '+%Y-%m-%d %H:%M:%S')" >"$LOG"
    OUT=$(mktemp)

    printf '\n%s◆%s  %sKUBO deploy%s  %s%s, %s%s\n' "$C_BLUE" "$C_OFF" "$C_BOLD" "$C_OFF" "$C_GREY" "$BRANCH" "$PWD" "$C_OFF"
    bar

    # Maintenance mode for the switch; always lift it again, even if a step fails.
    php artisan down --retry=15 >>"$LOG" 2>&1 || true
    trap 'php artisan up >/dev/null 2>&1 || true; rm -f "$OUT"' EXIT

    step "Code" code
    step "PHP packages" packages
    step "Database" database
    step "Caches" caches

    # sudo asks on the terminal itself; say why before it does.
    if ! sudo -n true 2>/dev/null; then
        line "${C_GREY}sudo asks for your password, to reload php-fpm${C_OFF}"
        sudo -v
    fi
    step "Services" services

    php artisan up >>"$LOG" 2>&1 || true
    bar
    printf '%s◆%s  %sLive on %s%s  %s  %s%ss%s\n' "$C_BLUE" "$C_OFF" "$C_BOLD" "$(git rev-parse --short HEAD)" "$C_OFF" \
        "$(last_change)" "$C_GREY" "$SECONDS" "$C_OFF"
}

main "$@"
