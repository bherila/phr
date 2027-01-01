<?php

namespace App\Services\PHR\Import;

use App\Models\PhrOfficeVisit;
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
