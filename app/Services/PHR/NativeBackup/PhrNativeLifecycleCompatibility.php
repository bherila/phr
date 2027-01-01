<?php

namespace App\Services\PHR\NativeBackup;

use App\Services\PHR\Fills\MedicationFillMedicationLinker;
use App\Support\PHR\PhrMedicationCategory;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps archives written before the record lifecycle restorable.
 *
 * The archive reader derives a record's expected attribute set from the table's
 * *current* columns and compares it exactly, and the restore planner compares an
 * archive record's content hash against a hash of the current row. Adding
 * `deleted_at` and `retracted_at` therefore did two things to every archive a
 * user had already downloaded: its records no longer matched the expected
 * attribute set, and an otherwise identical row hashed differently.
 *
 * Neither shows up in a round-trip test, because those build and restore against
 * the same schema and so always agree. That is exactly why this needs a frozen
 * fixture rather than another round trip.
 *
 * A missing lifecycle attribute is read as null -- the value such a row had
 * before the columns existed. It is normalized *after* the stored content hash
 * has been verified against the record's original attributes, so archive
 * integrity is still checked against what was actually written. A row that has
 * since been deleted or retracted still hashes differently from the archived
 * one and stays a conflict rather than being silently resurrected.
 *
 * The same rule covers nullable columns a later release added to one table
 * (TABLE_COLUMNS) and nullable relationships (TABLE_RELATIONSHIPS): an archive
 * written before them reads them as null.
 */
final class PhrNativeLifecycleCompatibility
{
    /** A record's deletion_id (#476) names its deletion; an archive written before it has none. */
    public const array COLUMNS = ['deleted_at', 'retracted_at', 'deletion_id'];

    /**
     * Nullable columns added to one table after v1 shipped, by table.
     *
     * @var array<string, list<string>>
     */
    public const array TABLE_COLUMNS = [
        // The names a person listed for a patient; null is "none listed".
        'phr_patients' => ['real_names'],
        // EHI immunization provenance (#213 M2).
        'phr_immunizations' => [
            'administered_at_source',
            'administered_at_precision',
            'administered_at_timezone',
            'dose_amount',
            'dose_unit',
            'administration_status',
        ],
        // The review status an agent-written EOB waits in (#268). Older EOBs were all confirmed.
        // An EOB's deleted_at (#444) is a lifecycle column (COLUMNS), tolerated on every table.
        'phr_eobs' => ['review_status', 'lines_digest', 'correction_revision'],
        // Whether a log still holds its name (#444): every log of an older archive stood, and
        // so held it. Its entries' deleted_at, like the log's, is a lifecycle column.
        'phr_health_logs' => ['name_reserved'],
        // The review status a machine-written document waits in (#408). Older documents were all confirmed.
        // Clinical note metadata (#409): null on every document an older archive holds.
        'phr_documents' => [
            'fhir_identity',
            'review_status',
            'loinc_code',
            'source_type_label',
            'author_name',
            'author_role',
            'cosigner_name',
            'authored_at',
            'signed_at',
            'doc_status',
            'fhir_withdrawn_at',
            'patient_signature_status',
            'patient_signed_at',
        ],
        // Whether each lab reference bound is inclusive (#259); null is "not stated".
        // EHI lab provenance (#213 M3): null on every result an older archive holds.
        'phr_patient_vitals' => ['fhir_identity'],
        'phr_lab_results' => [
            'fhir_identity',
            'range_min_inclusive',
            'range_max_inclusive',
            'value_raw',
            'value_comparator',
            'analyte_code',
            'analyte_code_system',
            'collected_at_source',
            'collected_at_precision',
            'collected_at_timezone',
            'resulted_at_source',
            'resulted_at_precision',
            'resulted_at_timezone',
            // The LOINC code a source or a person gave the test; null on every older result.
            'loinc_code',
        ],
        // EHI encounter context (#213 M3): null on every visit an older archive holds.
        'phr_office_visits' => [
            'encounter_category',
            'encounter_status',
            'encounter_diagnoses',
            'visit_date_source',
            'visit_started_source',
            'visit_started_precision',
            'visit_started_timezone',
            'visit_ended_source',
            'visit_ended_precision',
            'visit_ended_timezone',
            // Coded encounter class, state, location, admit source and disposition (#410).
            'encounter_class',
            'encounter_state',
            'fhir_withdrawn_at',
            'location',
            'admit_source',
            'admit_source_text',
            'discharge_disposition',
            'discharge_disposition_text',
            // The digest of the visit's care team (#412); null for a visit with none.
            'participants_digest',
        ],
        // Which source-ID bridge justified a link (#213 M3); older links name none.
        'phr_ehi_record_links' => ['bridge_version', 'bridge_rule'],
        // A medication's setting and order details (#413). An older medication's category
        // is the one the migration gave the row (see legacyValue()); the rest were unknown.
        'phr_medications' => [
            'category',
            'as_needed',
            'as_needed_reason',
            'brand_name',
            'rate',
            'started_at',
            'ended_at',
            'review_flags',
            // When its content was last edited (#476); see legacyValue().
            'edited_at',
        ],
        // How contested a Sinus Sentinel detection was (sinus-sentinel#26); older events never said.
        'phr_respiratory_events' => ['runner_up_class', 'runner_up_score', 'decision_margin', 'win_source'],
    ];

