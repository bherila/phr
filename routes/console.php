<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// PHR jobs run through an allow-listed uptime wrapper that persists only fixed
// job names and numeric result metadata (never output, exception text, or PHI).
Schedule::command('phr:uptime:run-task', ['phr:dicom:gc'])->hourly()->withoutOverlapping(30);
Schedule::command('phr:uptime:run-task', ['phr:document-uploads:gc'])->hourly()->withoutOverlapping(30);
Schedule::command('phr:uptime:run-task', ['phr:exports:purge'])->daily()->withoutOverlapping(30);
Schedule::command('phr:uptime:run-task', ['phr:native-backups:purge'])->daily()->withoutOverlapping(30);
Schedule::command('phr:uptime:run-task', ['phr:native-restores:purge'])->daily()->withoutOverlapping(30);
Schedule::command('phr:uptime:run-task', ['phr:ehi-uploads:purge'])->daily()->withoutOverlapping(30);
Schedule::command('phr:uptime:run-task', ['phr:data-hub:prune-audits'])->daily()->withoutOverlapping(30);
Schedule::command('phr:uptime:run-task', ['phr:agent-api:prune-audits'])->daily()->withoutOverlapping(30);
Schedule::command('phr:uptime:run-task', ['phr:agent-api:prune-oauth-credentials'])->daily()->withoutOverlapping(30);
Schedule::command('phr:uptime:run-task', ['phr:agent-api:prune-record-changes'])->daily()->withoutOverlapping(30);
// Soft-deleted health records past PHR_DELETED_RECORD_RETENTION_DAYS (#469).
Schedule::command('phr:uptime:run-task', ['phr:deleted-records:purge'])->daily()->withoutOverlapping(60);
// Who opened a shared patient's records, past PHR_ACCESS_EVENT_RETENTION_DAYS (#492).
Schedule::command('phr:uptime:run-task', ['phr:access-events:prune'])->daily()->withoutOverlapping(30);
Schedule::command('phr:uptime:run-task', ['genai:requeue-stale'])->everyFiveMinutes()->withoutOverlapping(10);
// An external request that no import job references can never be claimed, so
// it is swept even when the inline cancellation that should have removed it
// failed transiently or its process died before linking it.
Schedule::command('genai:cancel-orphaned-requests')->everyFifteenMinutes()->withoutOverlapping(10);
Schedule::command('genai:mcp:deliver')->everyMinute()->withoutOverlapping(10);
Schedule::command('genai:mcp:prune')->daily()->withoutOverlapping(10);
Schedule::command('phr:uptime:prune', ['--days' => 30])->daily()->withoutOverlapping(10);

// Auth audit log retention pruning (bherila/auth-laravel).
// No-op unless BHERILA_AUTH_AUDIT_RETENTION_DAYS is set in .env.
Schedule::command('bherila-auth:prune-audit-log')->daily()->withoutOverlapping(10);

// Expired delegated access nonces (bherila/auth-laravel). Never deletes one still replayable.
Schedule::command('bherila-auth:prune-delegated-nonces')->daily()->withoutOverlapping(10);

// Keep rotation history through each token's expiry, even after Passport cleanup.
Schedule::command('bherila-auth:prune-refresh-token-families')->daily()->withoutOverlapping(10);

// Moves accounts here when two accounts of one person are merged at the identity provider.
Schedule::command('bherila-auth:consume-identity-merges')->everyFiveMinutes()->withoutOverlapping(30)->runInBackground();
