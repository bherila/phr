<?php

namespace App\Services\PHR\Import;

use App\Models\PhrOfficeVisit;
use App\Models\PhrPatient;
use App\Support\PHR\PhrRowLock;
use App\Support\PHR\PhrSourceWithdrawal;

/** Each assessment on one visit has its own identity, version and withdrawal status. */
final class PhrFhirImpressions
{
    /**
     * Keep the entry URL where it is the only stable identity. The resource
     * itself stays as supplied, including when the source withdraws it.
     *
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>
     */
    public static function entry(array $resource, ?string $fullUrl): array
    {
        $id = $resource['id'] ?? null;

        return is_string($id) && trim($id) !== '' ? ['resource' => $resource] : ['fullUrl' => $fullUrl, 'resource' => $resource];
    }

    /**
     * A later file may contain just the assessment. Require both its identity
     * and its original Encounter reference, and never guess between visits.
     *
     * @param  array<string, mixed>  $entry
     */
    public static function visit(PhrPatient $patient, array $entry): ?PhrOfficeVisit
    {
        $reference = data_get($entry, 'resource.encounter.reference') ?? data_get($entry, 'resource.context.reference');
        if (! is_string($reference) || $reference === '') {
            return null;
        }
        $id = self::key($entry);
        $matches = static function (PhrOfficeVisit $visit) use ($reference, $id): bool {
            foreach (self::latest($visit, []) as $stored) {
                $known = data_get($stored, 'resource.encounter.reference') ?? data_get($stored, 'resource.context.reference');
                if (self::key($stored) === $id && $known === $reference) {
                    return true;
                }
            }

            return false;
        };
        $visits = PhrOfficeVisit::query()->where('patient_id', $patient->id)->where('import_source', 'fhir')
            ->where('external_id', 'like', 'Encounter/%')->whereNull('retracted_at')->where('raw_text', 'like', '[%')
            ->orderBy('id')->get()->filter($matches);
        if ($visits->count() !== 1) {
            return null;
        }
        $visit = PhrRowLock::refresh($visits->sole());

        return $matches($visit) ? $visit : null;
    }

    /**
     * @param  list<array<string, mixed>>  $incoming
     * @return list<array<string, mixed>>
     */
    public static function latest(?PhrOfficeVisit $visit, array $incoming, bool $olderEncounter = false): array
    {
        $raw = json_decode((string) $visit?->raw_text, true);
        $folded = is_array($raw) && array_is_list($raw);
        $versions = [];
        foreach ($folded ? array_slice($raw, 1) : [] as $entry) {
            if (is_array($entry) && ($entry['resource']['resourceType'] ?? null) === 'ClinicalImpression') {
                $versions[self::key($entry)] = $entry;
            }
        }

        foreach ($incoming as $entry) {
            $id = self::key($entry);
            $known = $versions[$id]['resource'] ?? null;
            $impression = $entry['resource'];
            $at = PhrSourceWithdrawal::moment(data_get($impression, 'meta.lastUpdated'));
            $prior = PhrSourceWithdrawal::moment(data_get($known, 'meta.lastUpdated'));
            $withdrawn = ($impression['status'] ?? null) === 'entered-in-error';
            $wasWithdrawn = ($known['status'] ?? null) === 'entered-in-error';
            if ($wasWithdrawn && ! $withdrawn && ($prior === null || $at === null || $at->lessThanOrEqualTo($prior))) {
                continue;
            }
            if ($olderEncounter && $prior === null) {
                // Legacy visits retained only the Encounter itself.
                $prior = PhrSourceWithdrawal::moment(data_get($folded ? $raw[0] : $raw, 'meta.lastUpdated'));
            }
            if ($at !== null && $prior !== null && $at->lessThan($prior)) {
                continue;
            }
            if ($at === null && (($prior !== null && $wasWithdrawn) || (! $withdrawn && ($olderEncounter || $prior !== null)))) {
                continue;
            }
            $versions[$id] = $entry;
        }

        return array_values($versions);
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    public static function active(array $entries): array
    {
        $active = [];
        foreach ($entries as $entry) {
            if (($entry['resource']['status'] ?? null) !== 'entered-in-error') {
                $active[] = $entry['resource'];
            }
        }

        return $active;
    }

    /** @param  array<string, mixed>  $entry */
    private static function key(array $entry): string
    {
        return PhrFhirImporter::externalId($entry['resource'], $entry['fullUrl'] ?? null);
    }
}
