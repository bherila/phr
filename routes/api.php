<?php

use App\Http\Controllers\Api\DevicePairingExchangeController;
use App\Http\Controllers\Api\UserAiConfigurationController;
use App\Http\Controllers\Api\UserAiExecutionModeController;
use App\Http\Controllers\Api\UserAiModelsController;
use App\Http\Controllers\Api\UserConnectedAppsController;
use App\Http\Controllers\Api\UserDeviceController;
use App\Http\Controllers\Api\UserDisplayPreferencesController;
use App\Http\Controllers\Api\V1\AgentClinicalReadController;
use App\Http\Controllers\Api\V1\AgentClinicalWriteController;
use App\Http\Controllers\Api\V1\AgentDicomController;
use App\Http\Controllers\Api\V1\AgentDicomUploadController;
use App\Http\Controllers\Api\V1\AgentDiscoveryController;
use App\Http\Controllers\Api\V1\AgentDocumentController;
use App\Http\Controllers\Api\V1\AgentDocumentUploadController;
use App\Http\Controllers\Api\V1\AgentEncounterController;
use App\Http\Controllers\Api\V1\AgentEobController;
use App\Http\Controllers\Api\V1\AgentEpisodeController;
use App\Http\Controllers\Api\V1\AgentEvidenceController;
use App\Http\Controllers\Api\V1\AgentExportController;
use App\Http\Controllers\Api\V1\AgentFillDuplicateController;
use App\Http\Controllers\Api\V1\AgentFillEobLinkController;
use App\Http\Controllers\Api\V1\AgentHealthLogController;
use App\Http\Controllers\Api\V1\AgentImportController;
use App\Http\Controllers\Api\V1\AgentLabTrendController;
use App\Http\Controllers\Api\V1\AgentMcpController;
use App\Http\Controllers\Api\V1\AgentMedicationFillController;
use App\Http\Controllers\Api\V1\AgentNdcController;
use App\Http\Controllers\Api\V1\AgentPatientController;
use App\Http\Controllers\Api\V1\AgentReconciliationController;
use App\Http\Controllers\Api\V1\AgentRecordRestoreController;
use App\Http\Controllers\Api\V1\AgentRecordSearchController;
use App\Http\Controllers\Api\V1\AgentReminderController;
use App\Http\Controllers\Api\V1\AgentRespiratoryEventController;
use App\Http\Controllers\Api\V1\AgentTokenController;
use App\Http\Controllers\PHR\AllergyController as PHRAllergyController;
use App\Http\Controllers\PHR\ClinicalEobController as PHRClinicalEobController;
use App\Http\Controllers\PHR\ConditionController as PHRConditionController;
use App\Http\Controllers\PHR\DICOM\DicomFileController as PHRDicomFileController;
use App\Http\Controllers\PHR\DICOM\DicomStudyController as PHRDicomStudyController;
use App\Http\Controllers\PHR\DICOM\DicomUploadController as PHRDicomUploadController;
use App\Http\Controllers\PHR\DICOM\DicomVolumeCacheController as PHRDicomVolumeCacheController;
use App\Http\Controllers\PHR\EpisodeController as PHREpisodeController;
use App\Http\Controllers\PHR\GoalController as PHRGoalController;
use App\Http\Controllers\PHR\HealthLogController as PHRHealthLogController;
use App\Http\Controllers\PHR\HealthLogEntryController as PHRHealthLogEntryController;
use App\Http\Controllers\PHR\ImmunizationController as PHRImmunizationController;
use App\Http\Controllers\PHR\LabResultController as PHRLabResultController;
use App\Http\Controllers\PHR\LabTrendController as PHRLabTrendController;
use App\Http\Controllers\PHR\MedicationController as PHRMedicationController;
use App\Http\Controllers\PHR\MedicationFillController as PHRMedicationFillController;
use App\Http\Controllers\PHR\MedicationTransitionController as PHRMedicationTransitionController;
use App\Http\Controllers\PHR\NdcController as PHRNdcController;
use App\Http\Controllers\PHR\OfficeVisitController as PHROfficeVisitController;
use App\Http\Controllers\PHR\OfficeVisitLinkController as PHROfficeVisitLinkController;
use App\Http\Controllers\PHR\OfficeVisitSummaryController as PHROfficeVisitSummaryController;
use App\Http\Controllers\PHR\PatientAccessController as PHRPatientAccessController;
use App\Http\Controllers\PHR\PatientController as PHRPatientController;
use App\Http\Controllers\PHR\PhrAiImportController;
use App\Http\Controllers\PHR\PhrDataHubController;
use App\Http\Controllers\PHR\PhrDocumentController;
use App\Http\Controllers\PHR\PhrEhiImportController;
use App\Http\Controllers\PHR\PhrExportController;
use App\Http\Controllers\PHR\PhrGenAiImportController;
use App\Http\Controllers\PHR\PhrNativeBackupController;
use App\Http\Controllers\PHR\PhrNativeRestoreController;
use App\Http\Controllers\PHR\PhrPatientDeletionController;
use App\Http\Controllers\PHR\PhrPatientSearchController;
use App\Http\Controllers\PHR\PhrReviewController;
use App\Http\Controllers\PHR\PhrStructuredImportController;
use App\Http\Controllers\PHR\ProcedureController as PHRProcedureController;
use App\Http\Controllers\PHR\RecordHistoryController as PHRRecordHistoryController;
use App\Http\Controllers\PHR\ReminderController as PHRReminderController;
use App\Http\Controllers\PHR\RespiratoryEventController as PHRRespiratoryEventController;
use App\Http\Controllers\PHR\SinusEnrollmentController as PHRSinusEnrollmentController;
use App\Http\Controllers\PHR\SinusEventFeedbackController as PHRSinusEventFeedbackController;
use App\Http\Controllers\PHR\SinusSettingsController as PHRSinusSettingsController;
use App\Http\Controllers\PHR\StorageSettingsController;
use App\Http\Controllers\PHR\VitalController as PHRVitalController;
use App\Http\Middleware\AuditAgentApiRequest;
use App\Http\Middleware\AuthenticateWebOrMcpRequest;
use App\Http\Middleware\EnsureOAuthUserCanLogin;
use App\Http\Middleware\ExpectAnyOAuthResource;
use App\Http\Middleware\GenAiRestHttpSecurityMiddleware;
use App\Http\Middleware\PreventAgentApiResponseCaching;
use App\Services\PHR\Encounters\PhrEncounterLinks;
use App\Services\PHR\Reminders\PhrReminderService;
use App\Support\AgentApi\AgentClinicalResourceCatalog;
use App\Support\AgentApi\AgentRecordSearchCatalog;
use Bherila\GenAiLaravel\Mcp\Http\AttachmentController as GenAiAttachmentController;
use Bherila\GenAiLaravel\Mcp\Http\McpApiController as GenAiMcpApiController;
use Bherila\McpLaravelBridge\Http\GateOperation;
use Bherila\McpLaravelBridge\Http\McpHttpSecurityMiddleware;
use BWH\Auth\Http\Middleware\ExpectOAuthResource;
use Illuminate\Support\Facades\Route;

// The agent API contract, with this installation's server and OAuth URLs.
Route::get('/openapi.json', [AgentDiscoveryController::class, 'openApi'])
    ->middleware('throttle:60,1')
    ->name('agent-api.openapi');

