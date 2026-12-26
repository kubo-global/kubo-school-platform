#!/bin/bash
#
# Installs kubo, or updates it, on macOS or Linux:
#
#   curl -fsSL https://raw.githubusercontent.com/kubo-global/kubo-school-platform/main/tools/kubo/install.sh | bash
#
# It asks for the school. To give it without questions, end the line with
#
#   | bash -s -- <name> <user@host> <app dir>
#
# It writes only in your home folder and never uses sudo:
#   ~/.local/share/kubo            a clone of the repo, which holds kubo
#   ~/bin or ~/.local/bin          a link to kubo, plus a PATH line in your shell file if it needs one
#   ~/.config/kubo/schools         one line for the school
#   ~/.ssh/id_ed25519              an ssh key, only if you have none and say yes
# Running it again updates kubo and leaves the rest as it is. It connects to
# GitHub only, never to a school.
#
# Runs on macOS's /bin/bash 3.2. Everything is in functions and main is called on
# the last line, so a download that was cut off runs nothing.

set -eu

REPO="https://github.com/kubo-global/kubo-school-platform.git"
CLONE="$HOME/.local/share/kubo"
SCHOOLS="$HOME/.config/kubo/schools"

NAME_OK='^[A-Za-z0-9][A-Za-z0-9-]*$'
TARGET_OK='^[A-Za-z0-9_][A-Za-z0-9._-]*@[A-Za-z0-9][A-Za-z0-9.-]*$'
APP_OK='^/[A-Za-z0-9._/-]+$'

say()  { printf '%s\n' "$*"; }
stop() { printf 'kubo install: %s\n' "$*" >&2; exit 1; }

# Under curl | bash, stdin is this script: questions go to the terminal itself.
has_terminal() { (exec </dev/tty) 2>/dev/null; }

check_computer() {
    [ -z "${SUDO_USER:-}" ] || stop "run it without sudo, as yourself."
    case "$(uname -s)" in
        Darwin) ;;
        Linux)
            if grep -qi microsoft /proc/version 2>/dev/null; then
                say "Note: kubo is untested on WSL. The names of the schools may not resolve here"
                say "while Ziti runs on Windows."
            fi ;;
        *) stop "kubo runs on macOS and Linux, not on $(uname -s)." ;;
    esac
    # Run git, not just look for it: a Mac without the developer tools has a git that only offers them.
    git --version >/dev/null 2>&1 || stop "git is missing. On a Mac: xcode-select --install. On Linux: install the package git."
    command -v ssh >/dev/null && command -v ssh-keygen >/dev/null || stop "ssh is missing. Install the OpenSSH client."
}

school_names() {
    if [ -f "$SCHOOLS" ]; then sed -e 's/#.*//' "$SCHOOLS" | awk 'NF >= 3 { print $1 }'; fi
}

# ask <question> <pattern> [<default>]: asks until the answer fits; it is in ANSWER.
ask() {
    while :; do
        printf '%s ' "$1" >/dev/tty
        read -r ANSWER </dev/tty || stop "no answer. Run this again when you are ready."
        ANSWER="${ANSWER:-${3:-}}"
        if [[ "$ANSWER" =~ $2 ]]; then return; fi
        printf '  That does not look right, try again.\n' >/dev/tty
    done
}

# Sets NAME, TARGET and APP, from the arguments or by asking. NAME stays empty
# when there are no arguments and the list already has a school.
choose_school() {
    NAME=""; TARGET=""; APP=""
    if [ "$#" -eq 3 ]; then
        NAME="$1"; TARGET="$2"; APP="$3"
        [[ "$NAME" =~ $NAME_OK ]] || stop "the school's name can only have letters, digits and dashes: $NAME"
        [[ "$TARGET" =~ $TARGET_OK ]] || stop "the server must look like user@host: $TARGET"
        [[ "$APP" =~ $APP_OK ]] || stop "the app directory must be a full path, such as /var/www/kubo-app: $APP"
    elif [ "$#" -ne 0 ]; then
        stop "give all three, or none: <name> <user@host> <app dir>"
    elif [ -z "$(school_names)" ]; then
        has_terminal || stop "no terminal to ask for the school. End the line with: | bash -s -- <name> <user@host> <app dir>"
        say "Which school? Whoever manages the server can tell you these three."
        ask "Short name, such as myschool:" "$NAME_OK"; NAME="$ANSWER"
        ask "Server, as user@host:" "$TARGET_OK"; TARGET="$ANSWER"
        ask "App directory [/var/www/kubo-app]:" "$APP_OK" /var/www/kubo-app; APP="$ANSWER"
    fi
}

