<?php

namespace App\Services\Mcp;

use App\Services\AgentApi\Client\AgentApiReadDao;
use App\Support\AgentApi\AgentRecordSearchCatalog;
use App\Support\AgentApi\AgentTextWindow;
use Mcp\Server\Capability\Attribute\Schema;

/** Thin MCP handlers over the typed REST DAO. */
final class AgentMcpReadTools
{
    public function __construct(private readonly AgentApiReadDao $api) {}

    /** @return array<string, mixed> */
    public function capabilitiesGet(): array
    {
        return $this->api->capabilities()->toArray();
    }

    /** @return array<string, mixed> */
    public function identityGet(): array
    {
        return $this->api->identity()->toArray();
    }

    /** @return array<string, mixed> */
    public function patientsList(
        #[Schema(minimum: 1, maximum: 100)] int $limit = 25,
        #[Schema(maxLength: 2048)] ?string $cursor = null,
        #[Schema(format: 'date-time')] ?string $updated_after = null,
        #[Schema(format: 'date-time')] ?string $updated_before = null,
        #[Schema(enum: ['include', 'exclude', 'only'])] string $archived = 'include',
        #[Schema(minLength: 1, maxLength: 255, description: 'A name printed on a source document. Returns the one accessible patient it matches by display name or a listed real name (case, spacing and LAST, FIRST order ignored), or fails telling you to ask the user. Never guess, and never create a patient.')] ?string $name = null,
        #[Schema(format: 'date', description: 'The date of birth printed on the source. Send it whenever one is printed: it identifies the patient even when the printed name is not one PHR lists, unless another patient shares it. Only with name.')] ?string $birth_date = null,
    ): array {
        return $this->api->patients($limit, $cursor, $updated_after, $updated_before, $archived, $name, $birth_date)->toArray();
    }