Route::prefix('v1')->name('agent-api.v1.')->group(function (): void {
    Route::operation('capabilities.get', [AgentDiscoveryController::class, 'capabilities'])
        ->middleware('throttle:60,1');
    Route::options('/mcp', AgentMcpController::class)
        ->middleware([McpHttpSecurityMiddleware::class, 'throttle:60,1'])
        ->name('mcp.options');

    // The PUT of a signed document upload. The URL is the credential: signed, short-lived
    // and good for one upload of the declared type and size, which only stages bytes
    // (no document exists until the OAuth-authenticated documents.upload_finalize).
    // It is deliberately not an OAuth route: the sandbox that holds the file rarely
    // holds the token, and a bearer-less URL can do nothing the session did not declare.
    Route::put('/document-uploads/{upload}', [AgentDocumentUploadController::class, 'receive'])
        ->whereAlphaNumeric('upload')
        ->middleware(['throttle:60,1', 'signed', PreventAgentApiResponseCaching::class])
        ->name('document-uploads.receive');

    // The MCP endpoint is a protected resource of its own (RFC 9728 section 3.3):
    // its credentials are bound to APP_URL/api/v1/mcp and refused at every REST
    // route, and REST credentials are refused here.
    Route::middleware([
        ExpectOAuthResource::class.':mcp',
        'auth:api',
        AuditAgentApiRequest::class,
        EnsureOAuthUserCanLogin::class,
        PreventAgentApiResponseCaching::class,
    ])->group(function (): void {
        Route::operation('mcp.exchange', AgentMcpController::class)
            ->middleware(McpHttpSecurityMiddleware::class)
            ->middleware('throttle:agent-api')
            ->middleware('genai.mcp.auth');
        Route::operation('mcp.session.delete', AgentMcpController::class)
            ->middleware(McpHttpSecurityMiddleware::class)
            ->middleware('throttle:agent-api')
            ->middleware('genai.mcp.auth');
    });

    // The REST routes an MCP tool hands to its client to call directly with the
    // connection's own credential: OAuth-bound file downloads, DICOM instances
    // too large for an MCP message, and self-revocation. They accept a REST or
    // an MCP credential; every other REST route refuses MCP credentials.
    Route::middleware([
        ExpectAnyOAuthResource::class.':rest,mcp',
        'auth:api',
        AuditAgentApiRequest::class,
        EnsureOAuthUserCanLogin::class,
        PreventAgentApiResponseCaching::class,
    ])->group(function (): void {
        // Self-revocation is deliberately outside the ordinary traffic bucket. A
        // saturated API limit must never prevent a client from disconnecting.
        Route::operation('oauth.disconnect', [AgentTokenController::class, 'destroy']);
        Route::operation('oauth.consent.revoke', [AgentTokenController::class, 'revokeConsent']);
        Route::operation('oauth.patient_consent.revoke', [AgentTokenController::class, 'revokePatientConsent'])
            ->whereUuid('patient_public_id');

        Route::operation('documents.download', [AgentDocumentController::class, 'file'])
            ->whereNumber(['patient', 'document'])->middleware(['throttle:agent-api', 'signed']);
        // These signed artifact URLs are returned by download-access operations;
        // they reuse those requirements without adding public contract paths.
        Route::get('/patients/{patient}/exports/{export}/file', [AgentExportController::class, 'exportFile'])
            ->whereNumber(['patient', 'export'])->middleware(['throttle:agent-api', 'signed'])
            ->middleware(GateOperation::class.':exports.download_access.create')->name('exports.file');
        Route::get('/patients/{patient}/native-backups/{backup}/file', [AgentExportController::class, 'backupFile'])
            ->whereNumber(['patient', 'backup'])->middleware(['throttle:agent-api', 'signed'])
            ->middleware(GateOperation::class.':native_backups.download_access.create')->name('native-backups.file');
        Route::operation('dicom_uploads.upload_file', [AgentDicomUploadController::class, 'storeFile'])
            ->whereNumber(['patient', 'upload'])->middleware('throttle:agent-api');
    });

    // Every other /api/v1 route accepts only credentials bound to the REST
    // resource, APP_URL/api/v1 (an omitted `resource` is taken as this one).
    Route::middleware([
        ExpectOAuthResource::class.':rest',
        'auth:api',
        AuditAgentApiRequest::class,
        EnsureOAuthUserCanLogin::class,
        PreventAgentApiResponseCaching::class,
    ])->group(function (): void {
        Route::operation('identity.get', [AgentDiscoveryController::class, 'me'])
            ->middleware('throttle:agent-api');

        Route::operation('patients.list', [AgentPatientController::class, 'index'])
            ->middleware('throttle:agent-api');
        Route::operation('patients.create', [AgentPatientController::class, 'store'])
            ->middleware('throttle:agent-api');
        Route::operation('patients.get', [AgentPatientController::class, 'show'])
            ->whereNumber('patient')
            ->middleware('throttle:agent-api');
        // Deleting a patient stays the browser's owner-only workflow.
        Route::operation('patients.update', [AgentPatientController::class, 'update'])
            ->whereNumber('patient')
            ->middleware('throttle:agent-api');

        Route::operation('records.search', [AgentRecordSearchController::class, 'search'])
            ->whereNumber('patient')
            ->middleware('throttle:agent-api');
        Route::operation('timeline.list', [AgentRecordSearchController::class, 'timeline'])
            ->whereNumber('patient')
            ->middleware('throttle:agent-api');
        Route::operation('changes.list', [AgentRecordSearchController::class, 'changes'])
            ->whereNumber('patient')
            ->middleware('throttle:agent-api');
        // The same lab test from every lab, in one unit, computed from the record; read-only.
        Route::operation('lab_trends.list', [AgentLabTrendController::class, 'index'])
            ->whereNumber('patient')
            ->middleware('throttle:agent-api');
        Route::operation('lab_trends.get', [AgentLabTrendController::class, 'show'])
            ->whereNumber('patient')
            ->where('test', '[a-z][a-z0-9_]{0,63}|[0-9]{1,18}')
            ->middleware('throttle:agent-api');
        Route::operation('lab_panels.get', [AgentLabTrendController::class, 'panel'])
            ->whereNumber('patient')
            ->where('panel', '[a-z]+')
            ->middleware('throttle:agent-api');
        // What is coming up (#491), computed from the record; read-only.
        Route::operation('reminders.list', [AgentReminderController::class, 'index'])
            ->whereNumber('patient')
            ->middleware('throttle:agent-api');
        // Undo a delete (#468), under the delete scope of the record's type.
        Route::operation('records.restore', [AgentRecordRestoreController::class, 'restore'])
            ->whereNumber('patient')
            ->middleware('throttle:agent-api');

        Route::operation('eobs.list', [AgentEvidenceController::class, 'eobs'])
            ->whereNumber('patient')->middleware('throttle:agent-api');
        Route::operation('eobs.get', [AgentEvidenceController::class, 'eob'])
            ->whereNumber(['patient', 'eob'])->middleware('throttle:agent-api');
        Route::operation('eob_lines.list', [AgentEvidenceController::class, 'eobLines'])
            ->whereNumber(['patient', 'eob'])->middleware('throttle:agent-api');
        Route::operation('eob_lines.get', [AgentEvidenceController::class, 'eobLine'])
            ->whereNumber(['patient', 'eob', 'line'])->middleware('throttle:agent-api');
        Route::operation('evidence.links', [AgentEvidenceController::class, 'links'])
            ->whereNumber('patient')->middleware('throttle:agent-api');

        Route::operation('documents.list', [AgentDocumentController::class, 'index'])
            ->whereNumber('patient')->middleware('throttle:agent-api');
        Route::operation('documents.upload', [AgentDocumentController::class, 'store'])
            ->whereNumber('patient')->middleware('throttle:agent-api');
        Route::operation('documents.create_text', [AgentDocumentController::class, 'createText'])
            ->whereNumber('patient')->middleware('throttle:agent-api');
        Route::operation('documents.get', [AgentDocumentController::class, 'show'])
            ->whereNumber(['patient', 'document'])->middleware('throttle:agent-api');
        Route::operation('documents.download_access.create', [AgentDocumentController::class, 'createDownloadAccess'])
            ->whereNumber(['patient', 'document'])->middleware('throttle:agent-api');
        Route::operation('documents.content.get', [AgentDocumentController::class, 'content'])
            ->whereNumber(['patient', 'document'])->middleware('throttle:agent-api');
        Route::operation('documents.update', [AgentDocumentController::class, 'update'])
            ->whereNumber(['patient', 'document'])->middleware('throttle:agent-api');
        Route::operation('documents.delete', [AgentDocumentController::class, 'destroy'])
            ->whereNumber(['patient', 'document'])->middleware('throttle:agent-api');
        Route::operation('documents.upload_access_create', [AgentDocumentUploadController::class, 'open'])
            ->whereNumber('patient')->middleware('throttle:agent-api');
        Route::operation('documents.upload_finalize', [AgentDocumentUploadController::class, 'finalize'])
            ->whereNumber('patient')->whereAlphaNumeric('upload')->middleware('throttle:agent-api');
        Route::operation('documents.upload_cancel', [AgentDocumentUploadController::class, 'cancel'])
            ->whereNumber('patient')->whereAlphaNumeric('upload')->middleware('throttle:agent-api');

        Route::operation('eobs.import', [AgentEobController::class, 'import'])
            ->whereNumber('patient')->middleware('throttle:agent-api');
        Route::operation('eobs.upsert', [AgentEobController::class, 'upsert'])
            ->whereNumber('patient')->middleware('throttle:agent-api');
        Route::operation('eobs.update', [AgentEobController::class, 'update'])
            ->whereNumber(['patient', 'eob'])->middleware('throttle:agent-api');
        // The browser's soft delete (#444), under clinical:delete like every clinical delete.
        Route::operation('eobs.delete', [AgentEobController::class, 'destroy'])
            ->whereNumber(['patient', 'eob'])->middleware('throttle:agent-api');

        Route::operation('medication_fills.resolve_duplicate', [AgentFillDuplicateController::class, 'resolve'])
            ->whereNumber(['patient', 'fill'])->middleware('throttle:agent-api');
        Route::operation('medication_fills.answer_eob_link', [AgentFillEobLinkController::class, 'answer'])
            ->whereNumber(['patient', 'fill'])->middleware('throttle:agent-api');

        // The records made during an encounter (#411).
        Route::operation('office_visits.link_record', [AgentEncounterController::class, 'link'])
            ->whereNumber(['patient', 'visit'])->middleware('throttle:agent-api');
        Route::operation('office_visits.unlink_record', [AgentEncounterController::class, 'unlink'])
            ->whereNumber(['patient', 'visit', 'record'])->whereIn('type', ['document', 'lab-result', 'vital', 'medication', 'procedure'])
            ->middleware('throttle:agent-api');
        Route::operation('office_visits.get_stay', [AgentEncounterController::class, 'stay'])
            ->whereNumber(['patient', 'visit'])->middleware('throttle:agent-api');
        // The visit's or stay's summary for a primary care doctor (#493).
        Route::operation('office_visits.summary', [AgentEncounterController::class, 'summary'])
            ->whereNumber(['patient', 'visit'])->middleware('throttle:agent-api');
        // Suggest the records dated inside a stay, and link those the person confirms (#450).
        Route::operation('office_visits.suggest_links', [AgentEncounterController::class, 'suggest'])
            ->whereNumber(['patient', 'visit'])->middleware('throttle:agent-api');
        Route::operation('office_visits.link_records', [AgentEncounterController::class, 'linkMany'])
            ->whereNumber(['patient', 'visit'])->middleware('throttle:agent-api');

        // The encounters grouped under an episode of care (#415).
        Route::operation('episodes.link_encounter', [AgentEpisodeController::class, 'link'])
            ->whereNumber(['patient', 'episode'])->middleware('throttle:agent-api');
        Route::operation('episodes.unlink_encounter', [AgentEpisodeController::class, 'unlink'])
            ->whereNumber(['patient', 'episode', 'visit'])->middleware('throttle:agent-api');

        Route::operation('imports.list', [AgentImportController::class, 'index'])
            ->whereNumber('patient')->middleware('throttle:agent-api');
        Route::operation('imports.create', [AgentImportController::class, 'store'])
            ->whereNumber('patient')->middleware('throttle:agent-api');
        Route::operation('imports.get', [AgentImportController::class, 'show'])
            ->whereNumber(['patient', 'import'])->middleware('throttle:agent-api');
        Route::operation('imports.retry', [AgentImportController::class, 'retry'])
            ->whereNumber(['patient', 'import'])->middleware('throttle:agent-api');
        Route::operation('imports.review', [AgentImportController::class, 'review'])
            ->whereNumber(['patient', 'import', 'result'])->middleware('throttle:agent-api');

        Route::operation('reconciliations.preview', [AgentReconciliationController::class, 'preview'])
            ->whereNumber('patient')->middleware('throttle:agent-api');
        Route::operation('reconciliations.apply', [AgentReconciliationController::class, 'apply'])
            ->whereNumber('patient')->middleware('throttle:agent-api');

        Route::operation('exports.list', [AgentExportController::class, 'exportsIndex'])
            ->whereNumber('patient')->middleware('throttle:agent-api');
        Route::operation('exports.create', [AgentExportController::class, 'exportsStore'])
            ->whereNumber('patient')->middleware('throttle:agent-api');
        Route::operation('exports.download_access.create', [AgentExportController::class, 'exportDownloadAccess'])
            ->whereNumber(['patient', 'export'])->middleware('throttle:agent-api');
        Route::operation('native_backups.list', [AgentExportController::class, 'backupsIndex'])
            ->whereNumber('patient')->middleware('throttle:agent-api');
        Route::operation('native_backups.create', [AgentExportController::class, 'backupsStore'])
            ->whereNumber('patient')->middleware('throttle:agent-api');
        Route::operation('native_backups.download_access.create', [AgentExportController::class, 'backupDownloadAccess'])
            ->whereNumber(['patient', 'backup'])->middleware('throttle:agent-api');

        Route::operation('health_logs.create', [AgentHealthLogController::class, 'store'])
            ->whereNumber('patient')->middleware('throttle:agent-api');
        Route::operation('health_log_entries.list', [AgentHealthLogController::class, 'entries'])
            ->whereNumber(['patient', 'healthLog'])->middleware('throttle:agent-api');
        Route::operation('health_log_entries.append', [AgentHealthLogController::class, 'append'])
            ->whereNumber(['patient', 'healthLog'])->middleware('throttle:agent-api');
        Route::operation('health_log_entries.get', [AgentHealthLogController::class, 'entry'])
            ->whereNumber(['patient', 'healthLog', 'entry'])->middleware('throttle:agent-api');
        Route::operation('health_log_entries.update', [AgentHealthLogController::class, 'updateEntry'])
            ->whereNumber(['patient', 'healthLog', 'entry'])->middleware('throttle:agent-api');
        Route::operation('health_log_entries.delete', [AgentHealthLogController::class, 'destroyEntry'])
            ->whereNumber(['patient', 'healthLog', 'entry'])->middleware('throttle:agent-api');
        Route::operation('health_logs.update', [AgentHealthLogController::class, 'update'])
            ->whereNumber(['patient', 'healthLog'])->middleware('throttle:agent-api');
        Route::operation('health_logs.delete', [AgentHealthLogController::class, 'destroy'])
            ->whereNumber(['patient', 'healthLog'])->middleware('throttle:agent-api');
        Route::operation('respiratory_events.list', [AgentRespiratoryEventController::class, 'index'])
            ->whereNumber('patient')->middleware('throttle:agent-api');
        Route::operation('respiratory_events.ingest', [AgentRespiratoryEventController::class, 'batch'])
            ->whereNumber('patient')->middleware('throttle:agent-api');
        Route::operation('respiratory_events.delete', [AgentRespiratoryEventController::class, 'destroyBatch'])
            ->whereNumber('patient')->middleware('throttle:agent-api');

        // DICOM metadata remains bounded; file bytes are sent one-at-a-time to a
        // short-lived upload session and are never returned by these endpoints.
        Route::operation('dicom_studies.list', [AgentDicomController::class, 'index'])
            ->whereNumber('patient')->middleware('throttle:agent-api');
        Route::operation('dicom_studies.get', [AgentDicomController::class, 'show'])
            ->whereNumber(['patient', 'study'])->middleware('throttle:agent-api');
        Route::operation('dicom_series.list', [AgentDicomController::class, 'series'])
            ->whereNumber(['patient', 'study'])->middleware('throttle:agent-api');
        Route::operation('dicom_uploads.open', [AgentDicomUploadController::class, 'open'])
            ->whereNumber('patient')->middleware('throttle:agent-api');
        Route::operation('dicom_uploads.finalize', [AgentDicomUploadController::class, 'finalize'])
            ->whereNumber(['patient', 'upload'])->middleware('throttle:agent-api');
        Route::operation('dicom_uploads.cancel', [AgentDicomUploadController::class, 'cancel'])
            ->whereNumber(['patient', 'upload'])->middleware('throttle:agent-api');

        Route::operation('ndc.lookup', [AgentNdcController::class, 'lookup'])
            ->middleware('throttle:agent-api');
        Route::operation('ndc.search', [AgentNdcController::class, 'search'])
            ->middleware('throttle:agent-api');
        Route::operation('ndc.label', [AgentNdcController::class, 'label'])
            ->middleware('throttle:agent-api');

        Route::operation('clinical.list', [AgentClinicalReadController::class, 'index'])
            ->whereNumber('patient')
            ->whereIn('resource', AgentClinicalResourceCatalog::ids())
            ->middleware('throttle:agent-api');
        // Resolution answers "have I written this before?" against the caller's
        // own import source. It reads no clinical content, so it needs only the
        // read scope even though a write is what it exists to plan.
        Route::operation('clinical.resolve', [AgentClinicalReadController::class, 'resolve'])
            ->whereNumber('patient')
            ->whereIn('resource', AgentClinicalResourceCatalog::writableIds())
            ->middleware('throttle:agent-api');
        foreach (AgentClinicalResourceCatalog::writableIds() as $writableResource) {
            // A fill resolves its drug from an NDC and attaches a medication, so it has its own controller.
            Route::operation(AgentClinicalResourceCatalog::upsertOperationId($writableResource), $writableResource === 'medication-fills'
                ? [AgentMedicationFillController::class, 'upsert']
                : [AgentClinicalWriteController::class, 'upsert'])
                ->defaults('resource', $writableResource)
                ->whereNumber('patient')
                ->middleware('throttle:agent-api');
        }
        // ID-targeted patching reaches legacy and browser-created rows, needs a
        // record ID and version that only a read can supply, and returns the
        // patched resource. It therefore requires read as well as write.
        Route::operation('clinical.update', [AgentClinicalWriteController::class, 'update'])
            ->whereNumber(['patient', 'record'])
            ->whereIn('resource', AgentClinicalResourceCatalog::writableIds())
            ->middleware('throttle:agent-api');
        // Withdrawing a claim needs only write. The mutation presenter already
        // degrades to a receipt without read scope, and an upsert hands a
        // write-only client the version this precondition needs.
        Route::operation('clinical.retract', [AgentClinicalWriteController::class, 'retract'])
            ->whereNumber(['patient', 'record'])
            ->whereIn('resource', AgentClinicalResourceCatalog::writableIds())
            ->middleware('throttle:agent-api');
        // The browser's soft delete, for a record whoever wrote it. Destructive
        // access is its own scope, clinical:delete, and the record ID and version
        // come from a read, so it requires clinical:read as well.
        Route::operation('clinical.delete', [AgentClinicalWriteController::class, 'delete'])
            ->whereNumber(['patient', 'record'])
            ->whereIn('resource', AgentClinicalResourceCatalog::writableIds())
            ->middleware('throttle:agent-api');
        Route::operation('clinical.get', [AgentClinicalReadController::class, 'show'])
            ->whereNumber(['patient', 'record'])
            ->whereIn('resource', AgentClinicalResourceCatalog::ids())
            ->middleware('throttle:agent-api');
    });
});

