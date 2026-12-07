#!/usr/bin/env bash
# Remote read-only identity/state proof. Raw PHP output is validated by the runner.
set -euo pipefail
# The saved recovery evidence is the paused crontab lines (`cron`, deployment-managed cron) or the
# removed cron gate marker (`cron-gate`, host-owned cron); it defaults to `cron`.
[[ ($# == 3 || $# == 4) && $1 =~ ^/[A-Za-z0-9/._-]+$ && -x $1 \
    && $2 =~ ^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$ && $3 =~ ^[a-f0-9]{40}$ \
    && ${4:-cron} =~ ^(cron|cron-gate)$ ]] || exit 2
ulimit -f 1024
timeout --kill-after=2s 30s "$1" -d memory_limit=1G -d display_errors=0 -d log_errors=0 /dev/stdin "$HOME" "$2" "$3" "${4:-cron}" <<'PHP'
<?php
try {
    [, $home, $release, $commit, $recoveryKind] = $argv;
    $stable = $home.'/phr-laravel';
    $control = $home.'/.deployments/phr-laravel';
    $storage = $control.'/shared/storage';
    $assertState = static function () use ($home, $stable, $control, $storage, $release, $commit): void {
        foreach ([$home, $home.'/.deployments', $control, $control.'/state', $control.'/releases', $control.'/shared',
            $control.'/shared/public', $control.'/shared/public/ohif', $storage, $storage.'/framework', $stable, $stable.'/public'] as $directory) {
            if (!is_dir($directory) || is_link($directory) || realpath($directory) !== $directory) { throw new RuntimeException(); }
        }
        if (file_exists($control.'/deploy.lock') || is_link($control.'/deploy.lock')
            || scandir($control.'/state') !== ['.', '..']
            || !is_link($stable.'/storage') || realpath($stable.'/storage') !== $storage
            || !is_link($stable.'/public/ohif') || realpath($stable.'/public/ohif') !== $control.'/shared/public/ohif') { throw new RuntimeException(); }
        $metadataPath = $stable.'/.deploy-release';
        if (!is_file($metadataPath) || is_link($metadataPath) || filesize($metadataPath) > 4096) { throw new RuntimeException(); }
        $metadata = file_get_contents($metadataPath);
        preg_match_all('/^release=(.*)$/m', $metadata, $releases);
        preg_match_all('/^commit=(.*)$/m', $metadata, $commits);
        if ($releases[1] !== [$release] || $commits[1] !== [$commit]) { throw new RuntimeException(); }
    };
    $assertState();
    $recovery = $control.'/recovery';
    if (!is_dir($recovery) || is_link($recovery) || realpath($recovery) !== $recovery) { exit(1); }
    $cron = $recovery.'/'.$release.'.'.$recoveryKind;
    if (is_link($cron) || (file_exists($cron) && (!is_file($cron) || realpath($cron) !== $cron))) { exit(1); }
    $cronPresent = is_file($cron);
    // Do not bootstrap the framework before the shared scalar-only config audit.
    // File presence is reported explicitly; it does not infer a cache-driver state.
    $down = $storage.'/framework/down';
    if (is_link($down) || (file_exists($down) && (!is_file($down) || realpath($down) !== $down))) { exit(1); }
    $maintenancePresent = is_file($down);
    $assertState();
    echo 'phr-maintenance identity=exact roots=canonical maintenance_file='.($maintenancePresent ? 'present' : 'absent').
        ' lock=absent transactions=0 recovery_cron='.($cronPresent ? 'present' : 'absent')."\n";
} catch (Throwable) {
    while (ob_get_level() > 0) { ob_end_clean(); }
    exit(1);
}
PHP
