# KUBO operations guide

KUBO runs on a **local server inside the school** (e.g. a Raspberry Pi acting as a Wi-Fi
hotspot), offline. This guide covers provisioning a device, backups and restore, and routine
maintenance. For day-to-day app usage see the in-app help; for development see the
[README](../README.md).

## Provisioning a fresh install

A new device needs the database tables and the role/permission definitions, but **not** the
demo seed data, the setup wizard creates the real school.

```bash
php artisan migrate
php artisan db:seed --class=RolesAndPermissionsSeeder   # roles/permissions only, no school
```

Set these in the production `.env`:

```
APP_ENV=production
APP_DEBUG=false          # also force-disabled in code as a safety net
APP_KEY=base64:...       # php artisan key:generate
DB_DATABASE=...          # plus DB_USERNAME / DB_PASSWORD / DB_HOST or DB_SOCKET
BACKUP_REPORT_TOKEN=...  # only if off-device backup tooling reports status (see below)
```

Then open the app: with no school yet, every URL redirects to **`/install`**, the wizard takes
the school through setup and signs the headmaster in. An instance counts as "set up" once a
`School` exists.

## Backups

A headmaster downloads a full database backup (a gzipped MySQL dump,
`kubo-YYYY-MM-DD-His.sql.gz`) from **Backups** in the admin UI.

- **Keep copies off the device.** Schedule a cron job to copy the latest dump to a USB drive or
  another machine. A backup that only lives on the device it's protecting isn't a backup.
- **Report status to the dashboard.** Point the backup cron at `POST /api/backup/report` so the
  dashboard shows backup health. The endpoint is guarded: the on-device cron uses **loopback**
  (no token needed); off-device tooling must send the `BACKUP_REPORT_TOKEN`
  (`Authorization: Bearer <token>`).

  ```json
  { "method": "scheduled", "destination": "usb", "copy": "offsite", "status": "success", "size_bytes": 12345 }
  ```

  `copy` says which kind of copy it is: `local` for a dump on the device, `offsite` once a copy
  has left it (another machine, a USB drive). Without it a report counts as `local`. The
  headmaster and admins see both on the dashboard and on **Backups**: a warning when there is no
  copy on the device for 2 days, or none away from the school for 7, with the name and phone number
  of whoever looks after the server (set on **Backups**). A download from **Backups** and
  `kubo backup` count as offsite copies.

## Restore

**Destructive — replaces the current data.** Run on the device:

```bash
php artisan kubo:restore /media/usb/kubo-2026-06-25-120000.sql.gz
```

It writes a **safety snapshot** of the current database to `storage/app/pre-restore-*.sql.gz`
first (so the restore is itself reversible), asks for confirmation, then imports the backup.
Before anything else it checks that the backup is whole, and stops when it is not.

| Flag | Effect |
|---|---|
| `--dry-run` | Print the plan, change nothing |
| `--force` | Skip the confirmation prompt (for scripts) |
| `--no-snapshot` | Skip the pre-restore safety snapshot |
| `--incomplete` | Restore a file without the closing line of `mysqldump`: one that was cut short, or made by another program |
| `--connection=` | Target a specific DB connection |

## Servicing access

When you need to sign in to service a school's server, run this **on the machine**
(physically or over SSH):

```bash
php artisan kubo:support               # link valid 15 min
php artisan kubo:support --minutes=60  # longer window
```

It prints a signed sign-in link for a hidden **KUBO Support** account. Open the link in
a browser on the machine or the school's LAN and you are signed in.

- **No standing password.** Nothing sits on the school's login screen; the only way in is
  to run this command on the box. The link is signed with the install's own `APP_KEY` (so
  it works for that deployment only) and it expires.
- **On demand.** The KUBO Support account is created the first time you run the command,
  gets the `system_admin` and `admin` roles, and appears in **Users** so the school can see
  it. Remove it there when you are done, or leave it (there is no way in without a fresh
  signed link).
- **Offline-friendly.** Access is gated by having the machine, so it works on a fully
  offline server with no internet or external service involved.

## Routine maintenance

- **When someone calls.** The page *Backups and server* shows what to ask for first: the server's
  name, the KUBO version, the date and time, since when it is on, free space, and whether Kolibri
  answers. The headmaster and admins can read it out; it holds no pupils and no passwords.