Route::prefix('v1')->middleware([
    GenAiRestHttpSecurityMiddleware::class,
    'auth:api',
    AuditAgentApiRequest::class,
    EnsureOAuthUserCanLogin::class,
    PreventAgentApiResponseCaching::class,
    // The GenAI queue serves REST clients and MCP clients alike: an MCP claim
    // hands its client attachment URLs to download with the connection's credential.
    ExpectAnyOAuthResource::class.':rest,mcp',
    'throttle:agent-api',
])->group(function (): void {
    Route::options('/genai/{path?}', static fn () => response('', 204))
        ->where('path', '.*')
        ->name('agent-api.v1.genai.options');
    Route::operation('genai.queue_status', [GenAiMcpApiController::class, 'status'])
        ->middleware('genai.mcp.auth');
    Route::operation('genai.requests.claim', [GenAiMcpApiController::class, 'claim'])
        ->middleware('genai.mcp.auth');
    Route::operation('genai.requests.get', [GenAiMcpApiController::class, 'show'])
        ->whereUuid('requestId')
        ->middleware('genai.mcp.auth');
    Route::operation('genai.leases.renew', [GenAiMcpApiController::class, 'renew'])
        ->whereUuid('requestId')
        ->middleware('genai.mcp.auth');
    Route::operation('genai.requests.complete', [GenAiMcpApiController::class, 'complete'])
        ->whereUuid('requestId')
        ->middleware('genai.mcp.auth');
    Route::operation('genai.requests.fail', [GenAiMcpApiController::class, 'fail'])
        ->whereUuid('requestId')
        ->middleware('genai.mcp.auth');
    Route::operation('genai.attachments.download', GenAiAttachmentController::class)
        ->whereUuid(['requestId', 'attachmentId'])
        ->middleware('genai.mcp.auth');
});

