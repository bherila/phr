<?php

namespace App\Services\PHR\Import;

use App\Support\PHR\PhrSourceWithdrawal;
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
     * A lab, vital or document does not keep the original resource. Remember
     * only the identity facts, excluding values, narrative and inline files.
     *
     * @param  array<array-key, mixed>  $resource
     * @return array{ids: list<string>, names: list<string>, days: list<string>, observed: string|null, updated: string|null}
     */
    public static function facts(array $resource): array
    {
        return [
            'ids' => self::identifiers($resource), 'names' => self::names($resource, []),
            'days' => self::dates($resource),
            'observed' => self::observed($resource),
            'updated' => PhrSourceWithdrawal::moment(data_get($resource, 'meta.lastUpdated'))?->toISOString(),
        ];
    }

    /**
     * Only order two versions when both source clocks are known. A paired
     * request and its statement have independent clocks, even on the same row.
     *
     * @param  array<string, mixed>  $resource
     */
    public static function olderThanStored(Model $row, array $resource): bool
    {
        $incoming = PhrSourceWithdrawal::moment(data_get($resource, 'meta.lastUpdated'));
        if ($incoming === null) {
            return false;
        }

        $original = self::original($row, $resource);
        $known = $original === null
            ? data_get(json_decode((string) ($row->getAttributes()['fhir_identity'] ?? ''), true), 'updated')
            : data_get($original, 'meta.lastUpdated');
        $updated = PhrSourceWithdrawal::moment($known);

        return $updated !== null && $incoming->lessThan($updated);
    }

    /**
     * @param  array<array-key, mixed>  $resource
     * @return array<array-key, mixed>|null
     */
    private static function original(Model $row, array $resource): ?array
    {
        $original = json_decode((string) ($row->getAttributes()['raw_text'] ?? ''), true);
        if (is_array($original) && array_is_list($original)) {
            $original = $original[($resource['resourceType'] ?? null) === 'MedicationRequest' ? 1 : 0] ?? null;
        }

        return is_array($original) && isset($original['resourceType']) ? $original : null;
    }

    /**
     * Use the resource as received when available. A person may have corrected the
     * clinical columns, and a paired medication's request has its own identity.
     *
     * @param  array<array-key, mixed>  $resource
     * @param  list<mixed>  $names  any the caller resolved, such as a referenced medication's
     */
    public static function plausible(Model $row, array $resource, array $names = []): bool
    {
        $stored = $row->getAttributes();
        $original = self::original($row, $resource);
        $incoming = self::names($resource, $names);
        $days = self::dates($resource);
        $facts = $original !== null
            ? self::facts($original) : json_decode((string) ($stored['fhir_identity'] ?? ''), true);
        if (is_array($facts)) {
            $known = $facts['ids'];
            $ids = self::identifiers($resource);
            if ($known !== [] && $ids !== []) {
                return array_intersect($known, $ids) !== [];
            }
            $known = $facts['names'];
            // The retained resource can contain only a relative Medication/id.
            // Its resolved name lives on the row. A paired request may have
            // contributed a different name, so only compare the primary drug.
            if ($known === [] && isset($original['medicationReference']) && ! (($resource['resourceType'] ?? null) === 'MedicationRequest'
                && str_starts_with((string) ($stored['external_id'] ?? ''), 'MedicationStatement/'))) {
                $known = self::texts([$stored['name'] ?? null]);
            }
            $knownDays = $facts['days'];
        } else {
            // Compare the mapped values of records imported before identity
            // metadata was available. Keep their existing external ids.
            $known = self::texts(array_intersect_key($stored, array_flip(self::NAMES)));
            $knownDays = self::days(array_intersect_key($stored, array_flip(self::DATES)));
        }

        // The same patient can have two tests on one day, or the same test
        // twice. A matching name alone cannot outweigh a different sample time.
        if ($known !== [] && $incoming !== [] && ! self::overlap($incoming, $known)) {
            return false;
        }
        $observed = self::observed($resource);
        if ($observed !== null && isset($facts['observed'])) {
            return $observed === $facts['observed'];
        }

        return $days === [] || $knownDays === [] || array_intersect($days, $knownDays) !== [];
    }

    /** @param  array<array-key, mixed>  $resource */
    private static function observed(array $resource): ?string
    {
        return ($resource['resourceType'] ?? null) === 'Observation'
            ? PhrSourceWithdrawal::moment($resource['effectiveDateTime'] ?? null)?->utc()->toDateTimeString() : null;
    }

    /**
     * @param  array<array-key, mixed>  $resource
     * @return list<string>
     */
    private static function identifiers(array $resource): array
    {
        $ids = [];
        foreach (is_array($resource['identifier'] ?? null) ? $resource['identifier'] : [] as $identifier) {
            if (is_string($identifier['system'] ?? null) && is_string($identifier['value'] ?? null)) {
                $ids[] = hash('sha256', $identifier['system']."\0".$identifier['value']);
            }
        }

        return $ids;
    }

    /**
     * @param  array<array-key, mixed>  $resource
     * @return list<string>
     */
    private static function dates(array $resource): array
    {
        return self::days(array_map(static fn (string $path): mixed => data_get($resource, $path), self::TIMES));
    }

    /**
     * @param  array<array-key, mixed>  $resource
     * @param  list<mixed>  $names
     * @return list<string>
     */
    private static function names(array $resource, array $names): array
    {
        foreach (self::CONCEPTS as $key) {
            $concept = $resource[$key] ?? null;
            $names[] = data_get($concept, 'text');
            foreach (is_array($codings = data_get($concept, 'coding')) ? $codings : [] as $coding) {
                array_push($names, data_get($coding, 'display'), data_get($coding, 'code'));
            }
        }
        if (($resource['resourceType'] ?? null) === 'DocumentReference' && isset($resource['description'])) {
            // Two distinct notes can have the same document type and filename.
            return self::texts([$resource['description']]);
        }
        array_push($names, $resource['description'] ?? null, $resource['summary'] ?? null, data_get($resource, 'content.0.attachment.title'));

        return self::texts($names);
    }

    /**
     * A fuller description ("Essential hypertension", "Sodium, serum")
     * can still describe the same record.
     *
     * @param  list<string>  $incoming
     * @param  list<string>  $known
     */
    private static function overlap(array $incoming, array $known): bool
    {
        foreach ($incoming as $a) {
            foreach ($known as $b) {
                if ($a === $b || str_starts_with($a, $b.', ') || str_starts_with($b, $a.', ')
                    || str_ends_with($a, ' '.$b) || str_ends_with($b, ' '.$a)) {
                    return true;
                }
            }
        }

        return false;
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
