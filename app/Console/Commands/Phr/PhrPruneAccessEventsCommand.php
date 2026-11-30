<?php

namespace App\Console\Commands\Phr;

use App\Models\PhrPatientAccessEvent;
use App\Services\PHR\Access\PhrPatientAccessRecorder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('phr:access-events:prune')]
#[Description('Delete patient access history older than the configured retention')]
final class PhrPruneAccessEventsCommand extends BasePhrCommand
{
    private const int BATCH = 1000;

    public function handle(): int
    {
        $cutoff = now()->subDays(PhrPatientAccessRecorder::retentionDays());
        $deleted = 0;
        // In bounded batches, so a first run over a long history never holds one huge delete.
        do {
            $ids = PhrPatientAccessEvent::query()->where('occurred_at', '<', $cutoff)->orderBy('id')->limit(self::BATCH)->pluck('id');
            if ($ids->isNotEmpty()) {
                $deleted += PhrPatientAccessEvent::query()->whereIn('id', $ids->all())->delete();
            }
        } while ($ids->count() === self::BATCH);

        $this->info("Pruned {$deleted} access event(s).");

        return self::SUCCESS;
    }
}
