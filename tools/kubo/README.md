# kubo

One command to look after the KUBO school servers from your own computer, over Ziti. It runs on macOS (its built-in bash 3.2) and on Linux.

```
kubo                       in a terminal, a menu: pick a school and what to do
kubo list                  the schools in your list
kubo status <school>       reachable? version against main, settings, classes, pupils, marks
kubo backup <school>       database dump, kept on the server and copied to ~/kubo-backups/<school>/
kubo backups <school>      the dumps on the server; reads only
kubo deploy <school>       preview (commits, new migrations, local changes), ask, back up, deploy.sh, check
kubo settings <school>     the settings, their values and what is allowed
kubo set <school> <key> <value>   preview with a digest, ask, apply that digest, with a receipt
kubo setup <school> <file> set up a fresh install from a school file (see examples/school.json)
kubo import <school> <folder>     every "Grade 1A (...).csv" in the folder into its class
kubo import <school> <file> "Grade 1" A   one list into one class
kubo teachers <school> <file>     class teachers from a list (see examples/teachers.csv)
kubo readiness <school>    what the school still lacks before KUBO can do its work there
kubo open <school> <key> <note>   write down something not known yet
kubo confirm <school> <key>       it is settled
kubo support <school>      a sign-in link for KUBO Support, 15 minutes, with the school's web address
kubo support <school> done remove the KUBO Support account again
kubo ssh <school>          a shell on the server, in the app directory
```

## Install

From a checkout of this repo, so a `git pull` also updates kubo:

```
mkdir -p ~/bin ~/.config/kubo
ln -sf "$PWD/tools/kubo/kubo" ~/bin/kubo
cp tools/kubo/examples/schools ~/.config/kubo/schools
```

Then put your schools in `~/.config/kubo/schools`, one line each: `<name> <user@host> <app dir> [<web address>]`, with the hostnames your Ziti identity shows. The web address is only for `kubo support`; without one, an ssh host `rpi.<school>.<domain>` gives `https://<school>.<domain>`. `~/bin` must be on your PATH; if it is not, add `export PATH="$HOME/bin:$PATH"` to `~/.zshrc` or `~/.bashrc`.

The school list, school files and class or teacher lists stay on your own machine. They hold hostnames and the names of real people, and this repo is public. `tools/kubo/.gitignore` keeps a `schools` file and a `schools.d/` folder next to kubo out of git.

## How it works

- Ziti must be on (Ziti Desktop Edge on a Mac or Windows, `ziti-edge-tunnel` on Linux), with an identity that has the school's service. kubo retries ssh a few times, because a fresh circuit often refuses the first connection. It never configures Ziti, the servers' ssh or their packages.
- Access is your own ssh key. kubo holds no secrets. The backup reads the database password on the server from the app's `.env` and passes it in `MYSQL_PWD`, never on a command line.
- Nothing changes before you answer `y`. Every change goes through a KUBO artisan command (`kubo:setting`, `kubo:install`, `kubo:import`, `kubo:teachers`, `kubo:readiness`) that previews with a digest, applies only that digest and leaves a receipt on the server. kubo itself decides nothing, so the same rules hold from the web pages, a script or kubo. It needs a KUBO version that has those commands, so deploy first.
- A setting is a choice (`kubo set albreda term_mark exam`) or a text, such as whom the school calls when a backup is late: `kubo set albreda backup_contact "Alpha, +220 ..."`, and `none` removes it.
- A failed backup stops a deploy. `deploy.sh` runs with a terminal so `sudo` can ask for its password. Afterwards kubo checks that the server is on the commit it previewed.

## Pupils and teachers

`kubo import` copies the class lists to the server for the run only, in a private folder that is removed afterwards. It never prints a name; previews and receipts are counts and line numbers. Delete the lists from your machine once they are imported.

`kubo teachers` makes an account for each class teacher who has none yet, without a password. Each teacher chooses a six-digit PIN at school with the headmaster, under Users, Set up sign-in.

## What a school still lacks

`kubo readiness <school>` lists what KUBO still lacks there: a running school year, a class teacher per class, pupils, subjects, staff who cannot sign in yet, pupils' sex and birth date, and the gaps someone wrote down. `kubo status`, `kubo setup`, `kubo import` and `kubo teachers` end with the same list.

A school file can say what was not known when it was written, in `"unknown"` (see `examples/school.json`). Those stay on the list until `kubo confirm <school> <key>`. For a school that is already set up, `kubo open <school> <key> "what is not known"` writes one down.

## Signing in to a school as KUBO Support

`kubo support <school>` makes a hidden "KUBO Support" account on the server, if there is none, and prints a sign-in link for it that works for 15 minutes. The server signs the link with its own key; the web address in front is the school's from your list, so the link opens from your computer over Ziti. Open it as it is printed: a link with anything changed after the address is refused. The account is admin on that school and does not show on the sign-in list.

`kubo support <school> done` removes the account again. When something the account did still points to it (a backup it ran, for example), it is kept but closed: archived, with no roles and a password nobody knows, and no link signs it in any more.

## The menu

`kubo` without arguments, in a terminal, opens a menu on a screen of its own, the way full-screen programs such as htop do: pick a school and what to do (arrow keys or j/k, enter, q to leave). The command's output shows at the top, and the menu comes back under it with "leave" ready on enter, so you can check a school and then deploy it without starting again. Each new answer replaces the last one on that screen. When an answer is longer than the window, its end shows and `r` opens the whole of it (q goes back). `ssh` opens its shell in the terminal itself and returns to the menu afterwards.

Leaving (with "leave", q or ctrl-c) gives the terminal back as it was, with every answer of the visit printed into it, in order, to scroll back to and copy.

A dot-matrix banner of the KUBO box heads the screen whenever the window is tall enough, turning while you choose and standing still above a command's output while it runs. It scales in as the menu opens. In a shorter window a single line takes its place. Commands with arguments (`kubo status bakoteh`) never show the menu or the banner and print as they always did. Without a terminal, or with `KUBO_PLAIN=1`, a bare `kubo` prints the usage. `kubo banner` plays the banner in the terminal itself until a key is pressed.
