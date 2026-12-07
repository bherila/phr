#!/usr/bin/env bash
#
# Sync PHR private blobs between production (authoritative) and the local x-data mirror.
#
#   pnpm blobs pull            dry-run:  production -> x-data
#   pnpm blobs pull --apply    execute
#   pnpm blobs push --apply    x-data -> production   (restore path; rare)
#   pnpm blobs verify          compare file count and bytes
#
# Production is the source of truth. `pull` mirrors (deletes local extras); `push`
# never deletes on the remote unless --prune is passed, which also prompts. The
# direction is baked into each subcommand so a transposed rsync argument can't wipe
# production. The remote comes from BLOBS_REMOTE_* (see below), never a default.
set -euo pipefail

# ---------------------------------------------------------------- config
# storage/app/private is synced wholesale rather than per-disk: it is the root of
# every local disk this app defines (phr-dicom, phr-documents, phr-exports), so a
# disk added later is covered without touching this script. Nothing else lives
# there — the repo tracks only a .gitignore under that path.
#
# The remote is deployment topology, so it is not kept in this repository:
#
#   BLOBS_REMOTE_HOST        SSH destination (host alias) of the production host
#   BLOBS_REMOTE_PATH        storage/app/private of the live deployment on that host
#                            (under an atomic deployment, its shared storage)
#   BLOBS_REMOTE_RSYNC_PATH  optional remote rsync command, for example
#                            "sudo -n -u <app-account> rsync" when the SSH login is not the
#                            application account; `verify` runs `find` the same way
#
# Each is read from the environment, else from the private $X_DATA/phr.blobs.env, which
# holds KEY=VALUE lines for these keys only. That file sits beside the mirror rather than
# inside it, so `pull`'s --delete can never remove it. With no remote configured, every
# subcommand refuses rather than guessing a host that may hold a stale copy.
PROJECT="phr"
# -----------------------------------------------------------------------

X_DATA="${X_DATA_DIR:-$HOME/proj/x-data}"
LOCAL_PATH="$X_DATA/$PROJECT"
CONFIG_FILE="$X_DATA/$PROJECT.blobs.env"

die() { printf '\033[31merror:\033[0m %s\n' "$*" >&2; exit 1; }
info() { printf '\033[36m%s\033[0m\n' "$*"; }

# Parsed, never sourced: only the three keys, one KEY=VALUE per line, environment wins.
if [ -f "$CONFIG_FILE" ]; then
  while IFS= read -r line || [ -n "$line" ]; do
    case "$line" in ''|'#'*) continue ;; esac
    key=${line%%=*}; value=${line#*=}
    [ "$key" != "$line" ] || die "$CONFIG_FILE: expected KEY=VALUE, got: $line"
    case "$key" in
      BLOBS_REMOTE_HOST) BLOBS_REMOTE_HOST=${BLOBS_REMOTE_HOST-$value} ;;
      BLOBS_REMOTE_PATH) BLOBS_REMOTE_PATH=${BLOBS_REMOTE_PATH-$value} ;;
      BLOBS_REMOTE_RSYNC_PATH) BLOBS_REMOTE_RSYNC_PATH=${BLOBS_REMOTE_RSYNC_PATH-$value} ;;
      *) die "$CONFIG_FILE: unknown key: $key" ;;
    esac
  done < "$CONFIG_FILE"
fi
REMOTE_HOST="${BLOBS_REMOTE_HOST:-}"
REMOTE_PATH="${BLOBS_REMOTE_PATH:-}"
REMOTE_RSYNC_PATH="${BLOBS_REMOTE_RSYNC_PATH:-}"

usage() {
  sed -n '3,13p' "$0" | sed 's/^# \{0,1\}//'
  exit "${1:-1}"
}

MODE="${1:-}"; shift || true
case "$MODE" in pull|push|verify) ;; -h|--help) usage 0 ;; *) usage ;; esac
APPLY=0; PRUNE=0
for arg in "$@"; do
  case "$arg" in
    --apply) APPLY=1 ;;
    --prune) PRUNE=1 ;;
    -h|--help) usage 0 ;;
    *) die "unknown argument: $arg" ;;
  esac
done

[ -n "$REMOTE_HOST" ] && [ -n "$REMOTE_PATH" ] \
  || die "no production remote configured: set BLOBS_REMOTE_HOST and BLOBS_REMOTE_PATH, or put them in $CONFIG_FILE"
