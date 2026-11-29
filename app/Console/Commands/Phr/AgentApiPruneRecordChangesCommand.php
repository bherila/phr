<?php

namespace App\Console\Commands\Phr;

use App\Models\PhrAgentRecordChange;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('phr:agent-api:prune-record-changes')]
#[Description('Delete connected app change log rows older than the configured retention')]
final class AgentApiPruneRecordChangesCommand extends BasePhrCommand
{
    private const int BATCH = 1000;

    public function handle(): int
    {
        $days = max(1, (int) config('agent_api.record_change_retention_days', 730));
        $cutoff = now()->subDays($days);
        $deleted = 0;
        // In bounded batches, so a first run over a long history never holds one huge delete.
        do {
            $ids = PhrAgentRecordChange::query()->where('created_at', '<', $cutoff)->orderBy('id')->limit(self::BATCH)->pluck('id');
            if ($ids->isNotEmpty()) {
                $deleted += PhrAgentRecordChange::query()->whereIn('id', $ids->all())->delete();
            }
        } while ($ids->count() === self::BATCH);

        $this->info("Pruned {$deleted} connected app change(s).");

        return self::SUCCESS;
    }
}
