<?php

namespace App\Services\PHR\Import;

use App\Models\PhrPatient;
use App\Support\PHR\PhrRowLock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Keep the first record's historical Type/id. Another record using it gets a separate key.
 * Re-import and withdrawal both search that family, so a change of server address alone
 * never creates a record. An ambiguous withdrawal must not be applied to every sibling.
 */
final readonly class PhrFhirIdentity
{
    private function __construct(public string $externalId, public ?Model $stored, public bool $occupied) {}

    public static function siblingPrefix(string $base): string
    {
        // Hash the grouping key so even long URLs fit and LIKE sees no input wildcards.
        return strstr($base, '/', true).'/alternate:'.hash('sha256', $base).':';
    }

    /**
     * Called while holding the patient lock through the write. Lock candidates in row order,
     * then compare their current contents. The base may include a medication category.
     *
     * @param  class-string<Model>  $model
     * @param  array<string, mixed>  $resource
     * @param  list<mixed>  $names
     */
    public static function resolve(string $model, PhrPatient $patient, string $base, array $resource, array $names = [], bool $withdrawal = false): self
    {
        $prefix = self::siblingPrefix($base);
        $rows = $model::query()->where('patient_id', $patient->id)->where('import_source', 'fhir')
            ->where(fn (Builder $q) => $q->where('external_id', $base)->orWhere('external_id', 'like', $prefix.'%'))
            ->orderBy('id')->get();
        $matches = [];
        foreach ($rows as $candidate) {
            try {
                $row = PhrRowLock::refresh($candidate);
            } catch (ModelNotFoundException $exception) {
                if (! $withdrawal) {
                    throw $exception;
                }

                continue;
            }
            if (PhrFhirSameRecord::plausible($row, $resource, $names)) {
                $matches[] = $row;
            }
        }
        if (count($matches) === 1) {
            return new self((string) $matches[0]->getAttribute('external_id'), $matches[0], true);
        }

        // All identical reads find their existing sibling by its contents, even after
        // corrections. The disambiguator is only allocated on the first conflicting write.
        $key = $rows->isEmpty() ? $base : $prefix.hash('sha256', json_encode($resource, JSON_THROW_ON_ERROR));

        return new self($key, null, $rows->isNotEmpty());
    }
}
