#!/usr/bin/env bash
# Shared read-only cron assertion for live and finalized deployment diagnostics.
#
# Two cron models, chosen by the deployment action's DEPLOY_INSTALL_CRON:
#
# - managed (true, or unset for older callers): the deployment installs one canonical scheduler
#   line and one canonical queue-worker line in the account crontab, tagged with their JOB ids.
# - host-owned (false): the host's own crontab lines call a wrapper that runs the scheduler and the
#   worker only while a marker file (DEPLOY_CRON_GATE_FILE, relative to the account home) exists.
#   The deployment never writes the crontab; it pauses cron by removing the marker and puts it
#   back afterwards. Production then needs exactly one active host line per job, no
#   deployment-style line beside them (each job would run twice), and the marker present.

# Prints the remote shell command that reports the cron gate as `present` or `absent`.
phr_cron_gate_probe() {
    local gate="${DEPLOY_CRON_GATE_FILE:-}"
    if [[ ! "$gate" =~ ^[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$ || "/$gate/" == */./* || "/$gate/" == */../* ]]; then
        echo 'Host-owned cron requires a plain account-home DEPLOY_CRON_GATE_FILE.' >&2
        exit 2
    fi
    # shellcheck disable=SC2016 # $HOME expands on the host.
    printf 'if [ -f "$HOME/%s" ] && [ ! -L "$HOME/%s" ]; then echo present; else echo absent; fi' "$gate" "$gate"
}

# verify_phr_cron <crontab-file> [gate-state]; gate-state is required for host-owned cron.
verify_phr_cron() {
    local crontab_file="$1" gate_state="${2:-}"
    case "${DEPLOY_INSTALL_CRON:-true}" in
        true) verify_phr_managed_cron "$crontab_file" ;;
        false) verify_phr_host_cron "$crontab_file" "$gate_state" ;;
        *) echo 'DEPLOY_INSTALL_CRON must be true or false.' >&2; exit 2 ;;
    esac
}

verify_phr_managed_cron() {
    local crontab_file="$1" cron_memory_limit=1G spec job_name expected_line
    local scheduler_line="*/5 * * * * cd \"\$HOME/$DEPLOY_DIR\" && PHR_CRON_MEMORY_LIMIT=1G $DEPLOY_PHP_BINARY -d memory_limit=$cron_memory_limit artisan phr:uptime:run-scheduler >> /dev/null 2>&1 # JOB:phr-laravel-scheduler"
    local worker_line="*/5 * * * * cd \"\$HOME/$DEPLOY_DIR\" && PHR_CRON_MEMORY_LIMIT=1G /usr/bin/flock -n \"\$HOME/$DEPLOY_DIR/storage/framework/phr-queue-worker.lock\" $DEPLOY_PHP_BINARY -d memory_limit=$cron_memory_limit artisan phr:uptime:run-worker >> /dev/null 2>&1 # JOB:phr-laravel-queue-worker"

    for spec in "phr-laravel-scheduler|$scheduler_line" "phr-laravel-queue-worker|$worker_line"; do
        IFS='|' read -r job_name expected_line <<<"$spec"
        if [[ "$(grep -Ec "# JOB:${job_name}[[:space:]]*$" "$crontab_file")" != 1 \
            || "$(grep -Fxc "$expected_line" "$crontab_file" || true)" != 1 ]]; then
            echo "Production cron is missing the one canonical ${job_name} entry." >&2
            exit 1
        fi
    done
}

verify_phr_host_cron() {
    local crontab_file="$1" gate_state="$2" job_name
    # Each host job is one active (uncommented) line carrying its JOB id, and no other line does.
    for job_name in phr-laravel-scheduler phr-laravel-worker; do
        if [[ "$(grep -Ec "# JOB:${job_name}[[:space:]]*$" "$crontab_file" || true)" != 1 \
            || "$(grep -Ec "^[[:space:]]*[^#[:space:]].*# JOB:${job_name}[[:space:]]*$" "$crontab_file" || true)" != 1 ]]; then
            echo "Host cron is missing the one active ${job_name} entry." >&2
            exit 1
        fi
    done
    # A deployment-managed worker id, a line that runs from the application directory, or a direct
    # Artisan scheduler/worker call would run beside the host's wrapper.
    # shellcheck disable=SC2016 # Crontab lines carry a literal $HOME.
    if grep -Eq '# JOB:phr-laravel-queue-worker[[:space:]]*$' "$crontab_file" \
        || grep -Fq "cd \"\$HOME/$DEPLOY_DIR\"" "$crontab_file" \
        || grep -Fq "cd \$HOME/$DEPLOY_DIR" "$crontab_file" \
        || grep -Eq 'artisan[[:space:]]+phr:uptime:run-(scheduler|worker)' "$crontab_file"; then
        echo 'Host cron also carries a deployment-managed PHR entry; the jobs would run twice.' >&2
        exit 1
    fi
    if [[ "$gate_state" != present ]]; then
        echo 'Host cron gate is not present, so the PHR scheduler and worker are not running.' >&2
        exit 1
    fi
}
