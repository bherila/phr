<?php

namespace App\Services\AgentApi\Client;

use Bherila\McpLaravelBridge\Http\AgentApiTransport;

/**
 * Typed data-access boundary for the reusable v1 REST read surface.
 * MCP tools delegate here; this class intentionally knows routes, not models.
 */
final class AgentApiReadDao
{
    public function __construct(private readonly AgentApiTransport $transport) {}

    public function capabilities(): AgentApiPayload
    {
        return $this->get('capabilities', [], ['api_version', 'scopes', 'operations']);
    }

    public function identity(): AgentApiPayload
    {
        return $this->get('me', [], ['identity', 'scopes']);
    }

    public function patients(
        int $limit = 25,
        ?string $cursor = null,
        ?string $updatedAfter = null,
        ?string $updatedBefore = null,
        string $archived = 'include',
        ?string $name = null,
        ?string $birthDate = null,
    ): AgentApiPayload {
        return $this->page('patients', compact('limit', 'cursor', 'name') + [
            'updated_after' => $updatedAfter,
            'updated_before' => $updatedBefore,
            'archived' => $archived,
            'birth_date' => $birthDate,
        ]);
    }

    public function patient(int $patientId): AgentApiPayload
    {
        return $this->item("patients/{$patientId}");
    }

    /**
     * @param  list<string>|null  $resourceTypes
     * @param  list<string>|null  $medicationCategories
     */
    public function records(
        int $patientId,
        string $view,
        int $limit = 25,
        ?string $cursor = null,
        ?array $resourceTypes = null,
        ?string $query = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?string $provider = null,
        ?string $facility = null,
        ?string $code = null,
        ?string $source = null,
        ?string $reviewStatus = null,
        ?string $updatedAfter = null,
        ?string $updatedBefore = null,
        ?array $medicationCategories = null,
    ): AgentApiPayload {
        $operation = $view === 'timeline' ? 'timeline' : 'records/search';

        return $this->page("patients/{$patientId}/{$operation}", [
            'limit' => $limit, 'cursor' => $cursor, 'resource_type' => $resourceTypes,
            'q' => $query, 'date_from' => $dateFrom, 'date_to' => $dateTo,
            'provider' => $provider, 'facility' => $facility, 'code' => $code,
            'source' => $source, 'review_status' => $reviewStatus,
            'updated_after' => $updatedAfter, 'updated_before' => $updatedBefore,
            'medication_category' => $medicationCategories,
        ]);
    }

    /** @param list<string>|null $resourceTypes */
    public function changes(
        int $patientId,
        int $limit = 25,
        ?string $cursor = null,
        ?array $resourceTypes = null,
        ?string $updatedAfter = null,
        ?string $watermark = null,
    ): AgentApiPayload {
        return $this->page("patients/{$patientId}/changes", [
            'limit' => $limit,
            'cursor' => $cursor,
            'resource_type' => $resourceTypes,
            'updated_after' => $updatedAfter,
            'watermark' => $watermark,
        ]);
    }

    /** @param array<string, scalar|list<string>|null> $filters  type-specific filters, such as the fill filters or a list of medication categories */
    public function clinicalRecords(
        int $patientId,
        string $resource,
        int $limit = 25,
        ?string $cursor = null,
        ?string $updatedAfter = null,
        ?string $updatedBefore = null,
        ?string $importSource = null,
        ?int $sourceDocumentId = null,
        ?string $archived = null,
        array $filters = [],
    ): AgentApiPayload {
        return $this->page("patients/{$patientId}/{$resource}", [
            'limit' => $limit, 'cursor' => $cursor,
            'updated_after' => $updatedAfter, 'updated_before' => $updatedBefore,
            'import_source' => $importSource, 'source_document_id' => $sourceDocumentId,
            'archived' => $archived,
            ...$filters,
        ]);
    }

    public function ndcLookup(string $ndc): AgentApiPayload
    {
        return $this->get('ndc/lookup', ['ndc' => $ndc], ['status', 'input', 'selected', 'candidates']);
    }

    /**
     * @param  array<string, string|null>  $criteria
     */
    public function ndcSearch(array $criteria): AgentApiPayload
    {
        return $this->get('ndc/search', $criteria, ['status', 'candidates']);
    }