// Per-user AI provider settings used by ParseImportJob via User::resolvedAiClient().
// The authenticated PHR Config screen consumes these session-protected endpoints.
Route::middleware(['web', 'auth'])->group(function (): void {
    Route::get('/admin/storage', [StorageSettingsController::class, 'show']);
    Route::put('/admin/storage', [StorageSettingsController::class, 'update']);
    Route::get('/admin/storage/users', [StorageSettingsController::class, 'users']);
    Route::get('/admin/storage/users/{user}', [StorageSettingsController::class, 'user'])->whereNumber('user');
    Route::put('/admin/storage/users/{user}', [StorageSettingsController::class, 'updateUser'])->whereNumber('user');

    Route::get('/user/ai-prefs', [UserAiConfigurationController::class, 'index']);
    Route::post('/user/ai-prefs', [UserAiConfigurationController::class, 'store']);
    Route::put('/user/ai-prefs/{id}', [UserAiConfigurationController::class, 'update']);
    Route::delete('/user/ai-prefs/{id}', [UserAiConfigurationController::class, 'destroy']);
    Route::post('/user/ai-prefs/{id}/activate', [UserAiConfigurationController::class, 'activate']);
    Route::post('/user/ai-prefs/models', [UserAiModelsController::class, 'fetch']);
    Route::get('/user/ai-execution-mode', [UserAiExecutionModeController::class, 'show']);
    Route::put('/user/ai-execution-mode', [UserAiExecutionModeController::class, 'update']);
    Route::put('/user/display-preferences', [UserDisplayPreferencesController::class, 'update']);
    Route::get('/ndc/lookup', [PHRNdcController::class, 'lookup'])->middleware('throttle:phr-ndc')->name('ndc.lookup');
    Route::get('/ndc/search', [PHRNdcController::class, 'search'])->middleware('throttle:phr-ndc')->name('ndc.search');
    Route::get('/ndc/label', [PHRNdcController::class, 'label'])->middleware('throttle:phr-ndc')->name('ndc.label');

    // Browser-session management of OAuth consent; writes retain the web CSRF guard.
    Route::middleware(PreventAgentApiResponseCaching::class)->group(function (): void {
        Route::get('/user/connected-apps', [UserConnectedAppsController::class, 'index']);
        Route::delete('/user/connected-apps/{clientId}', [UserConnectedAppsController::class, 'destroy']);
    });

    // Device management for devices paired via /device-pairing (DevicePairingController).
    // Session-only: this never accepts a device's own bearer key, only a browser session,
    // so a stolen device key cannot be used to enumerate or revoke other devices.
    Route::get('/user/devices', [UserDeviceController::class, 'index']);
    Route::delete('/user/devices/{id}', [UserDeviceController::class, 'destroy']);
});

// Device-pairing code exchange (Sinus Sentinel companion app). No session: the
// app has no cookie jar, so this sits outside the ['web','auth'] group above —
// the code + PKCE verifier pair is its own credential. Still needs the `web`
// middleware group to be eligible for the CSRF exemption in bootstrap/app.php
// (there is nothing to exempt from a group that never checks it).
// Throttled: the response is identical for every failure mode (see
// DevicePairingExchangeController), so rate limiting is the only thing
// standing between this endpoint and code-guessing — same precedent as
// patients.access.store below.
Route::post('/device-pairing/exchange', [DevicePairingExchangeController::class, 'exchange'])
    ->middleware(['web', 'throttle:10,1'])
    ->name('device-pairing.exchange');

