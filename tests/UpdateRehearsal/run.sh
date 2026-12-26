#!/usr/bin/env bash
#
# Rehearse an update on the database schools use: install an older KUBO on
# MariaDB, fill it with the invented demo school, run the real deploy.sh to the
# commit checked out here, and compare. Then a backup, damage, and a restore.
#
#     DB_HOST=127.0.0.1 DB_PORT=3306 DB_USERNAME=root DB_PASSWORD=... \
#         tests/UpdateRehearsal/run.sh <commit to start from>
#
# It EMPTIES the databases kubo_rehearsal and kubo_rehearsal_new on that
# server and touches no other. Never point it at a school. kubo-kolibri has to be
# next to this checkout, as for composer install. Only committed changes count.

set -euo pipefail

FROM="${1:?which commit to start from?}"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
export MYSQL_PWD="${DB_PASSWORD:-}"
DB_HOST="${DB_HOST:-127.0.0.1}" DB_PORT="${DB_PORT:-3306}" DB_USERNAME="${DB_USERNAME:-root}"
export DB_DATABASE=kubo_rehearsal
unset DB_CONNECTION APP_ENV   # as on a server: only .env says so

say() { printf '\n== %s  (%ss)\n' "$*" "$SECONDS"; }
sql() { mysql -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USERNAME" "$@"; }
snapshot() { php "$HERE/snapshot.php" "$W/kubo" >"$W/$1.json"; }
compare() { php "$HERE/compare.php" "$W/$1.json" "$W/$2.json"; }
# One line per table that changes with any value in it.
checksums() {
    sql "$DB_DATABASE" -N -e "select concat('checksum table \`', table_name, '\`;') from information_schema.tables
        where table_schema = database() order by table_name" | sql "$DB_DATABASE" -N
}

W="$(mktemp -d)"
trap 'rm -rf "${W:?}"' EXIT

say "An older KUBO, $(git -C "$REPO" log -1 --format='%h of %cs' "$FROM"), with the demo school"
for db in kubo_rehearsal kubo_rehearsal_new; do
    sql -e "drop database if exists $db; create database $db character set utf8mb4 collate utf8mb4_unicode_ci"
done
git init -q --bare "$W/origin.git"
git -C "$REPO" push -q "$W/origin.git" "$FROM^{commit}:refs/heads/main"
git clone -q -b main "$W/origin.git" "$W/kubo"
ln -s "$(cd "$REPO/../kubo-kolibri" && pwd -P)" "$W/kubo-kolibri"
cd "$W/kubo"
sed '/^DB_/d; /^APP_ENV=/d; /^APP_DEBUG=/d; /^KOLIBRI_URL=/d' .env.example >.env
cat >>.env <<ENV

APP_ENV=production
APP_DEBUG=false
KOLIBRI_URL=
DB_CONNECTION=mysql
DB_HOST=$DB_HOST
DB_PORT=$DB_PORT
DB_DATABASE=$DB_DATABASE
DB_USERNAME=$DB_USERNAME
DB_PASSWORD="${DB_PASSWORD:-}"
ENV
composer install --no-interaction --prefer-dist --quiet
php artisan key:generate --force --quiet
php artisan migrate --seed --force --quiet
snapshot before

say "The update, with deploy.sh"
git -C "$REPO" push -q "$W/origin.git" HEAD:refs/heads/main
mkdir "$W/bin" && printf '#!/bin/sh\nexit 0\n' >"$W/bin/sudo" && chmod +x "$W/bin/sudo"   # no services to reload here
PATH="$W/bin:$PATH" ./deploy.sh
[ "$(git rev-parse HEAD)" = "$(git -C "$REPO" rev-parse HEAD)" ] || { echo "deploy.sh did not go to this commit"; exit 1; }
snapshot after
compare before after

say "Backup, damage, restore"
mysqldump --single-transaction --comments -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USERNAME" "$DB_DATABASE" | gzip >"$W/backup.sql.gz"
checksums >"$W/after.sums"
sql "$DB_DATABASE" -e 'set foreign_key_checks = 0; delete from assessment_scores; drop table enrollments'
php artisan kubo:restore "$W/backup.sql.gz" --force --no-snapshot
checksums >"$W/restored.sums"
diff "$W/after.sums" "$W/restored.sums" || { echo "these tables differ after the restore"; exit 1; }
echo "the same: every value in $(wc -l <"$W/after.sums") tables"

say "A new school on this version"
php artisan config:clear --quiet
DB_DATABASE=kubo_rehearsal_new php artisan migrate --force --quiet
echo "every migration runs on an empty database"
