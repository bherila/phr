<?php

namespace App\Services\PHR\Import;

use App\Support\PHR\PhrReviewStatus;
use App\Support\PHR\PhrRowLock;
use App\Support\PHR\PhrSourceWithdrawal;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

class PhrImportModelUpserter
{
    /**
     * Bookkeeping every import sets afresh. A difference in these alone is not a
     * change: it neither rewrites the row nor reopens its review.
     */
    private const array VOLATILE = ['imported_at'];

    /**
     * @template TModel of Model
     *
     * An existing row (matched by import source and external id) is written only
     * when the attributes change it; `wasChanged()` on the returned model says
     * whether they did. With `$reviewOnChange`, a change also sets that review
     * status, so a person reviews what the source changed.
     *
     * `$keepIfSet` names provenance an existing row keeps once it has it (its
     * source document, say): the import writes one only where the row has none,
     * never replaces or clears one, and writing one alone is not a change. An empty string
     * is one a person cleared (see PhrLabResult::fill()), and stays cleared. Where
     * `$fillIsChange` says a value written this way alters what the row states, it is a
     * change after all, and reopens the review as any other does.
     *
     * `$reconcile` is given an existing row, under its lock, with the attributes, and returns
     * those to write: for one whose value depends on what the row already holds.
     *
     * @param  class-string<TModel>  $modelClass
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $keepIfSet
     * @param  (Closure(Model, string, mixed): bool)|null  $fillIsChange
     * @param  (Closure(Model, array<string, mixed>): array<string, mixed>)|null  $reconcile
     * @return TModel
     */
    public function upsert(string $modelClass, array $attributes, ?string $reviewOnChange = null, array $keepIfSet = [], ?Closure $fillIsChange = null, ?Closure $reconcile = null): Model
    {
        $queryAttributes = null;
        if (! empty($attributes['import_source']) && ! empty($attributes['external_id'])) {
            $queryAttributes = [
                'patient_id' => $attributes['patient_id'],
                'import_source' => $attributes['import_source'],
                'external_id' => $attributes['external_id'],
            ];
        }

        if ($queryAttributes === null) {
            return $modelClass::query()->create($attributes);
        }

        $existing = $modelClass::query()->where($queryAttributes)->first();
        if ($existing === null) {
            return $modelClass::query()->create($attributes);
        }

        return DB::transaction(function () use ($existing, $attributes, $reviewOnChange, $keepIfSet, $fillIsChange, $reconcile): Model {
            // Compared and written as the row now stands, under the lock a person's review
            // takes (#470): a review given to the old content never stands for the new.
            $existing = PhrRowLock::refresh($existing);
            $attributes = $reconcile === null ? $attributes : $reconcile($existing, $attributes);
            $volatile = array_intersect_key($attributes, array_flip(self::VOLATILE));
            $kept = array_intersect_key($attributes, array_flip($keepIfSet));
            $existing->fill(array_diff_key($attributes, ['review_status' => true], $volatile, $kept));
            $changed = $existing->isDirty();
            $fills = array_filter($kept, static fn (mixed $value, string $key): bool => ! self::isBlank($value) && ($existing->getAttributes()[$key] ?? null) === null, ARRAY_FILTER_USE_BOTH);
            foreach ($fills as $key => $value) {
                $changed = $changed || ($fillIsChange !== null && $fillIsChange($existing, $key, $value));
            }
            if ($changed) {
                $existing->fill($volatile);
                if ($reviewOnChange !== null) {
                    $existing->setAttribute('review_status', $reviewOnChange);
                }
            }
            foreach ($fills as $key => $value) {
                $existing->setAttribute($key, $value);
            }
            $existing->save();
            if (! $changed) {
                // Provenance alone was written: the row's facts are as they were.
                $existing->syncChanges();
            }
            $existing->wasRecentlyCreated = false;

            return $existing;
        });
    }

    /**
     * Changes the row an earlier import wrote, where one stands, for a source that has
     * withdrawn it. `$changes` is given the row under its lock, and returns what to write;
     * a change reopens the review, as any other the source makes does. It returns null for a
     * row that is not the record withdrawn. Null when no such row stands, when a person
     * rejected it, or when one deleted it meanwhile: a withdrawn record is never created.
     *
     * @param  class-string<Model>  $modelClass
     * @param  Closure(Model): (array<string, mixed>|null)  $changes
     */
    public function amendStored(string $modelClass, int $patientId, string $importSource, string $externalId, Closure $changes): ?Model
    {
        $existing = $modelClass::query()->where(['patient_id' => $patientId, 'import_source' => $importSource, 'external_id' => $externalId])
            ->whereNull('retracted_at')->first();
        if ($existing === null) {
            return null;
        }

        try {
            return DB::transaction(static function () use ($existing, $changes): ?Model {
                $existing = PhrRowLock::refresh($existing);
                if ($existing->getAttribute('review_status') === PhrReviewStatus::REJECTED) {
                    return null;
                }
                $changed = $changes($existing);
                if ($changed === null) {
                    return null;
                }
                $existing->fill($changed);
                $timingOnly = self::withdrawalTimingOnly($existing);
                if ($existing->isDirty() && ! $timingOnly) {
                    $existing->setAttribute('review_status', PhrReviewStatus::PENDING);
                }
                $existing->save();
                if ($timingOnly) {
                    $existing->syncChanges();
                }

                return $existing;
            });
        } catch (ModelNotFoundException) {
            return null;
        }
    }

    /** A repeat with a better timestamp says nothing new for a person to review. */
    private static function withdrawalTimingOnly(Model $row): bool
    {
        foreach ($row->getDirty() as $field => $value) {
            if ($field === 'fhir_withdrawn_at') {
                continue;
            }
            if (! in_array($field, ['notes', 'review_flags'], true)
                || PhrSourceWithdrawal::withoutDates((string) $row->getRawOriginal($field)) !== PhrSourceWithdrawal::withoutDates((string) $value)) {
                return false;
            }
        }

        return true;
    }

    private static function isBlank(mixed $value): bool
    {
        return $value === null || $value === '';
    }
}
