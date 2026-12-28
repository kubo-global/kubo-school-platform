# kubo

One command to look after the KUBO school servers from your own computer, over Ziti. It runs on macOS (its built-in bash 3.2) and on Linux.

```
kubo                       in a terminal, a menu: pick a school and what to do
kubo list                  the schools in your list
kubo ping                  every school at once: does its server answer
kubo status <school>       reachable? version against main, settings, classes, pupils, marks
kubo backup <school>       database dump, kept on the server and copied to ~/kubo-backups/<school>/
kubo backups <school>      the dumps on the server; reads only
kubo deploy <school>       preview (commits, new migrations, local changes), ask, back up, deploy.sh, check
kubo settings <school>     the settings, their values and what is allowed
kubo set <school> <key> <value>   preview with a digest, ask, apply that digest, with a receipt
kubo setup <school> <file> set up a fresh install from a school file (see examples/school.json)
kubo photo <school> [<file>|remove]   the school photo on the login page
kubo logo <school> [<file>|remove]    the school crest, on the login page and the reports
kubo structure <school> [<file>]  the shape of the running school as one file; with a file, preview, ask, apply
kubo import <school> <folder>     every "Grade 1A (...).csv" in the folder into its class
kubo import <school> <file> "Grade 1" A   one list into one class
kubo teachers <school> <file>     class teachers from a list (see examples/teachers.csv)
kubo readiness <school>    what the school still lacks before KUBO can do its work there
kubo usage [<school> [<weeks>]]   how much a school uses KUBO, the last 4 weeks (counts only)
kubo clients [<school>]    the computer lab as a map, every client on, off or in trouble (--demo for now)
kubo clients <school> do <action>   update, homepage, browser-reset, restart, shutdown, identify, message
kubo client <school> <n>   one client, all it reports
kubo open <school> <key> <note>   write down something not known yet
kubo confirm <school> <key>       it is settled
kubo support <school>      a sign-in link for KUBO Support, 15 minutes, with the school's web address
kubo support <school> done remove the KUBO Support account again
kubo wifi <school>         the name and password of the Wi-Fi the server makes
kubo ssh <school>          a shell on the server, in the app directory
kubo update                the newest kubo on this computer
kubo completion zsh|bash   completion for your shell
```

## Install

With Ziti installed, on macOS or Linux:

```
curl -fsSL https://raw.githubusercontent.com/kubo-global/kubo-school-platform/main/tools/kubo/install.sh | bash
```

It asks for the school: a short name, the server as `user@host`, and the app directory. To give them without questions, end the line with `| bash -s -- <name> <user@host> <app dir>`. The same line with another school's details adds that school.

- It needs git and ssh, and never uses sudo.
- It keeps a clone of this repo in `~/.local/share/kubo`, links kubo in `~/bin` or `~/.local/bin`, and adds that folder to your PATH if it is not there yet.
- It never overwrites your school list, a local change in the clone, or an ssh key. When you have no key, it asks before it makes one.
- It ends by showing your public key. Send that line to whoever manages the school's server: the installer itself gives no access and connects to no school.
- It is untested on WSL, where the schools' names may not resolve while Ziti runs on Windows.

### By hand

From a checkout of this repo, so a `git pull` also updates kubo:

```
mkdir -p ~/bin ~/.config/kubo
ln -sf "$PWD/tools/kubo/kubo" ~/bin/kubo
cp tools/kubo/examples/schools ~/.config/kubo/schools
```

`~/bin` must be on your PATH; if it is not, add `export PATH="$HOME/bin:$PATH"` to `~/.zshrc` or `~/.bashrc`.

### Update

`kubo update` brings kubo on your own computer to the newest version, whether the installer put it there or you made the clone yourself. It only moves forward on `main`: another branch or a change of your own in the way is left as it is, and kubo says so. When the history on GitHub was rewritten, a copy with nothing of your own in it moves over by itself, and so does the installer's copy when you run the install line again. It never touches a school's server. That is `kubo deploy <school>`.

