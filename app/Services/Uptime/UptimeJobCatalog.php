<?php

namespace App\Services\Uptime;

use InvalidArgumentException;

final class UptimeJobCatalog
{
    public const string SCHEDULER = 'phr-laravel-scheduler';

    public const string QUEUE_WORKER = 'phr-laravel-queue-worker';

    /**
     * Fixed identifiers are a privacy boundary: arbitrary command text must never
     * become uptime history.
     *
     * @return array<string, array{label: string, stale_after_seconds: int}>
     */
    public static function jobs(): array
    {
        return [
            self::SCHEDULER => [
                'label' => 'Laravel scheduler (host cron)',
                'stale_after_seconds' => 15 * 60,
            ],
            self::QUEUE_WORKER => [
                'label' => 'Queue worker (host cron)',
                'stale_after_seconds' => 15 * 60,
            ],
            'genai:requeue-stale' => [
                'label' => 'Deferred AI import recovery',
                'stale_after_seconds' => 15 * 60,
            ],
            'phr:dicom:gc' => [
                'label' => 'DICOM storage cleanup',
                'stale_after_seconds' => 2 * 60 * 60,
            ],
            'phr:document-uploads:gc' => [
                'label' => 'Unfinished signed upload cleanup',
                'stale_after_seconds' => 2 * 60 * 60,
            ],
            'phr:exports:purge' => [
                'label' => 'Expired export cleanup',
                'stale_after_seconds' => 26 * 60 * 60,
            ],
            'phr:native-backups:purge' => [
                'label' => 'Expired native backup cleanup',
                'stale_after_seconds' => 26 * 60 * 60,
            ],
            'phr:native-restores:purge' => [
                'label' => 'Expired native restore source cleanup',
                'stale_after_seconds' => 26 * 60 * 60,
            ],
            'phr:ehi-uploads:purge' => [
                'label' => 'Expired EHI upload cleanup',
                'stale_after_seconds' => 26 * 60 * 60,
            ],
            'phr:data-hub:prune-audits' => [
                'label' => 'Data Hub audit retention',
                'stale_after_seconds' => 26 * 60 * 60,
            ],
            'phr:agent-api:prune-audits' => [
                'label' => 'Agent API audit retention',
                'stale_after_seconds' => 26 * 60 * 60,
            ],
            'phr:agent-api:prune-oauth-credentials' => [
                'label' => 'OAuth credential cleanup',
                'stale_after_seconds' => 26 * 60 * 60,
            ],
            'phr:agent-api:prune-record-changes' => [
                'label' => 'Connected app change log retention',
                'stale_after_seconds' => 26 * 60 * 60,
            ],
            'phr:deleted-records:purge' => [
                'label' => 'Deleted health record purge',
                'stale_after_seconds' => 26 * 60 * 60,
            ],
            'phr:access-events:prune' => [
                'label' => 'Patient access history retention',
                'stale_after_seconds' => 26 * 60 * 60,
            ],
        ];
    }

    /** @return array<string, string> */
    public static function scheduledCommands(): array
    {
        return [
            'genai:requeue-stale' => 'genai:requeue-stale',
            'phr:dicom:gc' => 'phr:dicom:gc',
            'phr:document-uploads:gc' => 'phr:document-uploads:gc',
            'phr:exports:purge' => 'phr:exports:purge',
            'phr:native-backups:purge' => 'phr:native-backups:purge',
            'phr:native-restores:purge' => 'phr:native-restores:purge',
            'phr:ehi-uploads:purge' => 'phr:ehi-uploads:purge',
            'phr:data-hub:prune-audits' => 'phr:data-hub:prune-audits',
            'phr:agent-api:prune-audits' => 'phr:agent-api:prune-audits',
            'phr:agent-api:prune-oauth-credentials' => 'phr:agent-api:prune-oauth-credentials',
            'phr:agent-api:prune-record-changes' => 'phr:agent-api:prune-record-changes',
            'phr:deleted-records:purge' => 'phr:deleted-records:purge',
            'phr:access-events:prune' => 'phr:access-events:prune',
        ];
    }

    /** @return array{label: string, stale_after_seconds: int} */
    public static function get(string $jobName): array
    {
        return self::jobs()[$jobName]
            ?? throw new InvalidArgumentException('Unknown monitored uptime job.');
    }

    public static function scheduledCommand(string $jobName): string
    {
        return self::scheduledCommands()[$jobName]
            ?? throw new InvalidArgumentException('Unknown monitored scheduled task.');
    }
}