# These are interpolated into a remote shell command by `verify` and by rsync.
[[ $REMOTE_HOST =~ ^[A-Za-z0-9][A-Za-z0-9._@-]*$ ]] || die "BLOBS_REMOTE_HOST is not a plain SSH destination"
[[ $REMOTE_PATH =~ ^[A-Za-z0-9/._-]+$ && /$REMOTE_PATH/ != */../* ]] || die "BLOBS_REMOTE_PATH is not a plain path"
REMOTE_PATH=${REMOTE_PATH%/}
REMOTE_COMMAND_PREFIX=''
if [ -n "$REMOTE_RSYNC_PATH" ]; then
  [[ $REMOTE_RSYNC_PATH =~ ^([A-Za-z0-9/._=-]+[[:space:]]+)*rsync$ ]] \
    || die "BLOBS_REMOTE_RSYNC_PATH must be a plain command ending in rsync"
  # `sudo -n -u <account> rsync` -> `sudo -n -u <account> `, so `find` runs as rsync does.
  REMOTE_COMMAND_PREFIX=${REMOTE_RSYNC_PATH%rsync}
fi
REMOTE="${REMOTE_HOST}:${REMOTE_PATH}"

# .gitignore is Laravel's stock storage scaffolding: repo-tracked, restored by every
# deploy, and not data. Mirroring it makes production and x-data differ by exactly one file.
RSYNC_OPTS=(-a --human-readable --itemize-changes --stats --exclude '.DS_Store' --exclude '.gitignore')
[ -z "$REMOTE_RSYNC_PATH" ] || RSYNC_OPTS+=("--rsync-path=$REMOTE_RSYNC_PATH")
[ "$APPLY" -eq 1 ] && RSYNC_OPTS+=(--partial --progress) || RSYNC_OPTS+=(--dry-run)

case "$MODE" in
  pull)
    mkdir -p "$LOCAL_PATH"; chmod 700 "$LOCAL_PATH"
    # --delete is safe here: it only prunes the local mirror to match production.
    info "pull  ${REMOTE}/  ->  ${LOCAL_PATH}/   $([ "$APPLY" -eq 1 ] && echo '(APPLY)' || echo '(dry-run)')"
    rsync "${RSYNC_OPTS[@]}" --chmod=Du=rwx,Dgo=,Fu=rw,Fgo= --delete "${REMOTE}/" "${LOCAL_PATH}/"
    # openrsync applies --chmod only to transferred entries. Normalize the full
    # local mirror so unchanged files from an incremental pull stay private too.
    find "$LOCAL_PATH" -type d -exec chmod 700 {} +
    find "$LOCAL_PATH" -type f -exec chmod 600 {} +
    ;;

  push)
    [ -d "$LOCAL_PATH" ] || die "local mirror does not exist: $LOCAL_PATH — run 'pull' first"
    # Guard: pushing an empty mirror with --prune would erase production.
    if [ -z "$(find "$LOCAL_PATH" -type f ! -name .gitignore ! -name .DS_Store -print -quit)" ]; then
      die "local mirror is empty: $LOCAL_PATH — refusing to push (run 'pull' first)"
    fi
    if [ "$PRUNE" -eq 1 ]; then
      RSYNC_OPTS+=(--delete)
      if [ "$APPLY" -eq 1 ]; then
        printf '\033[31m--prune will DELETE files on %s that are absent locally.\033[0m\n' "$REMOTE"
        read -r -p "Type the project name ($PROJECT) to continue: " confirm
        [ "$confirm" = "$PROJECT" ] || die "aborted"
      fi
    fi
    info "push  ${LOCAL_PATH}/  ->  ${REMOTE}/   $([ "$APPLY" -eq 1 ] && echo '(APPLY)' || echo '(dry-run)')$([ "$PRUNE" -eq 1 ] && echo ' (PRUNE)' || echo '')"
    rsync "${RSYNC_OPTS[@]}" "${LOCAL_PATH}/" "${REMOTE}/"
    ;;

  verify)
    info "comparing file count and bytes"
    # -n: never read this script's stdin. A failed remote find must not read as an empty tree.
    # cd /: find run as another account fails on exit if it cannot return to the login's home.
    remote_stat=$(ssh -n "$REMOTE_HOST" "cd / && set -o pipefail; ${REMOTE_COMMAND_PREFIX}find '$REMOTE_PATH' -type f ! -name .gitignore ! -name .DS_Store | wc -l && ${REMOTE_COMMAND_PREFIX}find '$REMOTE_PATH' -type f ! -name .gitignore ! -name .DS_Store -printf '%s\n' | awk '{s+=\$1} END {print s+0}'") \
      || die "could not list $REMOTE"

    # `stat -f %z` is BSD syntax and reports filesystem metadata on GNU/Linux.
    # wc reads the payload itself and is portable across both platforms. The NUL-
    # delimited loop also handles whitespace and newlines in filenames safely.
    local_count=0
    local_bytes=0
    while IFS= read -r -d '' file; do
      file_bytes=$(wc -c < "$file")
      local_count=$((local_count + 1))
      local_bytes=$((local_bytes + file_bytes))
    done < <(find "$LOCAL_PATH" -type f ! -name .gitignore ! -name .DS_Store -print0 2>/dev/null)
    { read -r remote_count && read -r remote_bytes; } <<<"$remote_stat" || die "could not list $REMOTE"
    [[ $remote_count =~ ^[0-9]+$ && $remote_bytes =~ ^[0-9]+$ ]] || die "could not list $REMOTE"
    printf 'remote  %s files, %s bytes\n' "$remote_count" "$remote_bytes"
    printf 'x-data  %s files, %s bytes\n' "$local_count" "$local_bytes"
    if [ "$remote_count" = "$local_count" ] && [ "$remote_bytes" = "$local_bytes" ]; then
      info "match"
    else
      die "MISMATCH — re-run 'pull --apply'"
    fi
    ;;

  *) usage ;;
esac
