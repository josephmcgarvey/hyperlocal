#!/bin/zsh
#
# Hyperlocal setup for a Mac, from nothing to a registration code.
#
# Served by the control plane, which substitutes its own URL below. Run it from
# your own account, without sudo; it asks for your password when it needs it:
#
#   curl -fsSL https://hyperlocal.joemcgarvey.com/install/mac | zsh
#
# It installs Homebrew if it is missing, puts Homebrew on your PATH, then runs
# the agent installer, which installs WireGuard and prints the code to enter
# in the panel. Options after `-s --` go to the agent installer, for example:
#
#   curl -fsSL https://hyperlocal.joemcgarvey.com/install/mac | zsh -s -- --token hl_…

# Everything is inside main, called on the last line. zsh reads a piped script
# as it runs, so a command that read stdin could otherwise eat the rest of it,
# and a download cut short could run half a script.
main() {
    emulate -L zsh
    setopt err_exit pipe_fail no_unset

    local server="__SERVER_URL__"

    say()  { print -r -- "==> $*"; }
    die()  { print -r -- "error: $*" >&2; exit 1; }

    [[ "$(uname -s)" == Darwin ]] || die "this script is for macOS; on Linux run: curl -fsSL $server/install | sudo sh"
    (( EUID != 0 )) || die "run this without sudo: Homebrew refuses to install as root. It asks for your password when it needs it."

    # One password prompt, kept fresh in the background. The Homebrew install
    # can take longer than sudo's five-minute window while it downloads the
    # Xcode Command Line Tools, and in non-interactive mode it cannot prompt.
    say "Your Mac password is needed to install system software"
    sudo -v </dev/tty || die "could not get administrator rights; this account must be an administrator"
    ( while kill -0 $$ 2>/dev/null; do sudo -n true 2>/dev/null; sleep 50; done ) &
    local keepalive=$!
    trap "kill $keepalive 2>/dev/null" EXIT

    # 1. Homebrew --------------------------------------------------------------
    local brew="" candidate
    for candidate in /opt/homebrew/bin/brew /usr/local/bin/brew; do
        [[ -x "$candidate" ]] && { brew="$candidate"; break; }
    done

    if [[ -z "$brew" ]]; then
        say "Installing Homebrew (this can take several minutes)"
        NONINTERACTIVE=1 /bin/bash -c "$(curl -fsSL https://raw.githubusercontent.com/Homebrew/install/HEAD/install.sh)" </dev/null

        for candidate in /opt/homebrew/bin/brew /usr/local/bin/brew; do
            [[ -x "$candidate" ]] && { brew="$candidate"; break; }
        done
        [[ -n "$brew" ]] || die "Homebrew did not install. Install it from https://brew.sh and run this again."
    else
        say "Homebrew is already installed at $brew"
    fi

    # 2. PATH ------------------------------------------------------------------
    # For this script, and for every new Terminal window from now on.
    eval "$("$brew" shellenv)"

    local line="eval \"\$($brew shellenv)\""
    if ! grep -qsF "$line" ~/.zprofile; then
        say "Adding Homebrew to your PATH in ~/.zprofile"
        print -r -- "$line" >> ~/.zprofile
    fi

    # 3. Hyperlocal ------------------------------------------------------------
    # The agent installer installs WireGuard, the agent and its service, then
    # prints the registration code and waits until it is entered in the panel.
    say "Installing the Hyperlocal agent"
    local installer
    installer="$(curl -fsSL "$server/install")" || die "could not download the agent installer from $server/install"
    print -r -- "$installer" | sudo sh -s -- "$@"

    print
    say "Done. Open a new Terminal window to use brew and wg."
}

main "$@"