    public function ndcLabel(?string $ndc10, ?string $splSetId): AgentApiPayload
    {
        return $this->get('ndc/label', array_filter(['ndc_10' => $ndc10, 'spl_set_id' => $splSetId], static fn (?string $v): bool => $v !== null), ['status', 'sections']);
    }

    public function clinicalRecord(int $patientId, string $resource, int $recordId): AgentApiPayload
    {
        return $this->item("patients/{$patientId}/{$resource}/{$recordId}", ['resource_type', 'patient_id', 'data']);
    }

    /** @param list<string> $externalIds */
    public function resolveClinicalRecords(int $patientId, string $resource, array $externalIds): AgentApiPayload
    {
        return AgentApiPayload::resolution($this->transport->send(
            'POST',
            "patients/{$patientId}/{$resource}/resolve",
            json: ['external_ids' => $externalIds],
        ));
    }

    public function eobs(
        int $patientId,
        int $limit = 25,
        ?string $cursor = null,
        ?string $updatedAfter = null,
        ?string $updatedBefore = null,
        ?string $importSource = null,
        ?int $sourceDocumentId = null,
        ?string $claimType = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
    ): AgentApiPayload {
        return $this->page("patients/{$patientId}/eobs", [
            'limit' => $limit, 'cursor' => $cursor,
            'updated_after' => $updatedAfter, 'updated_before' => $updatedBefore,
            'import_source' => $importSource, 'source_document_id' => $sourceDocumentId,
            'claim_type' => $claimType, 'date_from' => $dateFrom, 'date_to' => $dateTo,
        ]);
    }

    public function eob(int $patientId, int $eobId): AgentApiPayload
    {
        return $this->item("patients/{$patientId}/eobs/{$eobId}", ['resource_type', 'patient_id', 'data']);
    }

    public function eobLines(
        int $patientId,
        int $eobId,
        int $limit = 25,
        ?string $cursor = null,
        ?string $updatedAfter = null,
        ?string $updatedBefore = null,
    ): AgentApiPayload {
        return $this->page("patients/{$patientId}/eobs/{$eobId}/lines", [
            'limit' => $limit,
            'cursor' => $cursor,
            'updated_after' => $updatedAfter,
            'updated_before' => $updatedBefore,
        ]);
    }

    public function eobLine(int $patientId, int $eobId, int $lineId): AgentApiPayload
    {
        return $this->item("patients/{$patientId}/eobs/{$eobId}/lines/{$lineId}", ['resource_type', 'patient_id', 'data']);
    }

    public function evidenceLinks(
        int $patientId,
        string $resourceType,
        int $resourceId,
        int $limit = 25,
        ?string $cursor = null,
    ): AgentApiPayload {
        return $this->page("patients/{$patientId}/evidence-links", [
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'limit' => $limit,
            'cursor' => $cursor,
        ]);
    }

    public function officeVisitStay(int $patientId, int $visitId, ?string $group = null, int $limit = 10, ?string $cursor = null): AgentApiPayload
    {
        return $this->get("patients/{$patientId}/office-visits/{$visitId}/stay", [
            'group' => $group,
            'limit' => $limit,
            'cursor' => $cursor,
        ], ['resource_type', 'patient_id', 'data']);
    }

    public function officeVisitSummary(int $patientId, int $visitId): AgentApiPayload
    {
        return $this->get("patients/{$patientId}/office-visits/{$visitId}/summary", [], ['resource_type', 'patient_id', 'data']);
    }

    /** @param  list<string>|null  $types */
    public function officeVisitLinkSuggestions(
        int $patientId,
        int $visitId,
        int $marginDays = 0,
        ?array $types = null,
        ?string $list = null,
        int $limit = 50,
        ?string $cursor = null,
    ): AgentApiPayload {
        return $this->get("patients/{$patientId}/office-visits/{$visitId}/link-suggestions", [
            'margin_days' => $marginDays,
            'types' => $types,
            'list' => $list,
            'limit' => $limit,
            'cursor' => $cursor,
        ], ['resource_type', 'patient_id', 'data']);
    }