    /** @return array<string, mixed> */
    public function patientsGet(#[Schema(minimum: 1)] int $patient_id): array
    {
        return $this->api->patient($patient_id)->toArray();
    }

    /**
     * @param  list<string>|null  $resource_type
     * @param  list<string>|null  $medication_category
     * @return array<string, mixed>
     */
    public function recordsSearch(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1, maximum: 100)] int $limit = 25,
        #[Schema(maxLength: 2048)] ?string $cursor = null,
        #[Schema(minItems: 1, maxItems: AgentRecordSearchCatalog::RESOURCE_TYPE_COUNT, uniqueItems: true, items: ['type' => 'string'])] ?array $resource_type = null,
        #[Schema(maxLength: 200)] ?string $q = null,
        #[Schema(format: 'date')] ?string $date_from = null,
        #[Schema(format: 'date')] ?string $date_to = null,
        #[Schema(maxLength: 200)] ?string $provider = null,
        #[Schema(maxLength: 200)] ?string $facility = null,
        #[Schema(maxLength: 100)] ?string $code = null,
        #[Schema(maxLength: 100)] ?string $source = null,
        #[Schema(maxLength: 50)] ?string $review_status = null,
        #[Schema(format: 'date-time')] ?string $updated_after = null,
        #[Schema(format: 'date-time')] ?string $updated_before = null,
        #[Schema(minItems: 1, maxItems: 5, uniqueItems: true, items: ['type' => 'string'], description: 'Restricts medications to these settings (community, inpatient, outpatient, discharge, unknown); other record types are unaffected.')] ?array $medication_category = null,
    ): array {
        return $this->records(
            'search', $patient_id, $limit, $cursor, $resource_type, $q,
            $date_from, $date_to, $provider, $facility, $code, $source,
            $review_status, $updated_after, $updated_before, $medication_category,
        );
    }

    /**
     * @param  list<string>|null  $resource_type
     * @param  list<string>|null  $medication_category
     * @return array<string, mixed>
     */
    public function timelineList(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1, maximum: 100)] int $limit = 25,
        #[Schema(maxLength: 2048)] ?string $cursor = null,
        #[Schema(minItems: 1, maxItems: AgentRecordSearchCatalog::RESOURCE_TYPE_COUNT, uniqueItems: true, items: ['type' => 'string'])] ?array $resource_type = null,
        #[Schema(maxLength: 200)] ?string $q = null,
        #[Schema(format: 'date')] ?string $date_from = null,
        #[Schema(format: 'date')] ?string $date_to = null,
        #[Schema(maxLength: 200)] ?string $provider = null,
        #[Schema(maxLength: 200)] ?string $facility = null,
        #[Schema(maxLength: 100)] ?string $code = null,
        #[Schema(maxLength: 100)] ?string $source = null,
        #[Schema(maxLength: 50)] ?string $review_status = null,
        #[Schema(format: 'date-time')] ?string $updated_after = null,
        #[Schema(format: 'date-time')] ?string $updated_before = null,
        #[Schema(minItems: 1, maxItems: 5, uniqueItems: true, items: ['type' => 'string'], description: 'Restricts medications to these settings (community, inpatient, outpatient, discharge, unknown); other record types are unaffected.')] ?array $medication_category = null,
    ): array {
        return $this->records(
            'timeline', $patient_id, $limit, $cursor, $resource_type, $q,
            $date_from, $date_to, $provider, $facility, $code, $source,
            $review_status, $updated_after, $updated_before, $medication_category,
        );
    }

    /**
     * @param  list<string>|null  $resource_type
     * @return array<string, mixed>
     */
    public function changesList(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1, maximum: 100)] int $limit = 25,
        #[Schema(maxLength: 2048)] ?string $cursor = null,
        #[Schema(minItems: 1, maxItems: AgentRecordSearchCatalog::RESOURCE_TYPE_COUNT, uniqueItems: true, items: ['type' => 'string'])] ?array $resource_type = null,
        #[Schema(format: 'date-time')] ?string $updated_after = null,
        #[Schema(format: 'date-time', description: 'Reuse the watermark from the first page until this sync pass completes.')] ?string $watermark = null,
    ): array {
        return $this->api->changes($patient_id, $limit, $cursor, $resource_type, $updated_after, $watermark)->toArray();
    }

    /**
     * One tool for every clinical type: the per-type tools differed only in
     * the route segment, and repeating them multiplied tools/list by nine.
     *
     * @param  list<string>|null  $category
     * @return array<string, mixed>
     */
    public function clinicalList(
        string $resource_type,
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1, maximum: 100)] int $limit = 25,
        #[Schema(maxLength: 2048)] ?string $cursor = null,
        #[Schema(format: 'date-time')] ?string $updated_after = null,
        #[Schema(format: 'date-time')] ?string $updated_before = null,
        #[Schema(maxLength: 100, description: 'Not accepted for health-logs.')] ?string $import_source = null,
        #[Schema(minimum: 1, description: 'Not accepted for health-logs.')] ?int $source_document_id = null,
        #[Schema(enum: ['include', 'exclude', 'only'], description: 'Accepted only for health-logs.')] ?string $archived = null,
        #[Schema(minItems: 1, maxItems: 5, uniqueItems: true, items: ['type' => 'string'], description: 'Medication settings to list: community (the home list), inpatient (hospital orders), outpatient, discharge, and unknown for a medication with none. Accepted only for medications; without it every setting is listed.')] ?array $category = null,
        #[Schema(minimum: 1, description: 'The stay whose medication transitions to list. Accepted only for medication-transitions.')] ?int $office_visit_id = null,
    ): array {
        return $this->api->clinicalRecords(
            $patient_id, $resource_type, $limit, $cursor, $updated_after,
            $updated_before, $import_source, $source_document_id, $archived,
            filters: [...($category === null ? [] : ['category' => $category]), 'office_visit_id' => $office_visit_id],
        )->toArray();
    }

    /**
     * Fills have their own listing because they filter by date, medication,
     * pharmacy and status; it is the clinical list with those filters.
     *
     * @return array<string, mixed>
     */
    public function medicationFillsList(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1, maximum: 100)] int $limit = 25,
        #[Schema(maxLength: 2048)] ?string $cursor = null,
        #[Schema(format: 'date', description: 'Earliest fill date, inclusive.')] ?string $filled_from = null,
        #[Schema(format: 'date', description: 'Latest fill date, inclusive.')] ?string $filled_to = null,
        #[Schema(minimum: 1)] ?int $medication_id = null,
        #[Schema(maxLength: 255, description: 'Case-insensitive pharmacy name substring.')] ?string $pharmacy = null,
        #[Schema(enum: ['pending_review', 'confirmed', 'rejected'])] ?string $review_status = null,
        #[Schema(enum: ['resolved', 'ambiguous', 'unresolved', 'manual'])] ?string $ndc_status = null,
    ): array {
        return $this->api->clinicalRecords(
            $patient_id, 'medication-fills', $limit, $cursor,
            filters: compact('filled_from', 'filled_to', 'medication_id', 'pharmacy', 'review_status', 'ndc_status'),
        )->toArray();
    }

    /** @return array<string, mixed> */
    public function medicationFillsGet(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1)] int $fill_id,
    ): array {
        return $this->api->clinicalRecord($patient_id, 'medication-fills', $fill_id)->toArray();
    }

    /** @return array<string, mixed> */
    public function ndcLookup(
        #[Schema(minLength: 1, maxLength: 64, description: 'A 10- or 11-digit NDC, with or without hyphens, exactly as read from the source.')] string $ndc,
    ): array {
        return $this->api->ndcLookup($ndc)->toArray();
    }

    /** @return array<string, mixed> */
    public function ndcSearch(
        #[Schema(minLength: 1, maxLength: 255, description: 'Brand or generic drug name.')] string $name,
        #[Schema(maxLength: 100)] ?string $strength = null,
        #[Schema(maxLength: 100)] ?string $dosage_form = null,
        #[Schema(maxLength: 100)] ?string $route = null,
        #[Schema(maxLength: 255)] ?string $labeler = null,
        #[Schema(maxLength: 20, description: 'The unit count on the package, such as 90.')] ?string $package_size = null,
    ): array {
        return $this->api->ndcSearch(compact('name', 'strength', 'dosage_form', 'route', 'labeler', 'package_size'))->toArray();
    }

    /** @return array<string, mixed> */
    public function ndcLabel(
        #[Schema(maxLength: 64, description: 'The 10-digit package NDC (ndc_10) from ndc_lookup. Give this or spl_set_id.')] ?string $ndc_10 = null,
        #[Schema(maxLength: 64, description: 'The SPL set id of the label. Give this or ndc_10.')] ?string $spl_set_id = null,
    ): array {
        return $this->api->ndcLabel($ndc_10, $spl_set_id)->toArray();
    }

    /** @return array<string, mixed> */
    public function clinicalGet(
        string $resource_type,
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1)] int $record_id,
    ): array {
        return $this->api->clinicalRecord($patient_id, $resource_type, $record_id)->toArray();
    }

    /**
     * @param  array<array-key, mixed>  $external_ids
     * @return array<string, mixed>
     */
    public function clinicalResolve(
        string $resource_type,
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(type: 'array')] array $external_ids,
    ): array {
        return $this->api->resolveClinicalRecords($patient_id, $resource_type, array_values(array_map(
            static fn (mixed $externalId): string => (string) $externalId,
            $external_ids,
        )))->toArray();
    }

    /** @return array<string, mixed> */
    public function eobsList(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1, maximum: 100)] int $limit = 25,
        #[Schema(maxLength: 2048)] ?string $cursor = null,
        #[Schema(format: 'date-time')] ?string $updated_after = null,
        #[Schema(format: 'date-time')] ?string $updated_before = null,
        #[Schema(maxLength: 50)] ?string $import_source = null,
        #[Schema(minimum: 1)] ?int $source_document_id = null,
        #[Schema(maxLength: 30)] ?string $claim_type = null,
        #[Schema(format: 'date')] ?string $date_from = null,
        #[Schema(format: 'date')] ?string $date_to = null,
    ): array {
        return $this->api->eobs(
            $patient_id, $limit, $cursor, $updated_after, $updated_before,
            $import_source, $source_document_id, $claim_type, $date_from, $date_to,
        )->toArray();
    }

    /** @return array<string, mixed> */
    public function eobsGet(#[Schema(minimum: 1)] int $patient_id, #[Schema(minimum: 1)] int $eob_id): array
    {
        return $this->api->eob($patient_id, $eob_id)->toArray();
    }

    /** @return array<string, mixed> */
    public function eobLinesList(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1)] int $eob_id,
        #[Schema(minimum: 1, maximum: 100)] int $limit = 25,
        #[Schema(maxLength: 2048)] ?string $cursor = null,
        #[Schema(format: 'date-time')] ?string $updated_after = null,
        #[Schema(format: 'date-time')] ?string $updated_before = null,
    ): array {
        return $this->api->eobLines(
            $patient_id,
            $eob_id,
            $limit,
            $cursor,
            $updated_after,
            $updated_before,
        )->toArray();
    }

    /** @return array<string, mixed> */
    public function eobLinesGet(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1)] int $eob_id,
        #[Schema(minimum: 1)] int $line_id,
    ): array {
        return $this->api->eobLine($patient_id, $eob_id, $line_id)->toArray();
    }

    /** @return array<string, mixed> */
    public function evidenceLinks(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(enum: ['document', 'eob', 'eob-line', 'lab-result', 'medication', 'medication-fill', 'office-visit', 'procedure', 'vital'])] string $resource_type,
        #[Schema(minimum: 1)] int $resource_id,
        #[Schema(minimum: 1, maximum: 100)] int $limit = 25,
        #[Schema(maxLength: 2048)] ?string $cursor = null,
    ): array {
        return $this->api->evidenceLinks($patient_id, $resource_type, $resource_id, $limit, $cursor)->toArray();
    }

    /** @return array<string, mixed> */
    public function officeVisitsGetStay(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1)] int $visit_id,
        #[Schema(enum: ['lab_results', 'vitals', 'medications', 'procedures', 'documents', 'home_medications', 'new_medications'])] ?string $group = null,
        #[Schema(minimum: 1, maximum: 100)] int $limit = 10,
        #[Schema(maxLength: 2048)] ?string $cursor = null,
    ): array {
        return $this->api->officeVisitStay($patient_id, $visit_id, $group, $limit, $cursor)->toArray();
    }

    /** @return array<string, mixed> */
    public function officeVisitsSummary(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1)] int $visit_id,
    ): array {
        return $this->api->officeVisitSummary($patient_id, $visit_id)->toArray();
    }

    /**
     * @param  list<string>|null  $types
     * @return array<string, mixed>
     */
    public function officeVisitsSuggestLinks(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1)] int $visit_id,
        #[Schema(minimum: 0, maximum: 14, description: 'Days to widen the window by on each side; an open end never reaches past today.')] int $margin_days = 0,
        #[Schema(minItems: 1, maxItems: 5, uniqueItems: true, items: ['type' => 'string', 'enum' => ['lab-result', 'vital', 'medication', 'procedure', 'document']], description: 'Suggest only these record types; exactly one with cursor.')] ?array $types = null,
        #[Schema(enum: ['suggested', 'on_other_visits'], description: 'Read only this list of each type. Required with cursor.')] ?string $list = null,
        #[Schema(minimum: 1, maximum: 50)] int $limit = 50,
        #[Schema(maxLength: 2048)] ?string $cursor = null,
    ): array {
        return $this->api->officeVisitLinkSuggestions($patient_id, $visit_id, $margin_days, $types, $list, $limit, $cursor)->toArray();
    }

    /** @return array<string, mixed> */
    public function documentsList(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1, maximum: 100)] int $limit = 25,
        #[Schema(maxLength: 2048)] ?string $cursor = null,
        #[Schema(format: 'date-time')] ?string $updated_after = null,
        #[Schema(format: 'date-time')] ?string $updated_before = null,
        #[Schema(maxLength: 50)] ?string $document_type = null,
        #[Schema(maxLength: 50)] ?string $source = null,
        #[Schema(format: 'date')] ?string $date_from = null,
        #[Schema(format: 'date')] ?string $date_to = null,
        #[Schema(maxLength: 100)] ?string $tag = null,
        #[Schema(maxLength: 50)] ?string $review_status = null,
    ): array {
        return $this->api->documents(
            $patient_id, $limit, $cursor, $updated_after, $updated_before,
            $document_type, $source, $date_from, $date_to, $tag, $review_status,
        )->toArray();
    }

    /** @return array<string, mixed> */
    public function documentsGet(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1)] int $document_id,
    ): array {
        return $this->api->document($patient_id, $document_id)->toArray();
    }

    /** @return array<string, mixed> */
    public function documentsContentGet(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1)] int $document_id,
        #[Schema(minimum: 0, description: 'The character to start at, counted from 0. Pass next_offset to continue.')] int $offset = 0,
        #[Schema(minimum: 1, maximum: AgentTextWindow::MAX_CHARS, description: 'The most characters to return.')] int $max_chars = AgentTextWindow::DEFAULT_MAX_CHARS,
    ): array {
        return $this->api->documentContent($patient_id, $document_id, $offset, $max_chars)->toArray();
    }

    /** @return array<string, mixed> */
    public function documentsDownloadAccessCreate(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1)] int $document_id,
    ): array {
        return $this->api->documentDownloadAccess($patient_id, $document_id)->toArray();
    }

    /** @return array<string, mixed> */
    public function dicomStudiesList(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1, maximum: 100)] int $limit = 25,
        #[Schema(maxLength: 2048)] ?string $cursor = null,
        #[Schema(format: 'date-time')] ?string $updated_after = null,
        #[Schema(format: 'date-time')] ?string $updated_before = null,
        #[Schema(maxLength: 16)] ?string $modality = null,
        #[Schema(format: 'date')] ?string $date_from = null,
        #[Schema(format: 'date')] ?string $date_to = null,
    ): array {
        return $this->api->dicomStudies(
            $patient_id, $limit, $cursor, $updated_after, $updated_before, $modality, $date_from, $date_to,
        )->toArray();
    }

    /** @return array<string, mixed> */
    public function dicomStudiesGet(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1)] int $study_id,
    ): array {
        return $this->api->dicomStudy($patient_id, $study_id)->toArray();
    }

    /** @return array<string, mixed> */
    public function dicomSeriesList(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1)] int $study_id,
        #[Schema(minimum: 1, maximum: 100)] int $limit = 25,
        #[Schema(maxLength: 2048)] ?string $cursor = null,
        #[Schema(format: 'date-time')] ?string $updated_after = null,
        #[Schema(format: 'date-time')] ?string $updated_before = null,
        #[Schema(maxLength: 16)] ?string $modality = null,
    ): array {
        return $this->api->dicomSeries(
            $patient_id, $study_id, $limit, $cursor, $updated_after, $updated_before, $modality,
        )->toArray();
    }

    /** @return array<string, mixed> */
    public function reconciliationsPreview(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(enum: ['meritain-eob-visits', 'meritain-eob-allergy-procedures', 'delta-dental-eob-visits'])] string $reconciliation,
    ): array {
        return $this->api->reconciliationPreview($patient_id, $reconciliation)->toArray();
    }

    /** @return array<string, mixed> */
    public function exportsList(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1, maximum: 100)] int $limit = 25,
        #[Schema(maxLength: 2048)] ?string $cursor = null,
        #[Schema(format: 'date-time')] ?string $updated_after = null,
        #[Schema(format: 'date-time')] ?string $updated_before = null,
    ): array {
        return $this->api->exports($patient_id, $limit, $cursor, $updated_after, $updated_before)->toArray();
    }

    /** @return array<string, mixed> */
    public function nativeBackupsList(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1, maximum: 100)] int $limit = 25,
        #[Schema(maxLength: 2048)] ?string $cursor = null,
        #[Schema(format: 'date-time')] ?string $updated_after = null,
        #[Schema(format: 'date-time')] ?string $updated_before = null,
    ): array {
        return $this->api->nativeBackups($patient_id, $limit, $cursor, $updated_after, $updated_before)->toArray();
    }

    /** @return array<string, mixed> */
    public function exportsDownloadAccessCreate(#[Schema(minimum: 1)] int $patient_id, #[Schema(minimum: 1)] int $export_id): array
    {
        return $this->api->exportDownloadAccess($patient_id, $export_id)->toArray();
    }

    /** @return array<string, mixed> */
    public function nativeBackupsDownloadAccessCreate(#[Schema(minimum: 1)] int $patient_id, #[Schema(minimum: 1)] int $backup_id): array
    {
        return $this->api->nativeBackupDownloadAccess($patient_id, $backup_id)->toArray();
    }

    /** @return array<string, mixed> */
    public function importsList(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1, maximum: 100)] int $limit = 25,
        #[Schema(maxLength: 2048)] ?string $cursor = null,
        #[Schema(enum: ['pending', 'processing', 'parsed', 'imported', 'failed', 'queued_tomorrow'])] ?string $status = null,
    ): array {
        return $this->api->imports($patient_id, $limit, $cursor, $status)->toArray();
    }

    /** @return array<string, mixed> */
    public function importsGet(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1)] int $import_id,
    ): array {
        return $this->api->import($patient_id, $import_id)->toArray();
    }

    /** @return array<string, mixed> */
    public function healthLogEntriesList(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1)] int $health_log_id,
        #[Schema(minimum: 1, maximum: 100)] int $limit = 25,
        #[Schema(maxLength: 2048)] ?string $cursor = null,
        #[Schema(format: 'date-time')] ?string $updated_after = null,
        #[Schema(format: 'date-time')] ?string $updated_before = null,
        #[Schema(format: 'date-time')] ?string $occurred_after = null,
        #[Schema(format: 'date-time')] ?string $occurred_before = null,
    ): array {
        return $this->api->healthLogEntries(
            $patient_id,
            $health_log_id,
            $limit,
            $cursor,
            $updated_after,
            $updated_before,
            $occurred_after,
            $occurred_before,
        )->toArray();
    }

    /** @return array<string, mixed> */
    public function healthLogEntriesGet(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1)] int $health_log_id,
        #[Schema(minimum: 1)] int $entry_id,
    ): array {
        return $this->api->healthLogEntry($patient_id, $health_log_id, $entry_id)->toArray();
    }

    /** @return array<string, mixed> */
    public function labTrendsList(#[Schema(minimum: 1)] int $patient_id): array
    {
        return $this->api->labTrends($patient_id)->toArray();
    }

    /** @return array<string, mixed> */
    public function labTrendsGet(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(pattern: '^([a-z][a-z0-9_]{0,63}|[0-9]{1,18})$', description: 'A test\'s key from lab_trends_list ("sodium"), or the ID of any of the patient\'s lab results.')] string $test,
        #[Schema(minimum: 1, maximum: 200, description: 'The most points, and the most of not_comparable, to return, newest kept.')] int $limit = 100,
    ): array {
        return $this->api->labTrend($patient_id, $test, $limit)->toArray();
    }

    /** @return array<string, mixed> */
    public function labPanelsGet(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(enum: ['cbc', 'bmp', 'cmp', 'lipid'])] string $panel,
        #[Schema(minimum: 1, maximum: 200, description: 'The most draws to return, newest first.')] int $limit = 10,
    ): array {
        return $this->api->labPanel($patient_id, $panel, $limit)->toArray();
    }

    /** @return array<string, mixed> */
    public function remindersList(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(description: 'Also list items a person snoozed or dismissed.')] bool $include_hidden = false,
    ): array {
        return $this->api->reminders($patient_id, $include_hidden)->toArray();
    }

    /** @return array<string, mixed> */
    public function respiratoryEventsList(
        #[Schema(minimum: 1)] int $patient_id,
        #[Schema(minimum: 1, maximum: 100)] int $limit = 25,
        #[Schema(maxLength: 2048)] ?string $cursor = null,
        #[Schema(format: 'date-time')] ?string $updated_after = null,
        #[Schema(format: 'date-time')] ?string $updated_before = null,
        #[Schema(format: 'date-time')] ?string $occurred_after = null,
        #[Schema(format: 'date-time')] ?string $occurred_before = null,
        ?string $event_type = null,
        bool $include_false_positives = false,
    ): array {
        return $this->api->respiratoryEvents(
            $patient_id,
            $limit,
            $cursor,
            $updated_after,
            $updated_before,
            $occurred_after,
            $occurred_before,
            $event_type,
            $include_false_positives,
        )->toArray();
    }

    /**
     * @param  list<string>|null  $resourceTypes
     * @param  list<string>|null  $medicationCategories
     * @return array<string, mixed>
     */
    private function records(
        string $view,
        int $patientId,
        int $limit,
        ?string $cursor,
        ?array $resourceTypes,
        ?string $query,
        ?string $dateFrom,
        ?string $dateTo,
        ?string $provider,
        ?string $facility,
        ?string $code,
        ?string $source,
        ?string $reviewStatus,
        ?string $updatedAfter,
        ?string $updatedBefore,
        ?array $medicationCategories = null,
    ): array {
        return $this->api->records(
            $patientId, $view, $limit, $cursor, $resourceTypes, $query,
            $dateFrom, $dateTo, $provider, $facility, $code, $source,
            $reviewStatus, $updatedAfter, $updatedBefore, $medicationCategories,
        )->toArray();
    }
}
