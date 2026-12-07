#!/usr/bin/env bash
# On a plain Linux host the web server runs as its own user (nginx) and reaches the application
# account's files only through ACLs. An atomic activation renames a freshly uploaded release into
# the stable path, and OHIF publication writes new files into the shared tree; neither carries those
# ACLs, so the web server cannot stat public/index.php or a static asset until they are granted.
#
# Grants the web server traversal of the stable directory and read access to public/ and to the
# public trees its symlinks reach (managed shared public assets and Laravel's public disk), and
# nothing else: a public symlink to anywhere else, such as private storage, is refused.
#
# Runs as an atomic `post-activate-script` (<stable-path> <php> <candidate-path>), standalone over
# SSH with the same arguments after OHIF publication, or prepended to another hook taking the same
# arguments. Prepended, it must neither exit on success nor leave names or traps behind, so the
# work runs in a subshell function.
set -euo pipefail
phr_grant_web_server_read() (
    [[ $# -eq 3 ]] || exit 2
    local stable=$1 php=$2 root shared links target parent tree
    local -a trees
    [[ $stable =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ && $stable != *..* ]] || exit 2
    [[ $php = /* && -x $php ]] || exit 1
    root="$HOME/$stable"
    shared="$HOME/.deployments/$stable/shared"
    [[ -d $root && ! -L $root && -d "$root/public" && ! -L "$root/public" ]] || exit 1
    setfacl -m u:nginx:--x "$root"
    trees=("$root/public")
    links=$(mktemp)
    trap 'rm -f -- "$links"' EXIT
    find "$root/public" -type l -print0 > "$links"
    while IFS= read -r -d '' link; do
        target=$(readlink -f "$link")
        case "$target/" in
            "$root/public/"* | "$shared/public/"* | "$shared/storage/app/public/") ;;
            *) echo 'Public symlink escapes the permitted public storage roots.' >&2; exit 1 ;;
        esac
        [[ -d $target ]] || exit 1
        parent=${target%/*}
        while [[ $parent != "$HOME" ]]; do
            [[ $parent = "$HOME/"* && -d $parent ]] || exit 1
            setfacl -m u:nginx:--x "$parent"
            parent=${parent%/*}
        done
        trees+=("$target")
    done < "$links"
    for tree in "${trees[@]}"; do
        find "$tree" -type d -exec setfacl -m u:nginx:r-x,d:u:nginx:r-x,d:m::r-x {} +
        find "$tree" -type f -exec setfacl -m u:nginx:r-- {} +
    done
)
phr_grant_web_server_read "$@"