You do not have to remember it. Once a day kubo looks on GitHub, in the background, whether there is a newer version. When there is, each command ends with a line that says so, and so does the update choice in the menu. It never updates by itself, and with `--json` it says nothing.

### Completion

Tab completes commands, the schools in your list, and what comes after them. Add the line for your shell, after `compinit` in zsh, and open a new terminal:

```
eval "$(kubo completion zsh)"      # in ~/.zshrc
eval "$(kubo completion bash)"     # in ~/.bashrc, on a Mac in ~/.bash_profile
```

In zsh it can also be a file in a folder of your `fpath`, for example `kubo completion zsh > ~/.config/zsh/completions/_kubo`. Write that file again when an update of kubo changes the completion script itself; new commands and schools show up without it.

It reads only the school list on your own computer and never connects to a school.

### The school list

`~/.config/kubo/schools` has one line per school: `<name> <user@host> <app dir> [<web address>]`, with the hostnames your Ziti identity shows. The web address is only for `kubo support`; without one, an ssh host `rpi.<school>.<domain>` gives `https://<school>.<domain>`.

kubo checks the list each time it reads it and warns, with the line number, about a school that is in it twice, a line that misses something, two schools with the same server and app directory, and a server, app directory or web address that cannot be right. It only warns: it never changes your list, and the command goes on. Of a school that is in it twice, only the first line counts. `kubo list --json` gives the same warnings as `problems`.

The school list, school files and class or teacher lists stay on your own machine. They hold hostnames and the names of real people, and this repo is public. `tools/kubo/.gitignore` keeps a `schools` file and a `schools.d/` folder next to kubo out of git.

## How it works

