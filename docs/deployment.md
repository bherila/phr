# Production deployment

PHR deploys from GitHub Actions to one plain Linux host. This page covers how that
host is laid out, what a deployment does there, which GitHub secrets and variables it
needs, and how the scheduler and queue worker are paused and resumed. Request ordering,
supersession and OHIF publication proofs are in
[.github/deployment-policy.md](../.github/deployment-policy.md).

## The host

- The application runs from a **dedicated account** that owns nothing but PHR. Its
  home holds the stable application directory `phr-laravel/` and the deployment
  control tree `.deployments/phr-laravel/` (releases, `shared/`, recovery evidence and
  the deployment lock).
- **nginx** terminates TLS and passes only `public/index.php` to the account's own
  **PHP-FPM** pool, which runs as the account with the system PHP 8.5
  (`/usr/bin/php`) and a 2G memory limit. Any other `.php` path is never executed.
  `public/.htaccess` is ignored.
- nginx runs as its own user and reaches the account's files only through **POSIX
  ACLs**: traversal of the home and application directory, and read access to
  `public/` and the public trees its symlinks reach (managed OHIF assets and
  Laravel's public disk). Nothing else, including private storage, is readable by it.
- **MariaDB** listens on the host's loopback address and **Redis** on a local Unix
  socket. Production configuration must not reach any other database.
- Production configuration lives in a server-owned file, `~/.config/phr/deployment.env`,
  that the deployment copies into each candidate. It is never stored in GitHub.
- The **scheduler and queue worker** are lines in the host's own crontab. They call a
  host wrapper that does nothing unless the cron gate marker (below) exists.

## What a deployment does

The `Deploy to Production` job in [ci.yml](../.github/workflows/ci.yml) runs on `main`
after every required check passes, using the shared deployment action with
`host-profile: linux`. In order:

1. **Ordering gate.** Superseded requests are skipped (see the deployment policy).
2. **Upload** a candidate release beside the live one. `storage` and `public/ohif`
   persist in `shared/`; the private storage disks and OAuth keys are never uploaded.
   The candidate gets `deployment.env` with `DB_URL` and `DB_SOCKET` cleared, and
   the action refuses it unless it resolves to MariaDB on `127.0.0.1`, `APP_ENV=production`,
   `APP_DEBUG=false` and the production `APP_URL`.
3. **Preflight** (`scripts/deploy/linux/preflight.sh`), read-only, before cron is
   paused or anything live changes: the host PHP is 8.5 with `pdo_mysql`, and `setfacl` is available.
4. **Pause and quiesce.** The action removes the cron gate marker, stopping the
   scheduler and worker, puts the live release in maintenance, and
   `.github/scripts/quiesce-phr-deployment.sh` waits for running PHR work to finish.
5. **Pre-migrate hook**, composed in the workflow from two scripts:
   `scripts/deploy/linux/assert-local-database.sh` boots the candidate and refuses to
   migrate unless its resolved database and Redis connections are local, then
   `.github/scripts/provision-phr-candidate-secrets.sh` provisions candidate secrets.
6. **Migrate**, then `.github/scripts/verify-phr-candidate.sh` checks the candidate.
   Config is cached and `phr:agent-api:verify-oauth-keys` runs from the final path,
   with Artisan under a 2G memory limit.
7. **Activate** the candidate as the stable directory. The post-activate hook, also
   composed, first grants nginx read access to the new release
   (`.github/scripts/grant-phr-web-server-read.sh`; a renamed-in release carries no
   ACLs, so without it every request would fail) and then verifies the release while
   still in maintenance (`.github/scripts/verify-phr-activation.sh`).
8. **Up, restore cron, verify.** The action leaves maintenance and puts the cron gate
   marker back exactly as it was. `.github/scripts/verify-phr-deployment.sh` publishes
   OHIF if needed, grants nginx read access to newly published files again, and
   checks the public HTTPS contracts (HTTP, assets, OAuth, MCP, OHIF, queue, keys and
   host cron). `.github/scripts/verify-phr-finalized.sh` repeats the identity, lock,
   key and cron checks after finalization, and the shared runtime and operational
   audits run before and after.

The action's own health checks run on the host against its own nginx:
`origin-url: https://127.0.0.1` with the site's name as Host and SNI. The origin
certificate is self-signed, and the action does not verify it for that loopback
request only; public checks go through the real certificate. The action's temporary
web PHP probe is off (`verify-web-php: false`) because the vhost will not execute it;
the preflight, the audits and PHR's verifiers establish the runtime instead.

With `failure-policy: rollback`, a failed check restores the retained previous
release and its cron gate marker. Shared data and applied migrations are kept, so
migrations must stay compatible with the previous code. A failure that cannot be
rolled back leaves the release in maintenance with the removed marker saved as
`.deployments/phr-laravel/recovery/<release>.cron-gate`; see
[Diagnose](../README.md#diagnose-a-deployment-left-in-maintenance) and
[Resume](../README.md#resume-a-finalized-release-left-in-maintenance).

## The cron gate marker

The host's crontab owns two lines, tagged `# JOB:phr-laravel-scheduler` and
`# JOB:phr-laravel-worker`. Each calls a host wrapper that runs the corresponding
`phr:uptime:run-*` command only while **`~/.config/phr/cron-enabled`** exists as a
regular file (not a symlink). The deployment never writes the crontab
(`install-cron: false`); it controls cron only through that marker
(`cron-gate-file: .config/phr/cron-enabled`):

- **Pause:** the action removes the marker before quiescing.
- **Restore:** after a healthy `up`, it puts back the exact file it removed. It never
  creates a marker that was not there: if cron was intentionally disabled before the
  deployment, it stays disabled, and the post-deployment cron check then fails the
  run so that state is not mistaken for healthy.
- **Recovery:** if a failure leaves the release in maintenance, the removed marker is
  kept as recovery evidence, and the guarded resume workflow restores it only after
  `/up` and `/login` answer.

The verifiers require exactly one active line for each job, no deployment-style
(`cd "$HOME/phr-laravel" && … artisan phr:uptime:…`) or
`# JOB:phr-laravel-queue-worker` line beside them (each job would run twice), and
the marker present. To stop PHR's background work by hand, remove the marker; to
resume, recreate it. Do not edit the crontab lines during a deployment.

## GitHub configuration

Set these on the **`prod`** environment. The deployment, the OHIF publisher, the
maintenance diagnostic and resume workflows, and host calibration all use them.

| Secret | Value |
|---|---|
| `SSH_HOST` | The production host's SSH address. |
| `SSH_USERNAME` | The **dedicated PHR account**, never a shared or administrative login: every write and check runs as this user and relies on its home layout. |
| `PHR_PRODUCTION_SSH_KEY` | A private key used only for PHR production, authorized for that account alone. |
| `SSH_KNOWN_HOSTS` | The host's public host key lines, pinned. Connections never trust on first use. |

| Repository variable | Meaning |
|---|---|
| `ATOMIC_DEPLOY_ENABLED` | Deployments run unless this is `false`. Set it to `false` to pause production deployments. |
| `ATOMIC_INITIAL_LIVE_COMMIT` | Only for converting a non-atomic install to the stable-directory layout. Leave it empty when the host already has `.deployments/phr-laravel/`. |
| `ATOMIC_RECOVERY_RELEASE_ID` | Only for finishing one interrupted transaction, named by the failed run. Clear it afterwards. |

Nothing in the repository names the host, its address or its account.

## The pilot workflow

`Pilot Deployment` (`pilot-deploy.yml`) deployed to an isolated pilot account while
this host profile was proven. Its inputs refuse production configuration
(`PILOT_DEPLOYMENT=1` is asserted), so keep `PILOT_DEPLOY_ENABLED` off unless its
environment points at a separate, non-production account.

## Local blob mirror

`pnpm blobs` (`scripts/blobs.sh`) mirrors production's `storage/app/private` into a
private local tree and can restore from it. Production is always the source of
truth. The remote is not in this repository: set `BLOBS_REMOTE_HOST`,
`BLOBS_REMOTE_PATH` (the live deployment's shared `storage/app/private`) and, when the
SSH login is not the application account, `BLOBS_REMOTE_RSYNC_PATH`
(for example `sudo -n -u <account> rsync`), or keep them in the private
`phr.blobs.env` beside the mirror. Without them every subcommand refuses.