Route::middleware(['web', 'auth'])
    ->prefix('phr')
    ->name('phr.')
    ->group(function (): void {
        Route::get('/data-hub', [PhrDataHubController::class, 'index'])->name('data-hub.index');
        Route::get('/data-hub/deletions', [PhrPatientDeletionController::class, 'index'])->name('data-hub.deletions.index');
        Route::get('/data-hub/patients/{patient}/deletion-preview', [PhrPatientDeletionController::class, 'preview'])->whereNumber('patient')->name('data-hub.deletions.preview');
        Route::get('/data-hub/deletions/{deletion}', [PhrPatientDeletionController::class, 'show'])->whereNumber('deletion')->name('data-hub.deletions.show');
        Route::post('/data-hub/deletions/{deletion}/retry', [PhrPatientDeletionController::class, 'retry'])->whereNumber('deletion')->name('data-hub.deletions.retry');
        Route::get('/data-hub/native-restores', [PhrNativeRestoreController::class, 'index'])->name('data-hub.native-restores.index');
        Route::post('/data-hub/native-restores/uploads', [PhrNativeRestoreController::class, 'startUpload'])->middleware('throttle:10,1')->name('data-hub.native-restores.uploads.start');
        Route::post('/data-hub/native-restores/{restore}/chunks', [PhrNativeRestoreController::class, 'appendChunk'])->whereNumber('restore')->middleware('throttle:120,1')->name('data-hub.native-restores.uploads.chunk');
        Route::post('/data-hub/native-restores/{restore}/preview', [PhrNativeRestoreController::class, 'preview'])->whereNumber('restore')->name('data-hub.native-restores.preview');
        Route::get('/data-hub/native-restores/{restore}', [PhrNativeRestoreController::class, 'show'])->whereNumber('restore')->name('data-hub.native-restores.show');
        Route::post('/data-hub/native-restores/{restore}/apply', [PhrNativeRestoreController::class, 'apply'])->whereNumber('restore')->name('data-hub.native-restores.apply');
        Route::get('/patients', [PHRPatientController::class, 'index'])->name('patients.index');
        Route::get('/patients/overview', [PhrReviewController::class, 'overview'])->name('patients.overview');
        Route::post('/patients', [PHRPatientController::class, 'store'])->name('patients.store');
        Route::get('/patients/{patient}', [PHRPatientController::class, 'show'])->whereNumber('patient')->name('patients.show');
        Route::get('/patients/{patient}/search', [PhrPatientSearchController::class, 'index'])->whereNumber('patient')->name('patients.search');
        Route::get('/patients/{patient}/review', [PhrReviewController::class, 'index'])->whereNumber('patient')->name('patients.review.index');
        Route::get('/patients/{patient}/review/summary', [PhrReviewController::class, 'summary'])->whereNumber('patient')->name('patients.review.summary');
        Route::get('/patients/{patient}/review/rejected', [PhrReviewController::class, 'rejected'])->whereNumber('patient')->name('patients.review.rejected');
        // The History page (#468): what connected apps changed, and deleted records with a restore.
        Route::get('/patients/{patient}/app-changes', [PHRRecordHistoryController::class, 'changes'])->whereNumber('patient')->name('patients.app-changes.index');
        Route::get('/patients/{patient}/deleted-records', [PHRRecordHistoryController::class, 'deleted'])->whereNumber('patient')->name('patients.deleted-records.index');
        // Who opened the patient's records in PHR (#492), for the owner and managers.
        Route::get('/patients/{patient}/access-events', [PHRRecordHistoryController::class, 'access'])->whereNumber('patient')->name('patients.access-events.index');
        Route::post('/patients/{patient}/deleted-records/{type}/{record}/restore', [PHRRecordHistoryController::class, 'restore'])
            ->whereNumber(['patient', 'record'])->whereIn('type', AgentRecordSearchCatalog::ids())->name('patients.deleted-records.restore');
        // The Summary page's Upcoming panel (#491): items computed from the record, and a
        // person's snooze or dismissal of one, by its stable key.
        Route::get('/patients/{patient}/reminders', [PHRReminderController::class, 'index'])->whereNumber('patient')->name('patients.reminders.index');
        Route::put('/patients/{patient}/reminders/{key}', [PHRReminderController::class, 'update'])
            ->whereNumber('patient')->where('key', PhrReminderService::KEY_PATTERN)->name('patients.reminders.update');
        Route::delete('/patients/{patient}/reminders/{key}', [PHRReminderController::class, 'destroy'])
            ->whereNumber('patient')->where('key', PhrReminderService::KEY_PATTERN)->name('patients.reminders.destroy');
        Route::post('/patients/{patient}/review/records', [PhrReviewController::class, 'decideRecords'])->whereNumber('patient')->name('patients.review.records');
        Route::patch('/patients/{patient}', [PHRPatientController::class, 'update'])->whereNumber('patient')->name('patients.update');
        Route::delete('/patients/{patient}', [PHRPatientController::class, 'destroy'])->whereNumber('patient')->name('patients.destroy');
        Route::get('/patients/{patient}/lab-results', [PHRLabResultController::class, 'index'])->whereNumber('patient')->name('patients.lab-results.index');
        Route::post('/patients/{patient}/lab-results', [PHRLabResultController::class, 'store'])->whereNumber('patient')->name('patients.lab-results.store');
        Route::get('/patients/{patient}/lab-results/{labResult}', [PHRLabResultController::class, 'show'])->whereNumber(['patient', 'labResult'])->name('patients.lab-results.show');
        Route::patch('/patients/{patient}/lab-results/loinc-code', [PHRLabTrendController::class, 'choose'])->whereNumber('patient')->name('patients.lab-results.loinc-code');
        Route::get('/patients/{patient}/lab-trends', [PHRLabTrendController::class, 'index'])->whereNumber('patient')->name('patients.lab-trends.index');
        Route::get('/patients/{patient}/lab-trends/{test}', [PHRLabTrendController::class, 'show'])->whereNumber('patient')->where('test', '[a-z][a-z0-9_]{0,63}|[0-9]{1,18}')->name('patients.lab-trends.show');
        Route::get('/patients/{patient}/lab-panels/{panel}', [PHRLabTrendController::class, 'panel'])->whereNumber('patient')->where('panel', '[a-z]+')->name('patients.lab-panels.show');
        Route::get('/patients/{patient}/labs/{labResult}', [PHRLabResultController::class, 'showPanel'])->whereNumber(['patient', 'labResult'])->name('patients.labs.show');
        Route::patch('/patients/{patient}/lab-results/{labResult}', [PHRLabResultController::class, 'update'])->whereNumber(['patient', 'labResult'])->name('patients.lab-results.update');
        Route::delete('/patients/{patient}/lab-results/{labResult}', [PHRLabResultController::class, 'destroy'])->whereNumber(['patient', 'labResult'])->name('patients.lab-results.destroy');
        Route::patch('/patients/{patient}/lab-results/{labResult}/review', [PHRLabResultController::class, 'review'])->whereNumber(['patient', 'labResult'])->name('patients.lab-results.review');
        Route::get('/patients/{patient}/goals', [PHRGoalController::class, 'index'])->whereNumber('patient')->name('patients.goals.index');
        Route::get('/patients/{patient}/goals/choices', [PHRGoalController::class, 'choices'])->whereNumber('patient')->name('patients.goals.choices');
        Route::post('/patients/{patient}/goals', [PHRGoalController::class, 'store'])->whereNumber('patient')->name('patients.goals.store');
        Route::get('/patients/{patient}/goals/{goal}', [PHRGoalController::class, 'show'])->whereNumber(['patient', 'goal'])->name('patients.goals.show');
        Route::patch('/patients/{patient}/goals/{goal}', [PHRGoalController::class, 'update'])->whereNumber(['patient', 'goal'])->name('patients.goals.update');
        Route::delete('/patients/{patient}/goals/{goal}', [PHRGoalController::class, 'destroy'])->whereNumber(['patient', 'goal'])->name('patients.goals.destroy');

        Route::get('/patients/{patient}/vitals', [PHRVitalController::class, 'index'])->whereNumber('patient')->name('patients.vitals.index');
        Route::post('/patients/{patient}/vitals', [PHRVitalController::class, 'store'])->whereNumber('patient')->name('patients.vitals.store');
        Route::get('/patients/{patient}/vitals/trend/{metricKey}', [PHRVitalController::class, 'trend'])->whereNumber('patient')->name('patients.vitals.trend');
        Route::get('/patients/{patient}/vitals/{vital}', [PHRVitalController::class, 'show'])->whereNumber(['patient', 'vital'])->name('patients.vitals.show');
        Route::patch('/patients/{patient}/vitals/{vital}', [PHRVitalController::class, 'update'])->whereNumber(['patient', 'vital'])->name('patients.vitals.update');
        Route::delete('/patients/{patient}/vitals/{vital}', [PHRVitalController::class, 'destroy'])->whereNumber(['patient', 'vital'])->name('patients.vitals.destroy');
        Route::patch('/patients/{patient}/vitals/{vital}/review', [PHRVitalController::class, 'review'])->whereNumber(['patient', 'vital'])->name('patients.vitals.review');
        // Throttled: the handler responds identically whether or not the
        // address belongs to an account, but a rate limit keeps bulk probing
        // of the user table impractical regardless.
        Route::post('/patients/{patient}/access', [PHRPatientAccessController::class, 'store'])->whereNumber('patient')->middleware('throttle:10,1')->name('patients.access.store');
        Route::delete('/patients/{patient}/access/{access}', [PHRPatientAccessController::class, 'destroy'])->whereNumber(['patient', 'access'])->name('patients.access.destroy');
        Route::get('/patients/{patient}/office-visits', [PHROfficeVisitController::class, 'index'])->whereNumber('patient')->name('patients.office-visits.index');
        Route::post('/patients/{patient}/office-visits', [PHROfficeVisitController::class, 'store'])->whereNumber('patient')->name('patients.office-visits.store');
        Route::get('/patients/{patient}/office-visits/{visit}', [PHROfficeVisitController::class, 'show'])->whereNumber(['patient', 'visit'])->name('patients.office-visits.show');
        Route::post('/patients/{patient}/office-visits/{visit}/eobs/{eob}', [PHRClinicalEobController::class, 'linkOfficeVisit'])->whereNumber(['patient', 'visit', 'eob'])->name('patients.office-visits.eobs.store');
        Route::delete('/patients/{patient}/office-visits/{visit}/eobs/{eob}', [PHRClinicalEobController::class, 'unlinkOfficeVisit'])->whereNumber(['patient', 'visit', 'eob'])->name('patients.office-visits.eobs.destroy');
        Route::post('/patients/{patient}/office-visits/{visit}/imaging-studies/{study}', [PHROfficeVisitController::class, 'linkImagingStudy'])->whereNumber(['patient', 'visit', 'study'])->name('patients.office-visits.imaging-studies.store');
        Route::delete('/patients/{patient}/office-visits/{visit}/imaging-studies/{study}', [PHROfficeVisitController::class, 'unlinkImagingStudy'])->whereNumber(['patient', 'visit', 'study'])->name('patients.office-visits.imaging-studies.destroy');
        // Attach existing records to a visit or stay, and remove them (#449), and suggest those dated inside it (#450).
        Route::get('/patients/{patient}/office-visits/{visit}/linkable-records', [PHROfficeVisitLinkController::class, 'linkable'])->whereNumber(['patient', 'visit'])->name('patients.office-visits.linkable-records.index');
        Route::get('/patients/{patient}/office-visits/{visit}/link-suggestions', [PHROfficeVisitLinkController::class, 'suggestions'])->whereNumber(['patient', 'visit'])->name('patients.office-visits.link-suggestions.index');
        Route::post('/patients/{patient}/office-visits/{visit}/links', [PHROfficeVisitLinkController::class, 'link'])->whereNumber(['patient', 'visit'])->name('patients.office-visits.links.store');
        // The visit's or stay's summary for a primary care doctor, and its PDF (#493).
        Route::get('/patients/{patient}/office-visits/{visit}/summary', [PHROfficeVisitSummaryController::class, 'show'])->whereNumber(['patient', 'visit'])->name('patients.office-visits.summary.show');
        Route::get('/patients/{patient}/office-visits/{visit}/summary/pdf', [PHROfficeVisitSummaryController::class, 'pdf'])->whereNumber(['patient', 'visit'])->name('patients.office-visits.summary.pdf');
        Route::delete('/patients/{patient}/office-visits/{visit}/links/{type}/{record}', [PHROfficeVisitLinkController::class, 'unlink'])->whereNumber(['patient', 'visit', 'record'])->whereIn('type', PhrEncounterLinks::types())->name('patients.office-visits.links.destroy');
        Route::patch('/patients/{patient}/office-visits/{visit}', [PHROfficeVisitController::class, 'update'])->whereNumber(['patient', 'visit'])->name('patients.office-visits.update');
        Route::delete('/patients/{patient}/office-visits/{visit}', [PHROfficeVisitController::class, 'destroy'])->whereNumber(['patient', 'visit'])->name('patients.office-visits.destroy');
        Route::patch('/patients/{patient}/office-visits/{visit}/review', [PHROfficeVisitController::class, 'review'])->whereNumber(['patient', 'visit'])->name('patients.office-visits.review');
        Route::get('/patients/{patient}/episodes', [PHREpisodeController::class, 'index'])->whereNumber('patient')->name('patients.episodes.index');
        Route::post('/patients/{patient}/episodes', [PHREpisodeController::class, 'store'])->whereNumber('patient')->name('patients.episodes.store');
        Route::get('/patients/{patient}/episodes/{episode}', [PHREpisodeController::class, 'show'])->whereNumber(['patient', 'episode'])->name('patients.episodes.show');
        Route::patch('/patients/{patient}/episodes/{episode}', [PHREpisodeController::class, 'update'])->whereNumber(['patient', 'episode'])->name('patients.episodes.update');
        Route::delete('/patients/{patient}/episodes/{episode}', [PHREpisodeController::class, 'destroy'])->whereNumber(['patient', 'episode'])->name('patients.episodes.destroy');
        Route::patch('/patients/{patient}/episodes/{episode}/review', [PHREpisodeController::class, 'review'])->whereNumber(['patient', 'episode'])->name('patients.episodes.review');
        Route::get('/patients/{patient}/medications', [PHRMedicationController::class, 'index'])->whereNumber('patient')->name('patients.medications.index');
        Route::post('/patients/{patient}/medications', [PHRMedicationController::class, 'store'])->whereNumber('patient')->name('patients.medications.store');
        Route::get('/patients/{patient}/medications/{medication}', [PHRMedicationController::class, 'show'])->whereNumber(['patient', 'medication'])->name('patients.medications.show');
        Route::patch('/patients/{patient}/medications/{medication}', [PHRMedicationController::class, 'update'])->whereNumber(['patient', 'medication'])->name('patients.medications.update');
        Route::delete('/patients/{patient}/medications/{medication}', [PHRMedicationController::class, 'destroy'])->whereNumber(['patient', 'medication'])->name('patients.medications.destroy');
        Route::patch('/patients/{patient}/medications/{medication}/review', [PHRMedicationController::class, 'review'])->whereNumber(['patient', 'medication'])->name('patients.medications.review');
        Route::get('/patients/{patient}/medication-transitions', [PHRMedicationTransitionController::class, 'index'])->whereNumber('patient')->name('patients.medication-transitions.index');
        Route::get('/patients/{patient}/medication-transitions/{transition}', [PHRMedicationTransitionController::class, 'show'])->whereNumber(['patient', 'transition'])->name('patients.medication-transitions.show');
        Route::delete('/patients/{patient}/medication-transitions/{transition}', [PHRMedicationTransitionController::class, 'destroy'])->whereNumber(['patient', 'transition'])->name('patients.medication-transitions.destroy');
        Route::patch('/patients/{patient}/medication-transitions/{transition}/review', [PHRMedicationTransitionController::class, 'review'])->whereNumber(['patient', 'transition'])->name('patients.medication-transitions.review');
        Route::get('/patients/{patient}/medication-fills', [PHRMedicationFillController::class, 'index'])->whereNumber('patient')->name('patients.medication-fills.index');
        Route::post('/patients/{patient}/medication-fills', [PHRMedicationFillController::class, 'store'])->whereNumber('patient')->name('patients.medication-fills.store');
        Route::get('/patients/{patient}/medication-fills/{fill}', [PHRMedicationFillController::class, 'show'])->whereNumber(['patient', 'fill'])->name('patients.medication-fills.show');
        Route::get('/patients/{patient}/medication-fills/{fill}/drug-detail', [PHRMedicationFillController::class, 'drugDetail'])->whereNumber(['patient', 'fill'])->name('patients.medication-fills.drug-detail');
        Route::patch('/patients/{patient}/medication-fills/{fill}', [PHRMedicationFillController::class, 'update'])->whereNumber(['patient', 'fill'])->name('patients.medication-fills.update');
        Route::delete('/patients/{patient}/medication-fills/{fill}', [PHRMedicationFillController::class, 'destroy'])->whereNumber(['patient', 'fill'])->name('patients.medication-fills.destroy');
        Route::patch('/patients/{patient}/medication-fills/{fill}/review', [PHRMedicationFillController::class, 'review'])->whereNumber(['patient', 'fill'])->name('patients.medication-fills.review');
        Route::post('/patients/{patient}/medication-fills/{fill}/resolve-duplicate', [PHRMedicationFillController::class, 'resolveDuplicate'])->whereNumber(['patient', 'fill'])->name('patients.medication-fills.resolve-duplicate');
        Route::get('/patients/{patient}/medication-fills/{fill}/eob-link', [PHRMedicationFillController::class, 'eobLinks'])->whereNumber(['patient', 'fill'])->name('patients.medication-fills.eob-link.show');
        Route::post('/patients/{patient}/medication-fills/{fill}/eob-link', [PHRMedicationFillController::class, 'linkEob'])->whereNumber(['patient', 'fill'])->name('patients.medication-fills.eob-link');
        Route::get('/patients/{patient}/medications/{medication}/fills', [PHRMedicationFillController::class, 'forMedication'])->whereNumber(['patient', 'medication'])->name('patients.medications.fills');
        Route::get('/patients/{patient}/conditions', [PHRConditionController::class, 'index'])->whereNumber('patient')->name('patients.conditions.index');
        Route::post('/patients/{patient}/conditions', [PHRConditionController::class, 'store'])->whereNumber('patient')->name('patients.conditions.store');
        Route::get('/patients/{patient}/conditions/{condition}', [PHRConditionController::class, 'show'])->whereNumber(['patient', 'condition'])->name('patients.conditions.show');
        Route::patch('/patients/{patient}/conditions/{condition}', [PHRConditionController::class, 'update'])->whereNumber(['patient', 'condition'])->name('patients.conditions.update');
        Route::delete('/patients/{patient}/conditions/{condition}', [PHRConditionController::class, 'destroy'])->whereNumber(['patient', 'condition'])->name('patients.conditions.destroy');
        Route::patch('/patients/{patient}/conditions/{condition}/review', [PHRConditionController::class, 'review'])->whereNumber(['patient', 'condition'])->name('patients.conditions.review');
        Route::get('/patients/{patient}/procedures', [PHRProcedureController::class, 'index'])->whereNumber('patient')->name('patients.procedures.index');
        Route::post('/patients/{patient}/procedures', [PHRProcedureController::class, 'store'])->whereNumber('patient')->name('patients.procedures.store');
        Route::get('/patients/{patient}/procedures/{procedure}', [PHRProcedureController::class, 'show'])->whereNumber(['patient', 'procedure'])->name('patients.procedures.show');
        Route::post('/patients/{patient}/procedures/{procedure}/eobs/{eob}', [PHRClinicalEobController::class, 'linkProcedure'])->whereNumber(['patient', 'procedure', 'eob'])->name('patients.procedures.eobs.store');
        Route::delete('/patients/{patient}/procedures/{procedure}/eobs/{eob}', [PHRClinicalEobController::class, 'unlinkProcedure'])->whereNumber(['patient', 'procedure', 'eob'])->name('patients.procedures.eobs.destroy');
        Route::patch('/patients/{patient}/procedures/{procedure}', [PHRProcedureController::class, 'update'])->whereNumber(['patient', 'procedure'])->name('patients.procedures.update');
        Route::delete('/patients/{patient}/procedures/{procedure}', [PHRProcedureController::class, 'destroy'])->whereNumber(['patient', 'procedure'])->name('patients.procedures.destroy');
        Route::patch('/patients/{patient}/procedures/{procedure}/review', [PHRProcedureController::class, 'review'])->whereNumber(['patient', 'procedure'])->name('patients.procedures.review');
        Route::get('/patients/{patient}/immunizations', [PHRImmunizationController::class, 'index'])->whereNumber('patient')->name('patients.immunizations.index');
        Route::post('/patients/{patient}/immunizations', [PHRImmunizationController::class, 'store'])->whereNumber('patient')->name('patients.immunizations.store');
        Route::get('/patients/{patient}/immunizations/{immunization}', [PHRImmunizationController::class, 'show'])->whereNumber(['patient', 'immunization'])->name('patients.immunizations.show');
        Route::patch('/patients/{patient}/immunizations/{immunization}', [PHRImmunizationController::class, 'update'])->whereNumber(['patient', 'immunization'])->name('patients.immunizations.update');
        Route::delete('/patients/{patient}/immunizations/{immunization}', [PHRImmunizationController::class, 'destroy'])->whereNumber(['patient', 'immunization'])->name('patients.immunizations.destroy');
        Route::patch('/patients/{patient}/immunizations/{immunization}/review', [PHRImmunizationController::class, 'review'])->whereNumber(['patient', 'immunization'])->name('patients.immunizations.review');
        Route::get('/patients/{patient}/eobs', [PHRClinicalEobController::class, 'index'])->whereNumber('patient')->name('patients.eobs.index');
        Route::patch('/patients/{patient}/eobs/{eob}/review', [PHRClinicalEobController::class, 'review'])->whereNumber(['patient', 'eob'])->name('patients.eobs.review');
        Route::delete('/patients/{patient}/eobs/{eob}', [PHRClinicalEobController::class, 'destroy'])->whereNumber(['patient', 'eob'])->name('patients.eobs.destroy');
        Route::get('/patients/{patient}/allergies', [PHRAllergyController::class, 'index'])->whereNumber('patient')->name('patients.allergies.index');
        Route::post('/patients/{patient}/allergies', [PHRAllergyController::class, 'store'])->whereNumber('patient')->name('patients.allergies.store');
        Route::get('/patients/{patient}/allergies/{allergy}', [PHRAllergyController::class, 'show'])->whereNumber(['patient', 'allergy'])->name('patients.allergies.show');
        Route::patch('/patients/{patient}/allergies/{allergy}', [PHRAllergyController::class, 'update'])->whereNumber(['patient', 'allergy'])->name('patients.allergies.update');
        Route::delete('/patients/{patient}/allergies/{allergy}', [PHRAllergyController::class, 'destroy'])->whereNumber(['patient', 'allergy'])->name('patients.allergies.destroy');
        Route::patch('/patients/{patient}/allergies/{allergy}/review', [PHRAllergyController::class, 'review'])->whereNumber(['patient', 'allergy'])->name('patients.allergies.review');
        Route::get('/patients/{patient}/health-logs', [PHRHealthLogController::class, 'index'])->whereNumber('patient')->name('patients.health-logs.index');
        Route::post('/patients/{patient}/health-logs', [PHRHealthLogController::class, 'store'])->whereNumber('patient')->name('patients.health-logs.store');
        Route::get('/patients/{patient}/health-logs/{healthLog}', [PHRHealthLogController::class, 'show'])->whereNumber(['patient', 'healthLog'])->name('patients.health-logs.show');
        Route::patch('/patients/{patient}/health-logs/{healthLog}', [PHRHealthLogController::class, 'update'])->whereNumber(['patient', 'healthLog'])->name('patients.health-logs.update');
        Route::delete('/patients/{patient}/health-logs/{healthLog}', [PHRHealthLogController::class, 'destroy'])->whereNumber(['patient', 'healthLog'])->name('patients.health-logs.destroy');
        Route::get('/patients/{patient}/health-logs/{healthLog}/entries', [PHRHealthLogEntryController::class, 'index'])->whereNumber(['patient', 'healthLog'])->name('patients.health-logs.entries.index');
        Route::post('/patients/{patient}/health-logs/{healthLog}/entries', [PHRHealthLogEntryController::class, 'store'])->whereNumber(['patient', 'healthLog'])->name('patients.health-logs.entries.store');
        Route::get('/patients/{patient}/health-logs/{healthLog}/entries/{entry}', [PHRHealthLogEntryController::class, 'show'])->whereNumber(['patient', 'healthLog', 'entry'])->name('patients.health-logs.entries.show');
        Route::patch('/patients/{patient}/health-logs/{healthLog}/entries/{entry}', [PHRHealthLogEntryController::class, 'update'])->whereNumber(['patient', 'healthLog', 'entry'])->name('patients.health-logs.entries.update');
        Route::delete('/patients/{patient}/health-logs/{healthLog}/entries/{entry}', [PHRHealthLogEntryController::class, 'destroy'])->whereNumber(['patient', 'healthLog', 'entry'])->name('patients.health-logs.entries.destroy');
        Route::get('/patients/{patient}/dicom/studies', [PHRDicomStudyController::class, 'index'])->whereNumber('patient')->name('patients.dicom.studies.index');
        Route::get('/patients/{patient}/dicom/studies/{study}', [PHRDicomStudyController::class, 'show'])->whereNumber(['patient', 'study'])->name('patients.dicom.studies.show');
        Route::post('/patients/{patient}/dicom/uploads', [PHRDicomUploadController::class, 'open'])->whereNumber('patient')->name('patients.dicom.uploads.open');
        Route::post('/patients/{patient}/dicom/uploads/{upload}/files', [PHRDicomUploadController::class, 'storeFile'])->whereNumber(['patient', 'upload'])->name('patients.dicom.uploads.files.store');
        Route::post('/patients/{patient}/dicom/uploads/{upload}/files/authorize', [PHRDicomUploadController::class, 'authorizeFile'])->whereNumber(['patient', 'upload'])->name('patients.dicom.uploads.files.authorize');
        Route::post('/patients/{patient}/dicom/uploads/{upload}/files/confirm', [PHRDicomUploadController::class, 'confirmFile'])->whereNumber(['patient', 'upload'])->name('patients.dicom.uploads.files.confirm');
        Route::post('/patients/{patient}/dicom/uploads/{upload}/finalize', [PHRDicomUploadController::class, 'finalize'])->whereNumber(['patient', 'upload'])->name('patients.dicom.uploads.finalize');
        Route::post('/patients/{patient}/dicom/uploads/{upload}/cancel', [PHRDicomUploadController::class, 'cancel'])->whereNumber(['patient', 'upload'])->name('patients.dicom.uploads.cancel');
        Route::get('/patients/{patient}/dicom/studies/{study}/viewer-json', [PHRDicomStudyController::class, 'viewerJson'])->whereNumber(['patient', 'study'])->name('patients.dicom.studies.viewer-json');
        Route::get('/patients/{patient}/dicom/series/{series}/volume-manifest', [PHRDicomStudyController::class, 'volumeManifest'])->whereNumber(['patient', 'series'])->name('patients.dicom.series.volume-manifest');
        Route::post('/patients/{patient}/dicom/series/{series}/volume-cache', [PHRDicomVolumeCacheController::class, 'store'])->whereNumber(['patient', 'series'])->name('patients.dicom.series.volume-cache.store');
        Route::get('/patients/{patient}/dicom/series/{series}/volume-cache', [PHRDicomVolumeCacheController::class, 'show'])->whereNumber(['patient', 'series'])->name('patients.dicom.series.volume-cache.show');
        Route::get('/patients/{patient}/dicom/studies/{study}/download', [PHRDicomFileController::class, 'downloadStudy'])->whereNumber(['patient', 'study'])->name('patients.dicom.studies.download');
        Route::get('/patients/{patient}/dicom/instances/{instance}/file', [PHRDicomFileController::class, 'proxyInstanceFile'])->whereNumber(['patient', 'instance'])->name('patients.dicom.instances.file');
        Route::get('/patients/{patient}/documents', [PhrDocumentController::class, 'index'])->whereNumber('patient')->name('patients.documents.index');
        Route::post('/patients/{patient}/documents', [PhrDocumentController::class, 'store'])->whereNumber('patient')->name('patients.documents.store');
        Route::get('/patients/{patient}/documents/{document}', [PhrDocumentController::class, 'show'])->whereNumber(['patient', 'document'])->name('patients.documents.show');
        Route::get('/patients/{patient}/documents/{document}/file', [PhrDocumentController::class, 'file'])->whereNumber(['patient', 'document'])->name('patients.documents.file');
        Route::patch('/patients/{patient}/documents/{document}', [PhrDocumentController::class, 'update'])->whereNumber(['patient', 'document'])->name('patients.documents.update');
        Route::delete('/patients/{patient}/documents/{document}', [PhrDocumentController::class, 'destroy'])->whereNumber(['patient', 'document'])->name('patients.documents.destroy');
        Route::patch('/patients/{patient}/documents/{document}/review', [PhrDocumentController::class, 'review'])->whereNumber(['patient', 'document'])->name('patients.documents.review');
        Route::post('/patients/{patient}/documents/{document}/process', [PhrDocumentController::class, 'process'])->whereNumber(['patient', 'document'])->name('patients.documents.process');
        // Epic EHI Tables import from the browser (#235): chunked ZIP upload, queued
        // intake, binding, preview, and per-proposal review over the CLI's services.
        Route::get('/patients/{patient}/ai-imports', [PhrAiImportController::class, 'index'])->whereNumber('patient')->name('patients.ai-imports.index');
        Route::get('/patients/{patient}/ai-imports/{import}', [PhrAiImportController::class, 'show'])->whereNumber(['patient', 'import'])->name('patients.ai-imports.show');
        Route::post('/patients/{patient}/ai-imports/{import}/results/{result}/accept', [PhrAiImportController::class, 'accept'])->whereNumber(['patient', 'import', 'result'])->name('patients.ai-imports.results.accept');
        Route::post('/patients/{patient}/ai-imports/{import}/results/{result}/reject', [PhrAiImportController::class, 'reject'])->whereNumber(['patient', 'import', 'result'])->name('patients.ai-imports.results.reject');
        Route::post('/patients/{patient}/ai-imports/{import}/retry', [PhrAiImportController::class, 'retry'])->whereNumber(['patient', 'import'])->middleware('throttle:10,1')->name('patients.ai-imports.retry');
        Route::post('/patients/{patient}/imports/structured', [PhrStructuredImportController::class, 'store'])->whereNumber('patient')->middleware('throttle:20,1')->name('patients.imports.structured.store');
        Route::get('/patients/{patient}/ehi/uploads', [PhrEhiImportController::class, 'uploads'])->whereNumber('patient')->name('patients.ehi.uploads.index');
        Route::post('/patients/{patient}/ehi/uploads', [PhrEhiImportController::class, 'startUpload'])->whereNumber('patient')->middleware('throttle:10,1')->name('patients.ehi.uploads.store');
        Route::get('/patients/{patient}/ehi/uploads/{upload}', [PhrEhiImportController::class, 'showUpload'])->whereNumber(['patient', 'upload'])->name('patients.ehi.uploads.show');
        Route::post('/patients/{patient}/ehi/uploads/{upload}/chunks', [PhrEhiImportController::class, 'appendChunk'])->whereNumber(['patient', 'upload'])->middleware('throttle:120,1')->name('patients.ehi.uploads.chunks.store');
        Route::post('/patients/{patient}/ehi/uploads/{upload}/parts', [PhrEhiImportController::class, 'signPart'])->whereNumber(['patient', 'upload'])->middleware('throttle:120,1')->name('patients.ehi.uploads.parts.sign');
        Route::post('/patients/{patient}/ehi/uploads/{upload}/intake', [PhrEhiImportController::class, 'queueIntake'])->whereNumber(['patient', 'upload'])->middleware('throttle:10,1')->name('patients.ehi.uploads.intake');
        Route::get('/patients/{patient}/ehi/pending', [PhrEhiImportController::class, 'pending'])->whereNumber('patient')->name('patients.ehi.pending');
        Route::get('/patients/{patient}/ehi/packages', [PhrEhiImportController::class, 'packages'])->whereNumber('patient')->name('patients.ehi.packages.index');
        Route::get('/patients/{patient}/ehi/packages/{package}', [PhrEhiImportController::class, 'showPackage'])->whereNumber(['patient', 'package'])->name('patients.ehi.packages.show');
        Route::get('/patients/{patient}/ehi/packages/{package}/binding', [PhrEhiImportController::class, 'bindingSuggestions'])->whereNumber(['patient', 'package'])->name('patients.ehi.packages.binding.show');
        Route::post('/patients/{patient}/ehi/packages/{package}/binding', [PhrEhiImportController::class, 'bind'])->whereNumber(['patient', 'package'])->name('patients.ehi.packages.binding.store');
        Route::post('/patients/{patient}/ehi/packages/{package}/preview', [PhrEhiImportController::class, 'preview'])->whereNumber(['patient', 'package'])->middleware('throttle:10,1')->name('patients.ehi.packages.preview');
        Route::get('/patients/{patient}/ehi/packages/{package}/proposals', [PhrEhiImportController::class, 'proposals'])->whereNumber(['patient', 'package'])->name('patients.ehi.packages.proposals.index');
        Route::post('/patients/{patient}/ehi/proposals/{proposal}/review', [PhrEhiImportController::class, 'review'])->whereNumber(['patient', 'proposal'])->name('patients.ehi.proposals.review');
        Route::get('/patients/{patient}/exports', [PhrExportController::class, 'index'])->whereNumber('patient')->name('patients.exports.index');
        Route::post('/patients/{patient}/exports', [PhrExportController::class, 'store'])->whereNumber('patient')->name('patients.exports.store');
        Route::get('/patients/{patient}/native-backups', [PhrNativeBackupController::class, 'index'])->whereNumber('patient')->name('patients.native-backups.index');
        Route::post('/patients/{patient}/native-backups', [PhrNativeBackupController::class, 'store'])->whereNumber('patient')->name('patients.native-backups.store');
        Route::get('/genai/writable-patients', [PhrGenAiImportController::class, 'writablePatients'])->name('genai.writable-patients');
        Route::post('/genai/jobs/{job}/results/{result}/accept', [PhrGenAiImportController::class, 'accept'])->whereNumber(['job', 'result'])->name('genai.results.accept');
    });