# Sets BIN: where kubo is linked already, else a folder that is on the PATH, else ~/.local/bin.
choose_bin() {
    local d
    BIN=""
    for d in "$HOME/bin" "$HOME/.local/bin"; do
        if [ "$(readlink "$d/kubo" || true)" = "$CLONE/tools/kubo/kubo" ]; then BIN="$d"; return; fi
        case ":$PATH:" in *":$d:"*) BIN="${BIN:-$d}" ;; esac
    done
    BIN="${BIN:-$HOME/.local/bin}"
    d="$(command -v kubo || true)"
    if [ -z "$d" ] && { [ -e "$BIN/kubo" ] || [ -L "$BIN/kubo" ]; }; then d="$BIN/kubo"; fi
    [ -z "$d" ] || stop "there is another kubo at $d. Remove it first if you want this one. Nothing was changed."
}

# The history on GitHub was rewritten, so a clone from before cannot move forward on it.
# (kubo update does the same.) Moves this one over when nothing in it can be yours: no change, no new file, and a last
# commit that GitHub itself made, which only comes from there. Fails on anything else.
follow_new_history() {   # <clone>, after a fetch
    [ -z "$(git -C "$1" status --porcelain)" ] || return 1
    case "$(git -C "$1" log -1 --format='%cn <%ce>')" in
        "GitHub <noreply@github.com>"|"github-actions[bot] <"*) ;;
        *) return 1 ;;
    esac
    git -C "$1" reset -q --keep FETCH_HEAD >/dev/null 2>&1
}

get_kubo() {
    if [ ! -e "$CLONE" ]; then
        say "Downloading kubo to $CLONE"
        mkdir -p "$(dirname "$CLONE")"
        git clone -q --depth 1 --branch main "$REPO" "$CLONE" || stop "the download failed. Check the internet connection and run this again."
        return
    fi
    [ "$(git -C "$CLONE" config remote.origin.url 2>/dev/null || true)" = "$REPO" ] \
        || stop "$CLONE exists, but is not a clone of $REPO. Move it away and run this again."
    # Forward: git itself refuses when that would touch a local change.
    if [ "$(git -C "$CLONE" symbolic-ref -q --short HEAD || true)" != main ]; then
        say "Not updated: $CLONE is not on the branch main. Left as it is."
    elif ! git -C "$CLONE" fetch -q origin main; then
        say "Not updated: GitHub cannot be reached. The kubo you have still works."
    elif git -C "$CLONE" merge -q --ff-only FETCH_HEAD >/dev/null 2>&1; then
        say "kubo is up to date."
    elif git -C "$CLONE" merge-base HEAD FETCH_HEAD >/dev/null 2>&1; then
        say "Not updated: $CLONE has local changes in the way. Left as it is."
    elif follow_new_history "$CLONE"; then
        say "KUBO's history on GitHub was rewritten. This copy now follows the new one, and kubo is up to date."
    else
        say "Not updated: KUBO's history on GitHub was rewritten, and $CLONE may hold work of your own."
        say "Left as it is. Never push from it: it would bring the old history back."
    fi
}

