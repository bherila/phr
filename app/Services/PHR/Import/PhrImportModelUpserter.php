<?php

namespace App\Services\PHR\Import;

use App\Support\PHR\PhrRowLock;
use Illuminate\Database\Eloquent\Model;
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
     * is one a person cleared (see PhrLabResult::fill()), and stays cleared.
     *
     * @param  class-string<TModel>  $modelClass
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $keepIfSet
     * @return TModel
     */
    public function upsert(string $modelClass, array $attributes, ?string $reviewOnChange = null, array $keepIfSet = []): Model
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

        return DB::transaction(function () use ($existing, $attributes, $reviewOnChange, $keepIfSet): Model {
            // Compared and written as the row now stands, under the lock a person's review
            // takes (#470): a review given to the old content never stands for the new.
            $existing = PhrRowLock::refresh($existing);
            $volatile = array_intersect_key($attributes, array_flip(self::VOLATILE));
            $kept = array_intersect_key($attributes, array_flip($keepIfSet));
            $existing->fill(array_diff_key($attributes, ['review_status' => true], $volatile, $kept));
            $changed = $existing->isDirty();
            if ($changed) {
                $existing->fill($volatile);
                if ($reviewOnChange !== null) {
                    $existing->setAttribute('review_status', $reviewOnChange);
                }
            }
            foreach ($kept as $key => $value) {
                if (! self::isBlank($value) && ($existing->getAttributes()[$key] ?? null) === null) {
                    $existing->setAttribute($key, $value);
                }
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

    private static function isBlank(mixed $value): bool
    {
        return $value === null || $value === '';
    }
}
