<?php

namespace App\Support\PHR;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Re-read a row under its lock before writing on the strength of it (#470).
 *
 * A model a request read earlier is a snapshot: another request may have deleted,
 * retracted, reviewed or edited the row since. A write decided from that snapshot
 * (a child under a parent, a version comparison, a dirty check, a cascade) must be
 * decided from the row as it now stands, under a lock held until the write commits.
 *
 * Both methods lock with SELECT ... FOR UPDATE on one row by key, a query every
 * supported driver accepts (on SQLite, which serializes writers, the lock clause is
 * omitted). They refuse with a 404-rendered ModelNotFoundException a row that is gone,
 * soft-deleted, or retracted since the held model was read. A model read while already
 * retracted stays as editable as it was, so a single request behaves as it did before.
 */
final class PhrRowLock
{
    /**
     * The row `$model` was read from, as it now stands, locked until the current
     * transaction ends.
     *
     * @template TModel of Model
     *
     * @param  TModel  $model
     * @return TModel
     */
    public static function refresh(Model $model): Model
    {
        self::assertTransaction($model);
        $query = $model->newQuery()->whereKey($model->getKey());
        if (array_key_exists('patient_id', $model->getRawOriginal())) {
            $query->where($model->qualifyColumn('patient_id'), $model->getRawOriginal('patient_id'));
        }
        if ($model->hasCast('retracted_at') && $model->getRawOriginal('retracted_at') === null) {
            PhrRecordLifecycle::scopeLive($query);
        }

        /** @var TModel */
        return self::first($query, $model::class, $model->getKey());
    }

    /**
     * The parent `$child` belongs to through `$relation`, locked until the current
     * transaction ends: take it before writing a child, so the parent's delete (which
     * locks the same row) cannot pass in between. A withdrawn parent is refused.
     */
    public static function parent(Model $child, string $relation): Model
    {
        self::assertTransaction($child);
        $belongsTo = $child->{$relation}();
        if (! $belongsTo instanceof BelongsTo) {
            throw new LogicException(sprintf('%s::%s() is not a BelongsTo relation.', $child::class, $relation));
        }
        $query = $belongsTo->getQuery();
        PhrRecordLifecycle::scopeLive($query);

        return self::first($query, $belongsTo->getRelated()::class, $child->getAttribute($belongsTo->getForeignKeyName()));
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @param  class-string<Model>  $class
     */
    private static function first(Builder $query, string $class, mixed $key): Model
    {
        $locked = $query->lockForUpdate()->first();
        if (! $locked instanceof Model) {
            throw (new ModelNotFoundException)->setModel($class, [$key]);
        }

        return $locked;
    }

    /** A lock taken outside a transaction ends with its own statement and guards nothing. */
    private static function assertTransaction(Model $model): void
    {
        if ($model->getConnection()->transactionLevel() < 1) {
            throw new LogicException('PhrRowLock must run inside the transaction that writes the row.');
        }
    }
}