- **Logs.** KUBO writes one file a day to `storage/logs` and keeps the last 14. A `laravel.log`
  without a date is from an older version and can go. Old backups accumulate under `storage/app/`,
  prune them.
- **Disk space.** Below 2 GB free, the dashboard says that the server is almost full. A full disk
  takes down MySQL and the backup job.
- **Time.** Keep the device clock correct (term/NAT logic is date-driven); use an RTC module or
  NTP when the device occasionally sees the internet.

## End-of-term analysis for every class

When the head teacher asks for "the results analysed by class", one command prints the
full-term result analysis and histogram of every class as PDFs (the same figures as
Results / By term, on the combined term marks: tests 25% + exam 75%):

```bash
php artisan results:analysis --term="Term 3"                 # current school year, every class
php artisan results:analysis --year="2025 - 2026" --term="Term 3" --class="Grade 4" --class="Grade 5"
php artisan results:analysis --term="Term 3" --out=/media/usb/analysis --no-histogram
```

Without `--term` it takes the term we are in today (else the year's last); without `--out`
the PDFs land in `storage/app/analysis/<year>/<term>/`, two per class. A class with no
marks in that term is listed and skipped, not printed empty.

## Agents through a Bextrust gate

KUBO speaks the Bextrust Action Protocol (`bextrust/0`), so an agent can ask for an act and a
person approves exactly what it does before it happens. One entry point, JSON in and out:

```bash
php artisan bextrust describe                    # the operations: kubo.class_list, kubo.class_import
php artisan bextrust preview < request.json      # what an act would do, with its digest; writes nothing
php artisan bextrust apply   < request.json      # that exact effect, once, with the approval
php artisan bextrust state                       # a fingerprint of what the operations can change
```

A class list for `kubo.class_import` goes in `storage/app/class-lists/` first; the input names
the file, the grade and the class. Like `kubo:import`, the effect and the receipt carry counts,
line numbers and genders, never a pupil's name: names and birth dates are declared as held back
(`withholds`), and the list's digest binds them, so a changed list is refused at apply. The receipt keeps who approved and which agent asked.

To check it, on a test database only (the check applies its examples):

```bash
php artisan migrate:fresh --seed --seeder=BextrustTestInstanceSeeder
bextrust protocol verify --writes -- php artisan bextrust
```

## Updating a deployed server

```bash
./deploy.sh          # as the app user, in the app directory
./deploy.sh --back   # only undo an update that stopped halfway
```

An update finishes or goes back:

1. While KUBO is open, it downloads the new version and copies the PHP packages.
2. KUBO closes and shows that it is being updated. The data is copied.
3. The code, the packages and the database are updated.
4. People, places in a class, marks and points are counted again. If any are gone or changed,
   the update counts as failed. Otherwise KUBO opens.

| What happens | What you get |
|---|---|
| A step fails, or your connection drops | Code, packages and data are as before the update, and KUBO is open. Exit code 1 or higher, but not 3. |
| Going back fails too | KUBO stays closed, because a half updated KUBO can damage marks. Exit code 3. The data from before is in `storage/app/deploy/before.sql.gz`. |
| The power goes during the update | KUBO is closed. Run `./deploy.sh` again, or `./deploy.sh --back`. `kubo status` shows it too. |

To go back without anyone there after a power cut, add this to the crontab of the app user:

```
@reboot cd /path/to/kubo && ./deploy.sh --back
```

It needs about as much free space as the `vendor` folder and one backup. This copy is only
for the update itself and is removed afterwards, so still make a backup **before** updating.
`kubo deploy` does that for you.

From your own computer, `kubo deploy <school>` is the whole update. It checks the free space,
makes the backup, puts the newest `deploy.sh` on the server first (an older one may not go back
when an update fails), runs it, and opens the sign-in page to see that KUBO answers.

### Rehearsing an update

A pull request that touches the database or the update itself is tried on MariaDB by the
"Update rehearsal" check: an older KUBO with the invented demo school is updated with
`deploy.sh`, and every mark, total and position has to be the same afterwards. A backup and a
restore are tried too. To run it on your own computer, with a MariaDB that holds nothing you need:

```bash
DB_PORT=3306 DB_USERNAME=root DB_PASSWORD=... tests/UpdateRehearsal/run.sh origin/main
```

When a migration is meant to remove rows, name the table in `tests/UpdateRehearsal/compare.php`.
