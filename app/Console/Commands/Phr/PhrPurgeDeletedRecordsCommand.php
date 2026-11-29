<?php

namespace App\Console\Commands\Phr;

use App\Services\PHR\Records\PhrDeletedRecordPurger;
use App\Support\Logging\SafeLog;
use App\Support\PHR\PhrDeletedRecordRetention;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('phr:deleted-records:purge {--dry-run : Count what is due per type and change nothing}')]
#[Description('Permanently remove health records deleted longer ago than PHR_DELETED_RECORD_RETENTION_DAYS')]
final class PhrPurgeDeletedRecordsCommand extends BasePhrCommand
{
    public function handle(PhrDeletedRecordPurger $purger): int
    {
        $days = PhrDeletedRecordRetention::days();
        if ($days === 0) {
            $this->info('Deleted-record purge is off (PHR_DELETED_RECORD_RETENTION_DAYS=0); nothing was removed.');

            return self::SUCCESS;
        }
        $dryRun = (bool) $this->option('dry-run');
        $counts = $purger->run($dryRun);
        $purged = array_sum(array_column($counts, 'purged'));
        $failed = array_sum(array_column($counts, 'failed'));

        $this->table(
            ['Type', 'Due', $dryRun ? 'Would purge' : 'Purged', 'Held', 'Restore in progress', 'Failed'],
            array_map(static fn (string $type, array $count): array => [
                $type, $count['due'], $dryRun ? $count['purgeable'] : $count['purged'],
                $count['held'], $count['waiting'], $count['failed'],
            ], array_keys($counts), $counts),
        );
        // Counts per type only: never an id, a label or anything a record holds.
        $context = ['dry_run' => $dryRun, 'retention_days' => $days, 'purged' => $purged, 'failed' => $failed];
        foreach ($counts as $type => $count) {
            foreach ($count as $what => $value) {
                if ($value > 0) {
                    $context["{$type}.{$what}"] = $value;
                }
            }
        }
        SafeLog::info('phr.deleted_records.purge', $context);
        $this->info(($dryRun ? 'Dry run: nothing was removed. ' : '')."Deleted-record purge (window {$days} days): purged={$purged} failed={$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
