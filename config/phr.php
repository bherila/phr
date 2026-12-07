<?php

use App\Services\PHR\Import\Ehi\Mapping\EhiDocumentMapping;
use App\Services\PHR\Import\Ehi\Mapping\EhiEncounterMapping;
use App\Services\PHR\Import\Ehi\Mapping\EhiImmunizationMapping;
use App\Services\PHR\Import\Ehi\Mapping\EhiLabResultMapping;

return [
    'exports_retention_days' => (int) env('PHR_EXPORTS_RETENTION_DAYS', 30),
    // Native archives are denser than interoperability summaries. Seven days is
    // enough to retrieve an owner-requested backup without retaining another full
    // copy of source artifacts for a month.
    'native_backup_retention_days' => max(1, (int) env('PHR_NATIVE_BACKUP_RETENTION_DAYS', 7)),
    // R6: Zip64 supports multi-gigabyte studies, while this source-byte ceiling
    // fails closed before one request can exhaust the host's shared storage.
    'native_backup_max_uncompressed_bytes' => max(1, (int) env('PHR_NATIVE_BACKUP_MAX_UNCOMPRESSED_BYTES', 20 * 1024 * 1024 * 1024)),
    // Rows read per keyset page while a native backup (or restore preview) streams
    // a patient's tables. Memory is bounded by this, not by the patient's row count.
    'native_backup_chunk_size' => max(1, (int) env('PHR_NATIVE_BACKUP_CHUNK_SIZE', 500)),
    // Calibrated by scripts/measure-phr-resources.php; see docs/phr-native-v1.md.
    'native_max_records' => max(1, (int) env('PHR_NATIVE_MAX_RECORDS', 20000)),
    'native_max_record_stream_bytes' => max(1, (int) env('PHR_NATIVE_MAX_RECORD_STREAM_BYTES', 32 * 1024 * 1024)),
    'native_max_artifacts' => max(1, (int) env('PHR_NATIVE_MAX_ARTIFACTS', 2000)),
    'native_page_bytes' => max(1024, (int) env('PHR_NATIVE_PAGE_BYTES', 4 * 1024 * 1024)),
    // Where a stored object is copied for code that needs a seekable local file. It must fit the largest package.
    'object_temp_dir' => env('PHR_OBJECT_TEMP_DIR'),
    'ehi_preview_max_seconds' => max(1, (int) env('PHR_EHI_PREVIEW_MAX_SECONDS', 240)),
    'ehi_preview_max_rows' => max(1, (int) env('PHR_EHI_PREVIEW_MAX_ROWS', 10000)),
    'ehi_preview_max_bytes' => max(1024, (int) env('PHR_EHI_PREVIEW_MAX_BYTES', 8 * 1024 * 1024)),
    'native_restore_source_retention_days' => max(1, (int) env('PHR_NATIVE_RESTORE_SOURCE_RETENTION_DAYS', 7)),
    'native_restore_max_record_bytes' => max(1024, (int) env('PHR_NATIVE_RESTORE_MAX_RECORD_BYTES', 2 * 1024 * 1024)),
    'native_restore_chunk_bytes' => max(1024 * 1024, (int) env('PHR_NATIVE_RESTORE_CHUNK_BYTES', 8 * 1024 * 1024)),
    // Where this installation keeps PHR files, as config/filesystems.php resolves it: local,
    // s3, or '' when nothing has been chosen. See docs/storage.md.
    'storage' => strtolower(trim((string) env('PHR_STORAGE', ''))),
    // Epic EHI Tables intake (#213). Every limit fails closed before bytes are
    // stored; a package over any of them is refused, never partially preserved.
    // Not env-configurable: patient deletion and storage pruning allowlist the
    // disks they sweep, and an EHI blob on any other disk could not be cleaned up.
    'ehi_disk' => 'phr_documents',
    'ehi_max_package_bytes' => max(1, (int) env('PHR_EHI_MAX_PACKAGE_BYTES', 10 * 1024 * 1024 * 1024)),
    'ehi_max_member_bytes' => max(1, (int) env('PHR_EHI_MAX_MEMBER_BYTES', 2 * 1024 * 1024 * 1024)),
    'ehi_max_members' => max(1, (int) env('PHR_EHI_MAX_MEMBERS', 50000)),
    'ehi_max_expansion_ratio' => max(1, (int) env('PHR_EHI_MAX_EXPANSION_RATIO', 200)),
    'ehi_max_path_depth' => max(1, (int) env('PHR_EHI_MAX_PATH_DEPTH', 16)),
    'ehi_max_path_bytes' => max(16, (int) env('PHR_EHI_MAX_PATH_BYTES', 512)),
    'ehi_max_row_bytes' => max(1024, (int) env('PHR_EHI_MAX_ROW_BYTES', 8 * 1024 * 1024)),
    'ehi_max_value_bytes' => max(1024, (int) env('PHR_EHI_MAX_VALUE_BYTES', 4 * 1024 * 1024)),
    'ehi_max_dictionary_bytes' => max(1024, (int) env('PHR_EHI_MAX_DICTIONARY_BYTES', 64 * 1024 * 1024)),
    'ehi_max_findings_per_member' => max(1, (int) env('PHR_EHI_MAX_FINDINGS_PER_MEMBER', 1000)),
    'ehi_lease_minutes' => max(1, (int) env('PHR_EHI_LEASE_MINUTES', 15)),
    // Browser uploads of an EHI ZIP (#235): chunk size, and how long a staged
    // archive that never finished intake is kept before the purge deletes it.
    'ehi_upload_chunk_bytes' => max(1024 * 1024, (int) env('PHR_EHI_UPLOAD_CHUNK_BYTES', 8 * 1024 * 1024)),
    'ehi_upload_retention_hours' => max(1, (int) env('PHR_EHI_UPLOAD_RETENTION_HOURS', 48)),
    // Versioned EHI mapping contracts (milestone 2), resolved through the
    // container by EhiMappingRegistry. Each needs a unique name; mappings that
    // share a source table must expect the same primary key for it.
    'ehi_mappings' => [
        EhiImmunizationMapping::class,
        EhiDocumentMapping::class,
        EhiLabResultMapping::class,
        EhiEncounterMapping::class,
    ],
    'documents_retention_days' => (int) env('PHR_DOCUMENTS_RETENTION_DAYS', 30),
    // Soft-deleted health records (#469) are kept this many days after their delete, so
    // the delete can be undone, then removed for good by phr:deleted-records:purge with
    // their dependent rows and stored files. 0 keeps them indefinitely.
    'deleted_record_retention_days' => max(0, (int) env('PHR_DELETED_RECORD_RETENTION_DAYS', 30)),
    // At most this many records are removed per run; a longer backlog takes several runs.
    'deleted_record_purge_max_per_run' => max(1, (int) env('PHR_DELETED_RECORD_PURGE_MAX_PER_RUN', 2000)),
    // The Upcoming list (#491) is computed from the record on every read. A refill shows from
    // this many days before the most recent fill's supply runs out (fill date + days' supply),
    // and stops showing this many days after it ran out, when a later fill would have ended it.
    'refill_reminder_lead_days' => max(0, (int) env('PHR_REFILL_REMINDER_LEAD_DAYS', 7)),
    'refill_reminder_overdue_days' => max(0, (int) env('PHR_REFILL_REMINDER_OVERDUE_DAYS', 30)),
    // A migrated reference keeps its verified legacy object until a separate,
    // explicit cleanup phase runs after this rollback window.
    'blob_migration_rollback_days' => max(1, (int) env('PHR_BLOB_MIGRATION_ROLLBACK_DAYS', 30)),

    // Metadata-only successful Data Hub audit events are retained for seven years;
    // durable failures are retained for one year. Read-only/pre-mutation no-ops are
    // not persisted, and pending cleanup work is never pruned.
    'data_hub_audit_success_retention_days' => max(1, (int) env('PHR_DATA_HUB_AUDIT_SUCCESS_RETENTION_DAYS', 2555)),
    'data_hub_audit_failure_retention_days' => max(1, (int) env('PHR_DATA_HUB_AUDIT_FAILURE_RETENTION_DAYS', 365)),
    // Who opened a shared patient's records (#492), on its History page: kept this many days,
    // then pruned by phr:access-events:prune. Repeats of one access within the window
    // (minutes) are one event.
    'access_event_retention_days' => max(1, (int) env('PHR_ACCESS_EVENT_RETENTION_DAYS', 365)),
    'access_event_dedup_minutes' => max(1, (int) env('PHR_ACCESS_EVENT_DEDUP_MINUTES', 10)),
    'dicom_max_file_bytes' => (int) env('PHR_DICOM_MAX_FILE_BYTES', 1024 * 1024 * 1024),
    'dicom_viewer_direct_signed_urls' => filter_var(env('PHR_DICOM_VIEWER_DIRECT_SIGNED_URLS', false), FILTER_VALIDATE_BOOL),
    'dicom_viewer_url_ttl_minutes' => max(1, (int) env('PHR_DICOM_VIEWER_URL_TTL_MINUTES', 30)),
    'volume_cache_pipeline_version' => (int) env('PHR_VOLUME_CACHE_PIPELINE_VERSION', 1),
    'volume_cache_max_bytes' => (int) env('PHR_VOLUME_CACHE_MAX_BYTES', 67108864),
];
