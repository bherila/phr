<?php

namespace App\Services\PHR\Import;

use Illuminate\Database\Eloquent\Model;

/**
 * Whether a FHIR resource can be the one a stored row was read from. The two share a
 * resource type and id, which are only unique within one server: another server's
 * `Observation/123` is another observation. A row does not record its server, and a file
 * need not name one, so what the two state is compared instead.
 */
final class PhrFhirSameRecord
{
    /** Columns that name what a row is of, or give its code. */
    private const array NAMES = [
        'analyte', 'test_name', 'vital_name', 'name', 'vaccine_name', 'substance', 'title', 'original_filename', 'visit_type', 'chief_complaint', 'assessment',
        'loinc_code', 'icd10_code', 'snomed_code', 'cpt_code', 'cvx_code', 'rxnorm_code',
    ];

    /** Columns that say when it was. */
    private const array DATES = [
        'collection_datetime', 'result_datetime', 'observed_at', 'vital_date', 'onset_date', 'abated_date', 'performed_at', 'performed_on',
        'administered_on', 'started_on', 'ended_on', 'visit_date', 'visit_started_at', 'authored_at', 'signed_at',
    ];

    /** Where a resource says what it is of. */
    private const array CONCEPTS = ['code', 'vaccineCode', 'medicationCodeableConcept', 'type'];

    /** Where a resource says when it was. */
    private const array TIMES = [
        'effectiveDateTime', 'effectivePeriod.start', 'issued', 'onsetDateTime', 'onsetDate', 'abatementDateTime', 'performedDateTime', 'performedDate', 'performedPeriod.start',
        'occurrenceDateTime', 'authoredOn', 'dateAsserted', 'date', 'period.start', 'context.period.start', 'content.0.attachment.creation',
    ];

    /**
     * False only where the two have a name, a code or a day to compare and none agrees. One
     * that agrees is enough: a person may have corrected the other, and a withdrawal often
     * states little. `$names` are any the caller resolved, such as a referenced medication's.
     *
     * @param  array<array-key, mixed>  $resource
     * @param  list<mixed>  $names
     */
    public static function plausible(Model $row, array $resource, array $names = []): bool
    {
        foreach (self::CONCEPTS as $key) {
            $concept = $resource[$key] ?? null;
            $names[] = data_get($concept, 'text');
            foreach (is_array($codings = data_get($concept, 'coding')) ? $codings : [] as $coding) {
                array_push($names, data_get($coding, 'display'), data_get($coding, 'code'));
            }
        }
        array_push($names, $resource['description'] ?? null, $resource['summary'] ?? null, data_get($resource, 'content.0.attachment.title'));
        $stored = $row->getAttributes();

        $compared = false;
        foreach ([
            [self::texts($names), self::texts(array_intersect_key($stored, array_flip(self::NAMES)))],
            [self::days(array_map(static fn (string $path): mixed => data_get($resource, $path), self::TIMES)), self::days(array_intersect_key($stored, array_flip(self::DATES)))],
        ] as [$incoming, $known]) {
            if (array_intersect($incoming, $known) !== []) {
                return true;
            }
            $compared = $compared || ($incoming !== [] && $known !== []);
        }

        return ! $compared;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private static function texts(array $values): array
    {
        return array_values(array_filter(array_map(static fn (mixed $value): string => is_scalar($value) ? mb_strtolower(trim((string) $value)) : '', $values), static fn (string $text): bool => $text !== ''));
    }

    /**
     * The days of moments stated to the day or closer, as the source's clock had them.
     *
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private static function days(array $values): array
    {
        return array_values(array_filter(array_map(static fn (mixed $value): string => is_string($value) && preg_match('/^\d{4}-\d\d-\d\d/', $value, $m) === 1 ? $m[0] : '', $values), static fn (string $day): bool => $day !== ''));
    }
}
