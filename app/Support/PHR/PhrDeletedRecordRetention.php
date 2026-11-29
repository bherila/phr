<?php

namespace App\Support\PHR;

use Illuminate\Support\Carbon;

/**
 * How long a soft-deleted health record is kept before phr:deleted-records:purge removes it
 * for good (#469): PHR_DELETED_RECORD_RETENTION_DAYS, 30 by default, 0 for never. A record is
 * due once its delete is older than the window; from then on it can no longer be restored,
 * whether or not the purge has reached it yet.
 */
final class PhrDeletedRecordRetention
{
    public static function days(): int
    {
        return max(0, (int) config('phr.deleted_record_retention_days', 30));
    }

    public static function enabled(): bool
    {
        return self::days() > 0;
    }

    /** Records deleted before this instant are due; null while the purge is off. */
    public static function cutoff(): ?Carbon
    {
        return self::enabled() ? now()->subDays(self::days()) : null;
    }

    /** When a record deleted at this instant is due to be removed; null while the purge is off. */
    public static function purgeAt(mixed $deletedAt): ?Carbon
    {
        if (! self::enabled() || $deletedAt === null || $deletedAt === '') {
            return null;
        }

        return Carbon::parse($deletedAt)->addDays(self::days());
    }

    public static function isDue(mixed $deletedAt): bool
    {
        $purgeAt = self::purgeAt($deletedAt);

        return $purgeAt !== null && $purgeAt->lte(now());
    }
}