    public function documents(
        int $patientId,
        int $limit = 25,
        ?string $cursor = null,
        ?string $updatedAfter = null,
        ?string $updatedBefore = null,
        ?string $documentType = null,
        ?string $source = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?string $tag = null,
        ?string $reviewStatus = null,
    ): AgentApiPayload {
        return $this->page("patients/{$patientId}/documents", [
            'limit' => $limit, 'cursor' => $cursor,
            'updated_after' => $updatedAfter, 'updated_before' => $updatedBefore,
            'document_type' => $documentType, 'source' => $source,
            'date_from' => $dateFrom, 'date_to' => $dateTo, 'tag' => $tag,
            'review_status' => $reviewStatus,
        ]);
    }

    public function document(int $patientId, int $documentId): AgentApiPayload
    {
        return $this->item("patients/{$patientId}/documents/{$documentId}", ['resource_type', 'patient_id', 'data']);
    }

    public function documentContent(int $patientId, int $documentId, int $offset = 0, ?int $maxChars = null): AgentApiPayload
    {
        return AgentApiPayload::item($this->transport->send(
            'GET',
            "patients/{$patientId}/documents/{$documentId}/content",
            AgentApiQuery::present(['offset' => $offset, 'max_chars' => $maxChars]),
        ), ['resource_type', 'patient_id', 'data']);
    }

    public function documentDownloadAccess(int $patientId, int $documentId): AgentApiPayload
    {
        $response = $this->transport->send('POST', "patients/{$patientId}/documents/{$documentId}/download-access");

        return AgentApiPayload::from($response, ['document_id', 'expires_at', 'download_url']);
    }

    public function dicomStudies(
        int $patientId,
        int $limit = 25,
        ?string $cursor = null,
        ?string $updatedAfter = null,
        ?string $updatedBefore = null,
        ?string $modality = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
    ): AgentApiPayload {
        return $this->page("patients/{$patientId}/dicom/studies", [
            'limit' => $limit,
            'cursor' => $cursor,
            'updated_after' => $updatedAfter,
            'updated_before' => $updatedBefore,
            'modality' => $modality,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
        ]);
    }

    public function dicomStudy(int $patientId, int $studyId): AgentApiPayload
    {
        return $this->item("patients/{$patientId}/dicom/studies/{$studyId}", ['resource_type', 'patient_id', 'data']);
    }

    public function dicomSeries(
        int $patientId,
        int $studyId,
        int $limit = 25,
        ?string $cursor = null,
        ?string $updatedAfter = null,
        ?string $updatedBefore = null,
        ?string $modality = null,
    ): AgentApiPayload {
        return $this->page("patients/{$patientId}/dicom/studies/{$studyId}/series", [
            'limit' => $limit,
            'cursor' => $cursor,
            'updated_after' => $updatedAfter,
            'updated_before' => $updatedBefore,
            'modality' => $modality,
        ]);
    }

    public function reconciliationPreview(int $patientId, string $reconciliation): AgentApiPayload
    {
        return AgentApiPayload::item($this->transport->send(
            'GET',
            "patients/{$patientId}/reconciliations/{$reconciliation}/preview",
        ), ['resource_type', 'patient_id', 'data']);
    }

    public function exports(int $patientId, int $limit = 25, ?string $cursor = null, ?string $updatedAfter = null, ?string $updatedBefore = null): AgentApiPayload
    {
        return $this->page("patients/{$patientId}/exports", compact('limit', 'cursor') + [
            'updated_after' => $updatedAfter,
            'updated_before' => $updatedBefore,
        ]);
    }

    public function nativeBackups(int $patientId, int $limit = 25, ?string $cursor = null, ?string $updatedAfter = null, ?string $updatedBefore = null): AgentApiPayload
    {
        return $this->page("patients/{$patientId}/native-backups", compact('limit', 'cursor') + [
            'updated_after' => $updatedAfter,
            'updated_before' => $updatedBefore,
        ]);
    }

    public function exportDownloadAccess(int $patientId, int $exportId): AgentApiPayload
    {
        return AgentApiPayload::from($this->transport->send('POST', "patients/{$patientId}/exports/{$exportId}/download-access"), ['resource_type', 'patient_id', 'id', 'expires_at', 'download_url']);
    }