link_kubo() {
    local file line
    mkdir -p "$BIN"
    [ -L "$BIN/kubo" ] || ln -s "$CLONE/tools/kubo/kubo" "$BIN/kubo"
    NEW_TERMINAL=""
    case ":$PATH:" in *":$BIN:"*) return ;; esac

    NEW_TERMINAL=1
    line="export PATH=\"\$HOME${BIN#"$HOME"}:\$PATH\""
    case "${SHELL:-}" in
        */zsh) file="${ZDOTDIR:-$HOME}/.zshrc" ;;
        */bash)
            file="$HOME/.bashrc"
            # A Mac's terminal opens login shells, which read only the first of these that exists.
            if [ "$(uname -s)" = Darwin ]; then
                for file in "$HOME/.bash_profile" "$HOME/.bash_login" "$HOME/.profile" ""; do
                    if [ -f "$file" ]; then break; fi
                done
                file="${file:-$HOME/.bash_profile}"
            fi ;;
        *) say "Put $BIN on your PATH: this installer only knows how for zsh and bash."; return ;;
    esac
    if ! grep -qxF "$line" "$file" 2>/dev/null; then
        printf '\n# Added by the kubo installer\n%s\n' "$line" >>"$file"
        say "Added $BIN to your PATH in $file"
    fi
}

add_school() {
    [ -n "$NAME" ] || return 0
    if school_names | grep -qxF "$NAME"; then
        say "$NAME is already in $SCHOOLS. Left as it is."
        return
    fi
    mkdir -p "$(dirname "$SCHOOLS")"
    # A last line without a newline would run into the new one.
    if [ -s "$SCHOOLS" ] && [ -n "$(tail -c 1 "$SCHOOLS")" ]; then printf '\n' >>"$SCHOOLS"; fi
    printf '%s %s %s\n' "$NAME" "$TARGET" "$APP" >>"$SCHOOLS"
    say "Added $NAME to $SCHOOLS"
}

# Sets PUBLIC to the public half of the key ssh will offer. Offers to make a key only
# when there is none; PUBLIC stays empty when the answer is no.
find_key() {
    local key
    for key in id_ed25519 id_ed25519_sk id_ecdsa id_ecdsa_sk id_rsa; do
        key="$HOME/.ssh/$key"
        if [ -f "$key.pub" ]; then PUBLIC="$(cat "$key.pub")"; return; fi
        if [ -f "$key" ]; then PUBLIC="(to see it, run: ssh-keygen -y -f $key)"; return; fi
    done
    if PUBLIC="$(ssh-add -L 2>/dev/null)"; then PUBLIC="${PUBLIC%%$'\n'*}"; return; fi

    key="$HOME/.ssh/id_ed25519"
    if has_terminal; then
        say "You have no ssh key yet. kubo needs one to reach a school's server."
        ask "Create a new ssh key? [Y/n]" '^([Yy]|[Yy]es|[Nn]|[Nn]o)$' y
        case "$ANSWER" in [Nn]*) PUBLIC=""; return ;; esac
    fi
    mkdir -p "$HOME/.ssh"; chmod 700 "$HOME/.ssh"
    if has_terminal; then
        say "Choose a passphrase that protects the key on this computer."
        ssh-keygen -q -t ed25519 -f "$key" </dev/tty || stop "no ssh key was made. Run this again."
    else
        ssh-keygen -q -t ed25519 -N "" -f "$key" </dev/null || stop "no ssh key was made."
        say "Made an ssh key without a passphrase. To set one: ssh-keygen -p -f $key"
    fi
    PUBLIC="$(cat "$key.pub")"
}

main() {
    export LC_ALL=C GIT_TERMINAL_PROMPT=0
    check_computer
    # Everything that can be refused comes before the first change.
    choose_bin
    choose_school "$@"
    get_kubo
    link_kubo
    add_school
    find_key

    say ""
    if [ -n "$PUBLIC" ]; then
        say "kubo is installed. Your public ssh key:"
        say ""
        say "$PUBLIC"
        say ""
        say "Next:"
        say "  1. Send that line to whoever manages the school's server, who gives it access."
    else
        say "kubo is installed, without an ssh key."
        say ""
        say "Next:"
        say "  1. Make an ssh key, or run this again to have one made. Send its public line to"
        say "     whoever manages the school's server, who gives it access."
    fi
    say "  2. Turn Ziti on."
    [ -z "$NEW_TERMINAL" ] || say "     Open a new terminal, so it finds kubo."
    say "  3. kubo ping                  does the server answer"
    say "  4. kubo reports ${NAME:-$(school_names | head -n 1)}   once your key has access"
}

main "$@"