// PHR respiratory-events (Sinus Sentinel device ingest).
// Separate group from the session-only PHR block above: AuthenticateWebOrMcpRequest
// accepts either a browser session or an `Authorization: Bearer <mcp_api_key>` token,
// so the desktop app can post without a session. The `web` group is kept for session
// support; the batch/delete-batch write paths are exempted from CSRF in bootstrap/app.php
// (a bearer request carries no session token).
Route::middleware(['web', AuthenticateWebOrMcpRequest::class])
    ->prefix('phr')
    ->name('phr.respiratory-events.')
    ->group(function (): void {
        Route::post('/patients/{patient}/respiratory-events/batch', [PHRRespiratoryEventController::class, 'batch'])->whereNumber('patient')->name('batch.store');
        Route::delete('/patients/{patient}/respiratory-events/batch', [PHRRespiratoryEventController::class, 'deleteBatch'])->whereNumber('patient')->name('batch.destroy');
        Route::get('/patients/{patient}/respiratory-events/summary', [PHRRespiratoryEventController::class, 'summary'])->whereNumber('patient')->name('summary');
        Route::get('/patients/{patient}/respiratory-events', [PHRRespiratoryEventController::class, 'index'])->whereNumber('patient')->name('index');
        Route::post('/patients/{patient}/respiratory-events/flag-batch', [PHRRespiratoryEventController::class, 'flagBatch'])->whereNumber('patient')->name('flag-batch.store');
    });

