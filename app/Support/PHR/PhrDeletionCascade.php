<?php

namespace App\Support\PHR;

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;

/**
 * Which records went with another record's deletion (#476): a health log's entries, the
 * auto-created medication a fill's delete released. A delete records them by giving them
 * its deletion_id (SoftDeletesWithIdentity::deleteWith()), so they are exactly the rows
 * holding the cause's id.
 *
 * A deletion made before deletion_id existed has none on either side; its members are
 * then the rows deleted at the same second with no id, as they were read before. That
 * fallback never applies to a deletion that has an id, so an entry deleted on its own in
 * the same second as its log, both after the column existed, is never taken for a member.
 * All of this is plain equality and IS NULL, the same on MariaDB, SQLite and PostgreSQL.
 */
final class PhrDeletionCascade
{
    /**
     * Narrow `$query` (rows of the member table) to the members of one deletion.
     *
     * @template TQuery of Builder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function members(Builder $query, string $table, ?string $deletionId, mixed $deletedAt): Builder
    {
        if (is_string($deletionId) && $deletionId !== '') {
            $query->where($table.'.deletion_id', $deletionId);
        } else {
            $query->whereNull($table.'.deletion_id')->where($table.'.deleted_at', $deletedAt);
        }

        return $query;
    }

    /** Whether `$member`, a deleted row, went with the deletion named by `$deletionId` and `$deletedAt`. */
    public static function isMember(Model $member, ?string $deletionId, mixed $deletedAt): bool
    {
        $memberDeletion = $member->getRawOriginal('deletion_id');
        if (is_string($deletionId) && $deletionId !== '') {
            return $memberDeletion === $deletionId;
        }

        return ($memberDeletion === null || $memberDeletion === '') && (string) $member->getRawOriginal('deleted_at') === (string) $deletedAt;
    }

    /**
     * The same relation between two columns sets, for a join or a correlated subquery:
     * `$member` is part of `$cause`'s deletion.
     *
     * @template TQuery of Builder|JoinClause
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function joins(Builder|JoinClause $query, string $member, string $cause): Builder|JoinClause
    {
        $query->where(static function ($same) use ($member, $cause): void {
            $same->whereColumn($member.'.deletion_id', $cause.'.deletion_id')
                ->orWhere(static function ($legacy) use ($member, $cause): void {
                    $legacy->whereNull($member.'.deletion_id')->whereNull($cause.'.deletion_id')
                        ->whereColumn($member.'.deleted_at', $cause.'.deleted_at');
                });
        });

        return $query;
    }
}