- Ziti must be on (Ziti Desktop Edge on a Mac or Windows, `ziti-edge-tunnel` on Linux), with an identity that has the school's service. kubo retries ssh a few times, because a fresh circuit often refuses the first connection. It never configures Ziti, the servers' ssh or their packages.
- Access is your own ssh key. kubo holds no secrets. The backup reads the database password on the server from the app's `.env` and passes it in `MYSQL_PWD`, never on a command line.
- Nothing changes before someone says yes: you answer `y` (or type the school's name, for a big change), or an agent carries out a preview someone approved (see *For agents*). Every change goes through a KUBO artisan command (`kubo:setting`, `kubo:install`, `kubo:structure`, `kubo:school-photo`, `kubo:school-logo`, `kubo:import`, `kubo:teachers`, `kubo:readiness`) that previews with a digest, applies only that digest and leaves a receipt on the server. kubo itself decides nothing, so the same rules hold from the web pages, a script or kubo. It needs a KUBO version that has those commands, so deploy first.
- [Working safely on a school's server](../../docs/working-safely.md) is one page on what kubo prevents, what you do yourself, and the way back.
- kubo starts by looking only. `kubo may` shows what it may do to each school on this computer, and `kubo may <school> small` or `all` allows more: `small` for the changes that ask for `y`, `all` also for the big ones, `roles` and `kubo ssh`. A preview is always allowed. Only a person at a terminal can allow more. It is kept in `~/.config/kubo/may` and prevents mistakes; it is not a lock.
- A big change asks for the school's name instead of `y`: `deploy`, `setup`, `structure`, `rollover` and `import`. Before it asks, kubo says so when someone at the school saved marks or a register in the last 30 minutes: a deploy takes KUBO down for a moment, and the others change what teachers are looking at. It is a warning, you decide.
- `deploy`, `structure`, `rollover` and `import` make a backup first, on the server and on this computer. If that fails, nothing is changed.
- A setting is a choice (`kubo set riverside term_mark exam`) or a text, such as whom the school calls when a backup is late: `kubo set riverside backup_contact "Alpha, +220 ..."`, and `none` removes it.
- `deploy.sh` runs with a terminal so `sudo` can ask for its password. kubo first puts the newest deploy.sh on the server, so an old one there does not matter. deploy.sh deploys exactly the commit the preview showed, and counts pupils and marks before and after while KUBO is closed: an update that loses any goes back. kubo checks afterwards that the server is on that commit and that the sign-in page opens. It does not start with less than 2 GB free. An update that fails goes back by itself; kubo says so, or says that KUBO is closed when going back failed too. After a power cut, `kubo status` shows an update that stopped halfway, and `kubo deploy` puts it right. The deploy leaves a receipt on the server.

## Is every school up?

`kubo ping` asks every school's server whether it answers, and nothing more, sixteen at a time. It lists every school, ● when it answers and ✕ when it does not, then how many are up. ssh offers no key and no password for this, so nothing asks for a passphrase or a touch: a server that says "Permission denied" has answered. Each school gets a second try after 3 seconds, because a fresh Ziti circuit often refuses the first connection. It exits 0 when every school answers and 4 when one does not; `--json` gives every school's state: `up`, `down`, `noname` when Ziti does not find it, `newkey` when this computer does not know its host key yet (it answered, so it counts as up), `changed` when the host key is another one. In the menu it is the last choice under "Which school?".

## Pupils and teachers

`kubo import` copies the class lists to the server for the run only, in a private folder that is removed afterwards. It never prints a name; previews and receipts are counts and line numbers. Delete the lists from your machine once they are imported.

`kubo pupil` changes where a pupil is during the school year: `move "Grade 3 B"` to another class of the same year, `left` when the pupil left the school, `back` to undo that. Without a change it shows the pupil's class and the classes of that year. It is the same operation as the Class card on a pupil's page, so the office can do it there as well. Give the pupil's id where you have it; a name works too, but it then sits in your shell history. What comes back names the pupil by id only. Marks and attendance belong to the class they were entered in: the preview counts those that stay behind with the old class, and moving back shows them again. A pupil marked as left drops off class lists, the scorebook, report cards and sheets; nothing is deleted.

`kubo teachers` makes an account for each class teacher who has none yet, without a password. Each teacher chooses a six-digit PIN at school with the headmaster, under Users, Set up sign-in.

## The school's photo and crest

The login page shows the school's own photo and crest, and the crest prints on the reports. `kubo photo <school> <file>` and `kubo logo <school> <file>` copy the image to the server, preview it with a digest, and set it with a receipt, the same as Settings, School on the school's own pages. `remove` takes it away, and without a file kubo says what is set now. The photo is cut down to 1600 pixels wide so phones on the school wifi load it quickly. The crest is stored as a PNG of at most 600 pixels, which every report reads. JPG, PNG or WebP. A crest as SVG is refused, because an SVG on the school's own address can carry script.

A school file can name both, by file name, next to it:

```json
"school": { "name": "...", "country": "GM", "photo": "school.jpg", "logo": "crest.png" }
```

`kubo setup` copies them to the server with the school file. The preview names each by file name and sha256, so the one digest covers the images too, and each gets its own receipt.

## The shape of a running school

`kubo structure <school> > riverside.json` writes the school's shape as one file: its grades, subjects, the classes of this school year with their subjects, teachers, principal teacher and subject teachers, the terms with their dates and locks, the periods of the day, the modules, the grade key of the reports, the weights of the assessment types, the staff statuses, the timetable of every class and the expected teaching hours per weekday. Change the file and run `kubo structure <school> riverside.json`. The preview lists every change in words, and only that preview is applied, with one receipt. An agent works the same way: export, change, preview, and wait for a yes.

- A part the file leaves out stays as it is, so a file with only `"modules"` changes only the modules. A part it has is the whole of it: a class missing from `"classes"` is removed.
- Removing is refused wherever it would take something with it: a class with pupils, marks, lesson plans or attendance, a subject with marks, plans or topics, a grade with classes in any year. A period's timetable lessons go with it, and the preview says how many.
- A class is renamed with `"was"`: `{"grade": "Grade 1", "name": "Blue", "was": "A"}` keeps its pupils.
- Teachers are named "First Last". When two staff share a name, the export writes "First Last #12", and the file must too. An archived teacher who is still on a class is always written with the id. A teacher needs an account first (`kubo teachers` or `kubo staff`).
- Terms change their dates and locks here. Which terms there are is the rollover's work (`kubo rollover`).
- Each grade in `"grades"` has a colour, `"pupil_login"` (pupils of that grade sign in themselves) and `"marks"`: `false` for a grade whose marks are kept outside KUBO, often nursery. Readiness then asks no subjects of its classes, `kubo usage` names it apart from the classes that went quiet, and term cards, sheets and books for `all` leave it out (blank books keep it). The same switch is Marks in KUBO under Settings, Grades.
- `"grade_bands"` is the grade key on the reports: each band a label, a min and max score, a remark, and `"grades": null` for every grade or `[1, 3]` for grades 1 to 3 only. Bands a mark could fall into twice are refused, as are grade ranges that overlap. The NAT's pass marks are not part of it.
- `"assessment_types"` sets each type's weight, as a whole percentage, and its highest mark (`null` for none). The weights must add up to 100, because every term total is made from them. Which types there are does not change here.
- `"staff_statuses"` are the statuses of the staff list, with a description. A status is renamed with `"was"`, and the staff on it keep it. Removing a status takes it off the staff who have it, and the preview says how many.
- `"timetable"` holds each class's week: `{"day": "Monday", "period": "Period 1", "subject": "Mathematics", "teacher": "Aji Jabang", "length": 2}`, where length is how many periods in a row. The checks are the timetable screen's: the class's own subjects and teachers, no lesson in a break, and a long lesson only up to the next break and never over another one. A lesson left as it is passes as it is, so an export always reads back. A class renamed in the same file may keep its old name here, and the lessons of a class or period the file removes go with it.
- `"expected_hours"` are the teaching hours expected on each weekday, for the instructional hours record. `null` counts them from the timetable, as when nothing is set. The hours a class actually had stay with its teacher, who records them like attendance.
- Without `--year`, the export is of the year running now. `--year "2027-2028"` exports another, such as the next one after a rollover.

## The staff accounts

`kubo staff <school> > staff.json` writes the staff accounts as one file: for each person the id, name, email, roles, whether the account is archived, whether they may see health records, how they sign in, and the staff list's record (status, PRN, TIN, dates of appointment and confirmation, gender, phone). Change it and run `kubo staff <school> staff.json`. As with the structure, the preview lists every change in words, and only that preview is applied, with one receipt.

- An account is named by its id. A person the file leaves out stays as they are, and so does a field an entry leaves out: `{"staff": [{"id": 12, "archived": true}]}` archives one account and changes nothing else.
- An entry without an id is a new account: `{"first": "Mariama", "last": "Bojang", "roles": ["teacher"]}`. It gets no password anyone knows. The person sets their own PIN at school, on the screen of whoever manages the accounts (Users, Set up sign-in). When someone already has that name, the file says `"new": true` to add a second person.
- Passwords and PINs never pass through the file, the preview or the receipt. A file with one is refused. The PRN, TIN and phone show in the preview only as set, changed or cleared.
- `"remove": true` removes an account only when nothing else in the school names it. An account with classes, marks, lesson plans, attendance or enrolments is archived instead.
- Someone sees health records either through their role (the export says `"role"`; change it in Settings, Permissions) or by name (`true` or `false` here).
- A change that would leave no active headmaster or admin is refused.
- Which classes and subjects someone teaches is in `kubo structure`.


## What each role may do

`kubo roles <school> > roles.json` writes the Permissions tab of Settings as one file. Each role (headmaster, admin, system_admin, teacher, caregiver, assistant_coordinator) comes with its permissions, followed by every permission there is. Change a role's list and run `kubo roles <school> roles.json`.

- **Preview.** The preview names what each role gains and loses, with how many active accounts have that role, so you can see who a change reaches.
- **The file.** A role the file leaves out stays as it is. The pupil role is not in the file, as on the screen. An exception for one person, such as health access for one assistant coordinator, stays with `kubo staff`.

This list is the key to every other permission, so two things are stricter than elsewhere:

- **Approval is always needed.** Applying needs `--approval <ref>`, also from a terminal and also with `--yes`. Without it, `kubo` stops after the preview.
- **Someone at school keeps the key.** A change is refused if nobody with an active account would still hold `manage permissions` afterwards, because then nobody at school could open the tab.
## The end of the school year

`kubo rollover <school> > rollover.json` writes a proposal for the next school year: its name and dates (a year on from this one), its terms, and for every class of this year where its pupils go. Each class moves up one grade, to the class of the same name, or else to the first class of that grade. The last grade leaves the school. Change what does not fit and run `kubo rollover <school> rollover.json`. The preview shows the new year and its terms, the classes it gets, and per class how many pupils move up, repeat or leave. It never shows a name.

```json
"classes": { "Grade 5": "Grade 6", "Grade 6": "leaves" },
"pupils": { "1043": "repeats", "1077": "leaves", "1101": "Grade 3 B" }
```

- `"classes"` names every class of the year that ends. A class is written as its grade and its name, "Grade 1 A", or the grade alone when it has no name. The same class again means its pupils repeat. A class the new year does not have yet is made, without subjects or teachers.
- `"pupils"` holds the exceptions, by pupil id: `"repeats"`, `"leaves"` or another class. A pupil's id is the number in the address of their page (…/students/1043), so the file needs no names. A class that splits in two is written as one class in `"classes"` plus the pupils for the other in `"pupils"`.
- The new year gets the classes of the year that ends, with their subjects (in every term) and their teachers. A teacher whose account is archived is left behind, and the preview names them. The NAT setup carries over too.
- A pupil who leaves is archived, and so keeps their marks and reports. Last year's classes stay as they were.
- When the new year was already made on the rollover screen, its dates and terms stay as they are, and only the classes it lacks are added. A pupil already in one of its classes stays there, so running the same file a second time changes nothing.
- New pupils go in with `kubo import <school> <lists> --year "2027-2028"`. `kubo structure <school> --year "2027-2028"` exports the new year's classes and teachers to change before it starts. A structure file names its year, so changing it needs no `--year`.

## Term cards and report books

`kubo reports <school>` lists the classes of the year with how ready each is for the current term's cards, in counts:

- subjects that lack a mark type, so they drop off the card;
- empty marks, which count as skipped rather than absent;
- subjects with an extra assessment;
- pupils without remarks, on cards that print them.

It names no pupils. The same checks are on the Prepare reports screen, where they can be fixed. Below the list are the commands that make the files, ready to copy:

- `kubo reports <school> overview all` makes the marks overview: per class and subject how many tests and exams there are, how many marks are empty or absent, and how many pupils get a term mark. Give it to the school before the reports are made, so it can compare with its own mark books. It holds counts only, no names and no pupil's marks. It is also on the Prepare reports and By term screens.
- `kubo reports <school> cards "Grade 3 - A" "Term 2"` makes that class's term cards. Leave out the term for the current one.
- `kubo reports <school> cards all` makes the cards of every class, one file per class.
- `kubo reports <school> sheets all` makes term sheets: the term marks of a class on one page, ranked, with the mark per subject, total, average and position. A school with pre-printed report books copies from it, one sheet per class instead of one card per pupil. It is the same sheet as **Term sheet (PDF)** on the By term screen. A pupil with no marks for the term is left off a sheet or a set of cards, and the output says how many, under the school year and term the files are for.
- `kubo reports <school> books all` makes KUBO's report books, with the year per pupil. `blank-books` makes them empty, to fill in by hand.

The files are the same PDFs the report screen downloads. `kubo --year "2025 - 2026" reports <school> sheets all "Term 3"` reaches back to an earlier school year, by its name as KUBO shows it.

They hold pupils' names and marks: personal data of minors. So they come only to the machine that runs `kubo`, in `~/kubo-reports/<school>/<date and time>/` (or `$KUBO_REPORTS_DIR`), readable only by you. They are removed from the server once copied.

The output names classes and counts, never pupils. An agent can make the files and tell you where they are, but it does not open them, and it never sends them anywhere else.

## Kolibri: the curriculum and its content

`kubo curriculum <school>` lists the curricula KUBO brings and how far each is installed. `kubo curriculum <school> gambia-mathematics` previews the install as Settings would run it, in counts: skills and content added, updated or already in place. The install keeps what was added at school. It does put back what was removed from a skill at school, and shows again what was set aside, if the curriculum has it. The preview says how many, so nobody is surprised.

`kubo mapping <school>` shows per subject and grade how many skills have content for pupils. `kubo mapping <school> Mathematics "Grade 1" > maths-1.json` writes the skills of that grade in teaching order, each with its exercises and videos, the same as the mapper screen:

```json
{ "id": 12, "grade": "Grade 1", "name": "Counting to 20", "content": [
  { "node": "708d0550f7cf58b49344fd07f8273952", "kind": "exercise", "title": "Count with small numbers", "shown": true, "note": null }
] }
```

Change the file and run `kubo mapping <school> maths-1.json`. The preview lists every change in words, and only that preview is applied, with one receipt.

- A skill the file leaves out stays as it is. A skill it has gets exactly the content listed. Removing an item from a skill keeps it for the other skills, as the screen does.
- `"shown": false` sets an item aside: it stays against the skill, but pupils do not see it, and `"note"` says why. A note belongs to the item, wherever it is used.
- A new item needs only its Kolibri id. Its title and kind come from the school's own Kolibri, so an id Kolibri does not know is refused. `kubo mapping <school> search fractions` finds exercises and videos with their ids, and changes nothing.
- Name and grade in the file are for reading: a skill is named by its id.

## What a school still lacks

`kubo readiness <school>` lists what KUBO still lacks there: a running school year, a class teacher per class, pupils, subjects, staff who cannot sign in yet, pupils' sex and birth date, and the gaps someone wrote down. `kubo status`, `kubo setup`, `kubo import` and `kubo teachers` end with the same list.

A school file can say what was not known when it was written, in `"unknown"` (see `examples/school.json`). Those stay on the list until `kubo confirm <school> <key>`. For a school that is already set up, `kubo open <school> <key> "what is not known"` writes one down.

## How much a school uses KUBO

`kubo usage <school>` shows, week by week for the last 4 weeks, how many marks were entered, marked absent or changed, how many assessments were made, how many registers taken (one class on one day), and how many lesson plans, remarks and health records were written. Under it comes a line per class: pupils, marks and registers in those weeks with the day of the last one, lesson plans, and the marks still empty in the current term. Classes with nothing in those weeks are named at the end. `kubo usage <school> 8` looks 8 weeks back.

`kubo usage` without a school gives one line per school: marks and registers this week and over the 4 weeks, and the day of the last entry. A school that does not answer is said so, and kubo ends with exit 4.

A grade whose marks are kept outside KUBO (see *The shape of a running school*) shows `-` for marks and is named on its own line, not among the quiet classes.

It reads when records were saved, and changes nothing. KUBO does not record sign-ins, and a mark does not say who entered it, so this is what the school entered and not who visited. It shows counts and class names, never a pupil.

## The computer lab, client by client

Every computer in a school's lab is a client: a KUBO X, the Raspberry Pi on the back of a monitor. Each one checks in with the school's server every 30 seconds and says how it is: on, the version of its software, how long it has been up, its disk and temperature, whether the KUBO page loads, its start page, its board and card. That is all it says. It never says who uses it or what is on its screen.

`kubo clients <school>` draws the lab with every client in its place and how it is: ● on, ○ off (with when it was last seen), ✕ in trouble (the KUBO page does not load, a full disk, too hot), ◌ never seen, and ↑ when an update waits. In a terminal it opens on a screen of its own: the arrow keys, or a client's number typed, pick a client and show what it last reported; enter acts on that client and `A` on every client; `l` and `r` turn the room a quarter left or right; `q` goes back. The room starts turned whichever way fits the window. Leaving prints the map as it was into the terminal. Without a terminal, `--turn left`, `right` or `around` turns the printed map. `kubo clients` without a school gives one line per school. It is also in the menu, as "clients".

`kubo client <school> <number>` shows everything one client reported.

A client's number belongs to its place in the room, not to its hardware: a Pi swapped for another, or a card moved to another Pi, keeps the number of the place. Numbers run from the front, left to right, as seen from the back of the room.

### Acting on the clients

`kubo clients <school> do <action>` acts on every client, `kubo client <school> <number> do <action>` on one. The actions are a fixed list; kubo never sends a client a command line of its own.

- `update`: install the newest KUBO X client software and restart the browser.
- `homepage <address>`: the page the browser opens whenever it starts.
- `browser-reset`: clear the browser (history, cookies, whoever is signed in to a site), keeping the start page.
- `restart`, `shutdown` (it comes back on only with its power button).
- `identify`: the client shows its number large on its screen and blinks its light, for a minute, to find it in the room.
- `message "<text>"`: a line on the screen for a minute, at most 200 characters.

Each action previews first: which clients get it now and which when they next check in, with a digest, and waits for a yes (see *For agents*). The server keeps the task and each client fetches it at its next check-in, so nothing reaches into a client from outside. `update`, `homepage` and `browser-reset` wait up to 7 days for a client that is off. The others reach only the clients that are on: they lapse after 2 minutes, so a restart or a message never arrives the next morning. The digest covers the task and whom it is for, not which clients happen to be on at that moment.

### The room files

kubo draws each lab from a room file: `rooms/<school>.room` next to kubo, or `~/.config/kubo/rooms/<school>.room`, which comes first. The labs of Albreda, Bakoteh and The Swallow come with kubo, and `rooms/theswallow.room` explains the format. A room is drawn as seen from the back, one line per row of tables, the front row first: a client's number per seat, `P` for a projector standing on a table, `.` for a seat's width of floor and `,` for half of one. A blank line is a walkway; lines without one between them are tables standing against each other. `name`, `door` (its wall and where on it, such as `back middle`) and `projector ceiling` complete it. A line kubo cannot read is named with its number.

### Until the clients check in

The KUBO X clients do not check in yet. Until they do, `kubo clients <school>` says so, and `--demo` shows every screen and every action with made-up clients: the same map, details and previews, and an apply that sends nothing and says so. `kubo --demo` opens the menu with them.

The server side is the next step: KUBO keeping each client's last check-in and answering `kubo:clients --lines`, one line per client in the format at the top of the clients section of `kubo`, and a task list the clients fetch from. kubo already reads that, so nothing changes here when it comes.

## Signing in to a school as KUBO Support

`kubo support <school>` makes a hidden "KUBO Support" account on the server, if there is none, and prints a sign-in link for it that works for 15 minutes. The server signs the link with its own key; the web address in front is the school's from your list, so the link opens from your computer over Ziti. Open it as it is printed: a link with anything changed after the address is refused. The account is admin on that school and does not show on the sign-in list.

Before that, kubo shows what access it gives and asks. Every grant leaves a receipt on the server. An agent gets the preview and waits for a yes, and one yes gives one link (see *For agents*).

`kubo support <school> done` removes the account again. When something the account did still points to it (a backup it ran, for example), it is kept but closed: archived, with no roles and a password nobody knows, and no link signs it in any more.

## The Wi-Fi at a school

`kubo wifi <school>` shows the name and password of the Wi-Fi that the school's server makes. It reads them from the server's own hostapd settings, so there is no second copy to keep up to date, and it changes nothing. A server that is offline cannot answer.

It shows a password, so it is for a person at a terminal: with `--json` it refuses. Where a separate router makes the Wi-Fi, it says so.

## For agents

kubo keeps the same contract as the `bextrust` CLI, so an agent, or an app that speaks that contract, can run it and someone can approve each change on their phone.

- `--json` (or `KUBO_JSON=1`) gives one JSON answer on stdout. The lines a person would see go to stderr.
- `kubo commands --json` lists every command, whether it changes something, and how it asks: `digest`, `yes`, `no` or `person`.
- Exit codes: `0` done or fine, `1` failed, `2` usage, `3` waits for a yes, `4` something needs a hand (a school's server that does not answer, Ziti off).
- kubo never asks without a terminal. A change previews and stops with exit 3. The answer holds the preview, its digest and `next`, the exact command to run once someone has said yes.
- `--apply <digest>` carries out exactly that preview. kubo previews again first and refuses (exit 1) if the digest differs, and the server refuses too. `--yes` is for a person who has read the preview.
- `--approval <ref>` puts the approval on the server's receipt, next to who applied it. With Bextrust, that is the ask a key holder said yes to.
- A digest holds on one school's server only. Each preview names the server (`server: rpi-kubo-riverside`), and the digest covers it, so a yes for Riverside is refused on Lakeside.

```
kubo set riverside backup_contact "Alpha, +220 ..." --json
  exit 3: {"digest": "e6f8...", "preview": ["backup_contact: none -> Alpha, +220 ..."], "next": "kubo set riverside backup_contact 'Alpha, +220 ...' --apply e6f8..."}
bextrust ask ...        a key holder says yes to that preview and digest
kubo set riverside backup_contact "Alpha, +220 ..." --apply e6f8... --approval <ask> --json
  exit 0: {"done": true, "digest": "e6f8...", "approval": "<ask>", "lines": ["Applied: ... Receipt 12."]}
```

- Every command that changes something goes by a digest: `set`, `setup`, `import`, `teachers`, `support` and `deploy`. For `import`, the digest covers every class list together. For `support`, one yes gives one link: after it, the next preview has another digest. For `deploy`, it covers the commit the server is on, the commit to deploy and the local changes deploy.sh would discard. deploy.sh then puts exactly that commit live, even if someone merged in between.
- `status` and `backups` answer with their lines, and `settings`, `readiness` and `usage` with their fields.
- `clients <school>` answers with `counts` (clients, on, off, trouble, never, update_waits) and every client with its fields; `client <school> <n>` with one. `demo` is true when they are made up. `clients <school> do <action>` goes by a digest like any change.
- `ssh`, `completion` and the menu are for a person only.
- The answer to `setup` holds the first account's password, once, as a person would see it. `import` previews counts and line numbers, never a pupil's name.
- The ssh login is yours, with your own key. If the key asks for a touch or a passphrase, an agent cannot give it: run one `kubo status <school>` yourself first. The login stays open for 10 minutes.

## The menu

`kubo` without arguments, in a terminal, opens a menu on a screen of its own, the way full-screen programs such as htop do: pick a school and what to do (arrow keys or j/k, enter, ← or esc for one step back, q to leave). The command's output shows at the top, and the menu comes back under it with "leave" ready on enter, so you can check a school and then deploy it without starting again. Everything kubo does for a school is there. The lines stand in four groups: Look, Every day, Set up and Server. What belongs together shares one line that opens a list of its own (people, reports, school, settings, backups, support), with "back" as its last choice. Back is always one step: from a list to the one before it, and from a school to the list of schools. Where a command needs a name, a value or a file, the menu asks for it: tab completes a file name, and an empty line goes back. Under "Which school?" are the things for every school at once, and `kubo update`. Each new answer replaces the last one on that screen. When an answer is longer than the window, its end shows and `r` opens the whole of it (q goes back). `ssh` opens its shell in the terminal itself and returns to the menu afterwards.

"reports" first shows how ready each class is, then asks which files to make and for which class. The structure, staff, roles, content mapping and new school year of a school come as a file in `~/kubo-files/<school>/`, readable only by you; change it and choose "apply a changed file". The staff file holds names: delete it when you are done.

Leaving (with "leave", q or ctrl-c) gives the terminal back as it was, with every answer of the visit printed into it, in order, to scroll back to and copy.

A dot-matrix banner of the KUBO box heads the screen whenever the window is tall enough, turning while you choose and standing still above a command's output while it runs. It scales in as the menu opens. In a shorter window a single line takes its place. Commands with arguments (`kubo status hilltop`) never show the menu or the banner and print as they always did. Without a terminal, or with `KUBO_PLAIN=1`, a bare `kubo` prints the usage. `kubo banner` plays the banner in the terminal itself until a key is pressed.