// PHR Sinus Sentinel settings, Teach-mode enrollments + event feedback (same device auth as the
// respiratory-events group above). A sibling group rather than an extension of
// it: a group `name()` prefix is a literal prepend, so folding these in would
// rename the four shipped respiratory-event routes.
Route::middleware(['web', AuthenticateWebOrMcpRequest::class])
    ->prefix('phr')
    ->name('phr.sinus.')
    ->group(function (): void {
        Route::get('/patients/{patient}/sinus-settings', [PHRSinusSettingsController::class, 'show'])->whereNumber('patient')->name('settings.show');
        Route::put('/patients/{patient}/sinus-settings', [PHRSinusSettingsController::class, 'update'])->whereNumber('patient')->name('settings.update');
        Route::get('/patients/{patient}/sinus-enrollments', [PHRSinusEnrollmentController::class, 'index'])->whereNumber('patient')->name('enrollments.index');
        Route::post('/patients/{patient}/sinus-enrollments/batch', [PHRSinusEnrollmentController::class, 'batch'])->whereNumber('patient')->name('enrollments.batch.store');
        Route::delete('/patients/{patient}/sinus-enrollments/batch', [PHRSinusEnrollmentController::class, 'deleteBatch'])->whereNumber('patient')->name('enrollments.batch.destroy');
        Route::get('/patients/{patient}/sinus-event-feedback', [PHRSinusEventFeedbackController::class, 'index'])->whereNumber('patient')->name('event-feedback.index');
        Route::put('/patients/{patient}/sinus-event-feedback/batch', [PHRSinusEventFeedbackController::class, 'batch'])->whereNumber('patient')->name('event-feedback.batch.update');
    });