    /**
     * Nullable relationship columns added to one table after v1 shipped, by table.
     * An archive that predates one has no entry for it, which reads as no relationship.
     *
     * @var array<string, list<string>>
     */
    public const array TABLE_RELATIONSHIPS = [
        // A lab result or visit as a typed evidence-link target (#213 M3).
        'phr_ehi_record_links' => ['lab_result_id', 'office_visit_id'],
        'phr_ehi_proposal_decisions' => ['linked_lab_result_id', 'linked_office_visit_id'],
    ];

    /**
     * What a column holds for a record of an archive that predates it, where that is not null
     * (the column is NOT NULL with a default).
     *
     * @var array<string, array<string, string|int>>
     */
    private const array LEGACY_VALUES = [
        'phr_eobs' => ['review_status' => 'confirmed', 'correction_revision' => 0],
        'phr_documents' => [
            'fhir_identity', 'review_status' => 'confirmed'],
        // A boolean as an archive writes it (PhrNativeRecordCodec): 1.
        'phr_health_logs' => ['name_reserved' => 1],
    ];

    /** @var array<string, list<string>> */
    private static array $columnsByTable = [];

    /**
     * Lifecycle (and later nullable) columns this table has now that a legacy
     * archive may predate.
     *
     * @return list<string>
     */
    public static function columnsFor(string $table): array
    {
        return self::$columnsByTable[$table] ??= array_values(array_intersect(
            self::tolerated($table),
            Schema::getColumnListing($table),
        ));
    }

    /**
     * Every attribute an archive record of this table may lack.
     *
     * @return list<string>
     */
    public static function tolerated(string $table): array
    {
        return [...self::COLUMNS, ...(self::TABLE_COLUMNS[$table] ?? [])];
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public static function normalize(string $table, array $record): array
    {
        $attributes = $record['attributes'] ?? null;
        if (! is_array($attributes) || ! is_array($record['relationships'] ?? null)) {
            return $record;
        }

        $relationships = $record['relationships'];
        $missing = array_diff(self::columnsFor($table), array_keys($attributes));
        $missingRelationships = array_diff(self::TABLE_RELATIONSHIPS[$table] ?? [], array_keys($relationships));
        if ($missing === [] && $missingRelationships === []) {
            return $record;
        }

        foreach ($missing as $column) {
            $attributes[$column] = self::legacyValue($table, $column, $attributes);
        }
        foreach ($missingRelationships as $column) {
            $relationships[$column] = null;
        }

        // Re-derive the hash so downstream comparison against a current row is
        // like-for-like. The stored hash has already been verified against the
        // original attributes by the reader.
        $normalized = (new PhrNativeRecordCodec)->record(
            (string) $record['nativeId'],
            $attributes,
            $relationships,
        );

        return [...$record, 'attributes' => $normalized['attributes'], 'relationships' => $normalized['relationships'], 'contentHash' => $normalized['contentHash']];
    }

    /**
     * What a record of an archive that predates a column holds in it. A medication's
     * category is the one the migration that added it gave a row like it
     * (PhrMedicationCategory::backfilled()), so a row restored from an older archive
     * matches the row the migration updated, and is recognised rather than a conflict.
     *
     * @param  array<string, mixed>  $attributes
     */
    private static function legacyValue(string $table, string $column, array $attributes): mixed
    {
        if ($table === 'phr_medications' && $column === 'category') {
            return PhrMedicationCategory::backfilled($attributes);
        }
        // As the migration that added it backfilled the row: an entry made from a fill whose
        // updated_at had moved may hold an edit, so it is kept as edited.
        if ($table === 'phr_medications' && $column === 'edited_at') {
            $created = $attributes['created_at'] ?? null;
            $updated = $attributes['updated_at'] ?? null;

            return ($attributes['import_source'] ?? null) === MedicationFillMedicationLinker::IMPORT_SOURCE
                && is_string($created) && is_string($updated) && strcmp($updated, $created) > 0 ? $updated : null;
        }

        return self::LEGACY_VALUES[$table][$column] ?? null;
    }

    /** Test seam: the column listing is memoized per process. */
    public static function flush(): void
    {
        self::$columnsByTable = [];
    }
}