    public function nativeBackupDownloadAccess(int $patientId, int $backupId): AgentApiPayload
    {
        return AgentApiPayload::from($this->transport->send('POST', "patients/{$patientId}/native-backups/{$backupId}/download-access"), ['resource_type', 'patient_id', 'id', 'expires_at', 'download_url']);
    }

    public function imports(
        int $patientId,
        int $limit = 25,
        ?string $cursor = null,
        ?string $status = null,
    ): AgentImportPayload {
        return AgentImportPayload::page($this->transport->send(
            'GET',
            "patients/{$patientId}/imports",
            AgentApiQuery::present(compact('limit', 'cursor', 'status')),
        ));
    }

    public function import(int $patientId, int $importId): AgentImportPayload
    {
        return AgentImportPayload::item($this->transport->send(
            'GET',
            "patients/{$patientId}/imports/{$importId}",
        ));
    }

    public function healthLogEntries(
        int $patientId,
        int $healthLogId,
        int $limit = 25,
        ?string $cursor = null,
        ?string $updatedAfter = null,
        ?string $updatedBefore = null,
        ?string $occurredAfter = null,
        ?string $occurredBefore = null,
    ): AgentApiPayload {
        return $this->page("patients/{$patientId}/health-logs/{$healthLogId}/entries", [
            'limit' => $limit,
            'cursor' => $cursor,
            'updated_after' => $updatedAfter,
            'updated_before' => $updatedBefore,
            'occurred_after' => $occurredAfter,
            'occurred_before' => $occurredBefore,
        ]);
    }

    public function healthLogEntry(int $patientId, int $healthLogId, int $entryId): AgentApiPayload
    {
        return $this->item(
            "patients/{$patientId}/health-logs/{$healthLogId}/entries/{$entryId}",
            ['resource_type', 'patient_id', 'health_log_id', 'data'],
        );
    }

    public function labTrends(int $patientId): AgentApiPayload
    {
        return $this->get("patients/{$patientId}/lab-trends", [], ['resource_type', 'patient_id', 'data']);
    }

    public function labTrend(int $patientId, string $test, int $limit): AgentApiPayload
    {
        return $this->get("patients/{$patientId}/lab-trends/{$test}", ['limit' => $limit], ['resource_type', 'patient_id', 'data']);
    }

    public function labPanel(int $patientId, string $panel, int $limit): AgentApiPayload
    {
        return $this->get("patients/{$patientId}/lab-panels/{$panel}", ['limit' => $limit], ['resource_type', 'patient_id', 'data']);
    }

    public function reminders(int $patientId, bool $includeHidden = false): AgentApiPayload
    {
        return $this->get("patients/{$patientId}/reminders", [
            'include_hidden' => $includeHidden,
        ], ['resource_type', 'patient_id', 'as_of', 'data']);
    }

    public function respiratoryEvents(
        int $patientId,
        int $limit = 25,
        ?string $cursor = null,
        ?string $updatedAfter = null,
        ?string $updatedBefore = null,
        ?string $occurredAfter = null,
        ?string $occurredBefore = null,
        ?string $eventType = null,
        bool $includeFalsePositives = false,
    ): AgentApiPayload {
        return $this->page("patients/{$patientId}/respiratory-events", [
            'limit' => $limit,
            'cursor' => $cursor,
            'updated_after' => $updatedAfter,
            'updated_before' => $updatedBefore,
            'occurred_after' => $occurredAfter,
            'occurred_before' => $occurredBefore,
            'event_type' => $eventType,
            'include_false_positives' => $includeFalsePositives,
        ]);
    }

    /**
     * @param  array<string, scalar|list<scalar>|null>  $query
     * @param  list<string>  $required
     */
    private function get(string $path, array $query, array $required): AgentApiPayload
    {
        return AgentApiPayload::from(
            $this->transport->send('GET', $path, AgentApiQuery::present($query)),
            $required,
        );
    }

    /** @param array<string, scalar|list<scalar>|null> $query */
    private function page(string $path, array $query): AgentApiPayload
    {
        return AgentApiPayload::page(
            $this->transport->send('GET', $path, AgentApiQuery::present($query)),
        );
    }

    /** @param list<string> $required */
    private function item(string $path, array $required = ['data']): AgentApiPayload
    {
        return AgentApiPayload::item($this->transport->send('GET', $path), $required);
    }
}
