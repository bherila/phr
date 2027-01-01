<?php

namespace App\Services\PHR\Records;

use App\Models\PhrDocument;
use App\Models\PhrNativeBackup;
use App\Models\PhrNativeRestoreAttempt;
use App\Models\PhrPatient;
use App\Support\AgentApi\AgentRecordSearchCatalog;
use App\Support\Logging\SafeLog;
use App\Support\PHR\PhrDeletedRecordRetention;
use App\Support\Storage\PhrStorageMap;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Removes for good the records soft-deleted longer ago than the retention window (#469),
 * with the rows that exist only for them and, for a document, its stored object.
 *
 * Every type changes.list follows is covered, children before the parents they cascade
 * from (ORDER). Each record is purged in its own transaction: the patient row is locked
 * first, as the transaction's first read, then the record by key (it is deleted, which
 * PhrRowLock refuses), and it is re-read there: one restored, or deleted again more recently, since it was
 * listed is left alone. A patient with a native restore in progress or awaiting
 * confirmation is skipped, so the restore's plan still matches, and so is a patient whose
 * native backup is being built (#478): the build reads documents' objects after its
 * snapshot closes, and one purged in between would fail it. A build starts under the
 * same patient lock (PhrNativeBackupService::generate()), so it cannot begin while one
 * of this patient's records is being purged either.
 *
 * A record is held, not purged, while removing it would remove or change a standing
 * record, or one deleted more recently than the window (HELD_BY): a medication a
 * transition or a fill still names, a visit a transition names, a log with an entry that
 * is not due. A due record cannot be restored, so nothing can become standing in between.
 * A document's object is held too while any other row (PhrStorageMap) names the same key.
 *
 * The row goes only after its object is confirmed gone (or was already missing): a run
 * that stops between the two leaves a deleted record whose object is missing, which the
 * next run finishes. Pointers to the purged record from records that stand (a fill evidence
 * row's related fill, a document's addendum link) are cleared by their foreign keys, as for
 * any hard delete, and a record's source document by the purge itself, since most of those
 * columns have none (#489). A standing record whose read changes with it moves its
 * updated_at, so changes.list reports it again: a record read from a purged document, a
 * document linked to one, and a fill that listed one among its evidence (#478). Each such
 * move is recorded in phr_purge_touches (#480), so a native restore of an older backup can
 * tell it from a person's edit. The connected-app change log and the native identity of
 * the record are kept: both name it by type and id.
 *
 * A record whose purge fails is left for the next run and logged (#490) by type, id,
 * patient id and exception class, with a database error's SQLSTATE and driver code, never
 * the exception's message: the first LOGGED_FAILURES_PER_RUN of a run one by one, the rest
 * as one count at the end.
 */
final class PhrDeletedRecordPurger
{
    /** Children before the parents whose purge would cascade to them. */
    public const array ORDER = [
        'health-log-entries',
        'medication-transitions',
        'medication-fills',
        'eobs',
        'documents',
        'allergies',
        'conditions',
        'immunizations',
        'lab-results',
        'vitals',
        'procedures',
        'episodes',
        'office-visits',
        'medications',
        'health-logs',
    ];

    /**
     * Rows that exist only for the record: link rows, an EOB's lines and correction
     * history, a fill's evidence, a log's entries. Deleted with it, before it.
     *
     * @var array<string, list<array{0: string, 1: string}>>
     */
    public const array DEPENDENTS = [
        'phr_eobs' => [['phr_eob_corrections', 'eob_id'], ['phr_eob_lines', 'eob_id'], ['phr_office_visit_eobs', 'eob_id'], ['phr_procedure_eobs', 'eob_id']],
        'phr_documents' => [['phr_withdrawal_documents', 'record_document_id'], ['phr_withdrawal_documents', 'document_id'], ['phr_document_relations', 'document_id'], ['phr_office_visit_documents', 'document_id'], ['phr_ehi_record_links', 'document_id']],
        'phr_medication_fills' => [['phr_medication_fill_evidence', 'fill_id']],
        'phr_health_logs' => [['phr_health_log_entries', 'health_log_id']],
        'phr_episodes' => [['phr_episode_encounters', 'episode_id']],
        'phr_office_visits' => [
            ['phr_withdrawal_documents', 'office_visit_id'],
            ['phr_episode_encounters', 'office_visit_id'], ['phr_office_visit_documents', 'office_visit_id'], ['phr_office_visit_eobs', 'office_visit_id'],
            ['phr_office_visit_lab_results', 'office_visit_id'], ['phr_office_visit_medications', 'office_visit_id'], ['phr_office_visit_procedures', 'office_visit_id'],
            ['phr_office_visit_vitals', 'office_visit_id'], ['phr_office_visit_participants', 'office_visit_id'], ['phr_office_visit_dicom_studies', 'office_visit_id'],
            ['phr_ehi_record_links', 'office_visit_id'],
        ],
        'phr_lab_results' => [['phr_withdrawal_documents', 'lab_result_id'], ['phr_office_visit_lab_results', 'lab_result_id'], ['phr_ehi_record_links', 'lab_result_id']],
        'phr_patient_vitals' => [['phr_withdrawal_documents', 'vital_id'], ['phr_office_visit_vitals', 'vital_id']],
        'phr_procedures' => [['phr_withdrawal_documents', 'procedure_id'], ['phr_office_visit_procedures', 'procedure_id'], ['phr_procedure_eobs', 'procedure_id']],
        'phr_medications' => [['phr_withdrawal_documents', 'medication_id'], ['phr_office_visit_medications', 'medication_id'], ['phr_goal_plan_items', 'medication_id']],
        'phr_immunizations' => [['phr_withdrawal_documents', 'immunization_id'], ['phr_ehi_record_links', 'immunization_id']],
        'phr_conditions' => [['phr_withdrawal_documents', 'condition_id']],
        'phr_allergies' => [['phr_withdrawal_documents', 'allergy_id']],
    ];

    /**
     * Records of the types above that name the record and would be removed or changed with
     * it: while one stands, or was deleted more recently than the window, the record is held.
     *
     * @var array<string, list<array{0: string, 1: string}>>
     */
    public const array HELD_BY = [
        'phr_medications' => [['phr_medication_transitions', 'home_medication_id'], ['phr_medication_transitions', 'order_medication_id'], ['phr_medication_fills', 'medication_id']],
        'phr_office_visits' => [['phr_medication_transitions', 'office_visit_id']],
        'phr_health_logs' => [['phr_health_log_entries', 'health_log_id']],
    ];

    /**
     * Rows deleteDependents() removes through an optional relationship, beyond DEPENDENTS: a
     * fill's evidence that it was read from the purged document (and no claim line), or from
     * a line of the purged claim; a goal plan's line that is the purged medication. A native restore leaves such a row out once it is gone.
     *
     * @var array<string, list<string>>
     */
    public const array REMOVED_WITH = [
        'phr_medication_fill_evidence' => ['document_id', 'eob_line_id'],
        'phr_goal_plan_items' => ['medication_id'],
        'phr_withdrawal_documents' => ['lab_result_id', 'vital_id', 'office_visit_id', 'medication_id', 'condition_id', 'procedure_id', 'immunization_id', 'allergy_id', 'record_document_id'],
    ];

    /**
     * Tables whose source_document_id names the document a record was read from. A purged
     * document's id is cleared from each (most have no foreign key to do it) and every row
     * that named it moves (releaseDocument()).
     *
     * @var list<string>
     */
    public const array SOURCE_DOCUMENT_TABLES = [
        'phr_allergies', 'phr_conditions', 'phr_eobs', 'phr_episodes', 'phr_immunizations', 'phr_lab_results', 'phr_medication_fills',
        'phr_medication_transitions', 'phr_medications', 'phr_office_visits', 'phr_patient_vitals', 'phr_procedures',
    ];

    public const string HELD = 'held';

    /** Restored, deleted again within the window, or its patient is being restored or backed up: left alone. */
    public const string SKIPPED = 'skipped';

    public const string FAILED = 'failed';

    /** Records listed per query; each is still purged in its own transaction. */
    private const int CHUNK = 100;

    /**
     * Failed records logged one by one in a run (#490); the rest are counted, and the count is
     * logged once at the end, so a run where every record fails writes a bounded log.
     */
    public const int LOGGED_FAILURES_PER_RUN = 20;

    /**
     * Purge (or, dry, count) what is due, at most $limit records in all.
     *
     * @return array<string, array{due: int, purgeable: int, purged: int, held: int, waiting: int, failed: int}> per type, in ORDER
     */
    public function run(bool $dryRun = false, ?int $limit = null, ?int $patientId = null): array
    {
        $cutoff = PhrDeletedRecordRetention::cutoff();
        $counts = [];
        foreach (self::ORDER as $type) {
            $counts[$type] = ['due' => 0, 'purgeable' => 0, 'purged' => 0, 'held' => 0, 'waiting' => 0, 'failed' => 0];
        }
        if ($cutoff === null) {
            return $counts;
        }
        $remaining = $limit ?? (int) config('phr.deleted_record_purge_max_per_run', 2000);
        $failures = ['logged' => 0, 'suppressed' => 0];

        foreach (self::ORDER as $type) {
            $table = self::table($type);
            $due = fn (): Builder => $this->due($table, $cutoff, $patientId);
            $counts[$type]['due'] = $due()->count();
            $counts[$type]['held'] = isset(self::HELD_BY[$table])
                ? $counts[$type]['due'] - $this->notHeld($due(), $table, $cutoff)->count()
                : 0;
            $counts[$type]['waiting'] = $due()->where(fn (Builder $busy) => $busy->whereIn($table.'.patient_id', $this->restoringPatients())
                ->orWhereIn($table.'.patient_id', $this->backingUpPatients()))->count();
            $counts[$type]['purgeable'] = $this->purgeable($table, $cutoff, $patientId)->count();
            if ($dryRun) {
                continue;
            }

            $afterId = 0;
            while ($remaining > 0) {
                $listed = $this->purgeable($table, $cutoff, $patientId)->where($table.'.id', '>', $afterId)
                    ->orderBy($table.'.id')->limit(min(self::CHUNK, $remaining))->get([$table.'.id', $table.'.patient_id']);
                if ($listed->isEmpty()) {
                    break;
                }
                foreach ($listed as $record) {
                    $id = (int) $record->id;
                    $afterId = $id;
                    $outcome = $this->purgeOne($type, $id, (int) $record->patient_id, $cutoff, $failures);
                    if (is_int($outcome)) {
                        // Purged, with this many entries of a log.
                        $remaining--;
                        $counts[$type]['purged']++;
                        $counts['health-log-entries']['purged'] += $outcome;
                    } elseif ($outcome === self::FAILED) {
                        $counts[$type]['failed']++;
                    } elseif ($outcome === self::HELD) {
                        // Held only once re-read: a document whose object another row names.
                        $counts[$type]['held']++;
                    }
                }
            }
        }
        if ($failures['suppressed'] > 0) {
            SafeLog::warning('phr.deleted_records.purge_failures_suppressed', $failures);
        }

        return $counts;
    }

    /** @return class-string<Model> */
    public static function model(string $type): string
    {
        return AgentRecordSearchCatalog::definition($type)['model'];
    }

    public static function table(string $type): string
    {
        $model = self::model($type);

        return (new $model)->getTable();
    }

    /** The type the purge removes rows of this table as (the ledger's resource_type), or null. */
    public static function typeOfTable(string $table): ?string
    {
        static $types = null;
        $types ??= array_combine(array_map(self::table(...), self::ORDER), self::ORDER);

        return $types[$table] ?? null;
    }

    /** Soft-deleted before the cutoff. */
    private function due(string $table, Carbon $cutoff, ?int $patientId): Builder
    {
        $query = DB::table($table)->whereNotNull($table.'.deleted_at')->where($table.'.deleted_at', '<=', $cutoff);
        if ($patientId !== null) {
            $query->where($table.'.patient_id', $patientId);
        }

        return $query;
    }

    private function purgeable(string $table, Carbon $cutoff, ?int $patientId): Builder
    {
        return $this->notHeld($this->due($table, $cutoff, $patientId), $table, $cutoff)
            ->whereNotIn($table.'.patient_id', $this->restoringPatients())
            ->whereNotIn($table.'.patient_id', $this->backingUpPatients());
    }

    /** No record that stands, or is not yet due, names it through HELD_BY. */
    private function notHeld(Builder $query, string $table, Carbon $cutoff): Builder
    {
        foreach (self::HELD_BY[$table] ?? [] as [$child, $column]) {
            $query->whereNotExists(static fn (Builder $children) => $children->selectRaw('1')->from($child)
                ->whereColumn($child.'.'.$column, $table.'.id')
                ->where(static fn (Builder $live) => $live->whereNull($child.'.deleted_at')->orWhere($child.'.deleted_at', '>', $cutoff)));
        }

        return $query;
    }

    /** Patients a native restore is being previewed, confirmed or applied for. */
    private function restoringPatients(): Builder
    {
        return DB::table('phr_native_restore_attempts')
            ->select('target_patient_root_id')
            ->whereNotNull('target_patient_root_id')
            ->where(static function (Builder $active): void {
                $active->whereIn('status', [
                    PhrNativeRestoreAttempt::STATUS_PENDING,
                    PhrNativeRestoreAttempt::STATUS_PROCESSING,
                    PhrNativeRestoreAttempt::STATUS_FINALIZING,
                ])->orWhere(static function (Builder $preview): void {
                    $preview->whereIn('status', [PhrNativeRestoreAttempt::STATUS_PREVIEW_PROCESSING, PhrNativeRestoreAttempt::STATUS_PREVIEW_READY])
                        ->where('expires_at', '>', now());
                });
            });
    }

    /**
     * Patients a native backup is being built for, as patient deletion reads it
     * (PhrPatientDeletionService::buildPlan()): processing, and moved within the lease.
     */
    private function backingUpPatients(): Builder
    {
        return DB::table('phr_native_backups')
            ->select('patient_id')
            ->where('status', PhrNativeBackup::STATUS_PROCESSING)
            ->where(static fn (Builder $live) => $live->whereNull('updated_at')
                ->orWhere('updated_at', '>', now()->subMinutes(PhrNativeBackup::BUILD_LEASE_MINUTES)));
    }

    /**
     * One record, in its own transaction.
     *
     * @param  array{logged: int, suppressed: int}  $failures  this run's failures, logged or counted
     * @return int|string the number of a log's entries purged with it, or why it was not purged
     */
    private function purgeOne(string $type, int $id, int $patientId, Carbon $cutoff, array &$failures): int|string
    {
        $table = self::table($type);
        try {
            return DB::transaction(function () use ($type, $table, $id, $patientId, $cutoff): int|string {
                // The patient first, as a native restore does, then the record (an entry's log
                // before it). The patient's lock is the transaction's first read (#482): on
                // MariaDB the first plain read fixes a REPEATABLE READ snapshot, and one fixed
                // before another purge of this patient committed would not see what it moved.
                $patient = PhrPatient::query()->whereKey($patientId)->lockForUpdate()->first();
                if ($patient === null) {
                    return self::SKIPPED;
                }
                if ($this->restoringPatients()->where('target_patient_root_id', $patient->id)->exists()
                    || $this->backingUpPatients()->where('patient_id', $patient->id)->exists()) {
                    return self::SKIPPED;
                }
                if ($type === 'health-log-entries') {
                    $logId = DB::table($table)->where('id', $id)->where('patient_id', $patient->id)->value('health_log_id');
                    if ($logId === null) {
                        return self::SKIPPED;
                    }
                    DB::table('phr_health_logs')->where('id', (int) $logId)->where('patient_id', $patient->id)->lockForUpdate()->first(['id']);
                }
                // Deleted, so locked by key: PhrRowLock refuses deleted rows by design.
                $row = DB::table($table)->where('id', $id)->where('patient_id', $patient->id)
                    ->whereNotNull('deleted_at')->where('deleted_at', '<=', $cutoff)->lockForUpdate()->first();
                if ($row === null) {
                    return self::SKIPPED;
                }
                if (! $this->notHeld(DB::table($table)->where($table.'.id', $id), $table, $cutoff)->exists()) {
                    return self::HELD;
                }
                if ($table === 'phr_documents' && ! $this->deleteDocumentObjects($row)) {
                    return self::HELD;
                }

                $alsoPurged = $table === 'phr_health_logs'
                    ? DB::table('phr_health_log_entries')->where('health_log_id', $id)->get(['id', 'deleted_at'])->all()
                    : [];
                $this->deleteDependents($table, $id, (int) $patient->id);
                if ($table === 'phr_documents') {
                    $this->releaseDocument($id, (int) $patient->id);
                }
                DB::table($table)->where('id', $id)->delete();
                // What the purge did to this row is moot once the row itself is gone.
                DB::table('phr_purge_touches')->where('patient_id', $patient->id)->where('record_table', $table)->where('record_id', $id)->delete();

                $ledger = [$this->ledgerRow((int) $patient->id, $type, $id, $row->deleted_at)];
                foreach ($alsoPurged as $entry) {
                    $ledger[] = $this->ledgerRow((int) $patient->id, 'health-log-entries', (int) $entry->id, $entry->deleted_at);
                }
                DB::table('phr_purged_records')->insert($ledger);

                return count($alsoPurged);
            }, 3);
        } catch (Throwable $failure) {
            if ($failures['logged'] < self::LOGGED_FAILURES_PER_RUN) {
                $failures['logged']++;
                SafeLog::warning('phr.deleted_records.purge_failed', self::failureContext($type, $id, $patientId, $failure));
            } else {
                $failures['suppressed']++;
            }

            return self::FAILED;
        }
    }

    /**
     * Why one record's purge failed, for an operator (#490): which record, by type and id, and
     * the exception's class, with a database error's SQLSTATE and driver code. Never the
     * exception's message, which can carry SQL, its bindings or a stored object's key, and
     * nothing the record holds.
     *
     * @return array<string, int|string|null>
     */
    public static function failureContext(string $type, int $id, int $patientId, Throwable $failure): array
    {
        $context = ['resource_type' => $type, 'record_id' => $id, 'patient_id' => $patientId, 'exception' => $failure::class];
        if ($failure instanceof PDOException) {
            // QueryException is one; errorInfo is [SQLSTATE, driver code, driver message].
            $sqlState = $failure->errorInfo[0] ?? $failure->getCode();
            $driverCode = $failure->errorInfo[1] ?? null;
            $context['sqlstate'] = is_string($sqlState) && preg_match('/\A[0-9A-Z]{5}\z/', $sqlState) === 1 ? $sqlState : null;
            $context['driver_code'] = is_int($driverCode) || (is_string($driverCode) && preg_match('/\A[0-9A-Za-z]{1,16}\z/', $driverCode) === 1) ? $driverCode : null;
        }

        return $context;
    }

    /**
     * The document's object, and a blob migration's legacy copy of it, deleted and confirmed
     * gone; false (nothing deleted) when another row names one of the keys. Throws when an
     * object cannot be confirmed gone, so the row stays for the next run.
     */
    private function deleteDocumentObjects(object $document): bool
    {
        $id = (int) $document->id;
        $migrations = DB::table('phr_blob_migrations')->where('reference_table', 'phr_documents')->where('reference_id', $id)->orderBy('id')->lockForUpdate()->get();
        $keys = [];
        if (is_string($document->storage_path) && $document->storage_path !== '') {
            $keys[] = $document->storage_path;
        }
        foreach ($migrations as $migration) {
            if ($migration->legacy_deleted_at === null) {
                $keys[] = (string) $migration->source_key;
                $keys[] = (string) $migration->destination_key;
            }
        }
        $keys = array_values(array_unique(array_filter($keys, static fn (string $key): bool => $key !== '')));

        $references = PhrStorageMap::references();
        $except = ['phr_documents' => [$id], 'phr_blob_migrations' => $migrations->pluck('id')->map(static fn (mixed $value): int => (int) $value)->all()];
        foreach ($keys as $key) {
            if ($references->referencedOutside($key, $except)) {
                return false;
            }
        }
        // Read paths pin the documents disk rather than trusting the row (PhrDocument::STORAGE_DISK).
        $disk = Storage::disk(PhrDocument::STORAGE_DISK);
        foreach ($keys as $key) {
            $disk->delete($key);
            if ($disk->exists($key)) {
                throw new RuntimeException('A purged document object is still stored.');
            }
        }
        DB::table('phr_blob_migrations')->whereIn('id', $except['phr_blob_migrations'])->delete();

        return true;
    }

    /**
     * The records that name a purged document, as a document's own hard delete leaves them:
     * each record read from it (SOURCE_DOCUMENT_TABLES) shows its source gone, and each
     * document linked to it as an addendum or amendment shows its link without a target (the
     * relation's foreign key clears it). Every such record moves (touch()), standing or
     * deleted, as an EOB always has: its read changed, and a native restore of an older backup
     * must tell this from a person's edit.
     *
     * Most source_document_id columns have no foreign key, so the purge clears them itself;
     * left alone they would name a row that is gone (#489), which a later backup leaves out and
     * a restore of it then reads as a conflict.
     */
    private function releaseDocument(int $documentId, int $patientId): void
    {
        foreach (self::SOURCE_DOCUMENT_TABLES as $sourceTable) {
            $ids = DB::table($sourceTable)->where('patient_id', $patientId)->where('source_document_id', $documentId)
                ->orderBy('id')->pluck('id')->map(static fn (mixed $recordId): int => (int) $recordId)->all();
            if ($ids === []) {
                continue;
            }
            // Listed without locks: a record repointed to another document since then keeps its
            // new source. The link is checked again on the locked rows, and only those are cleared.
            $stillNamesIt = static fn (Builder $record) => $record->where('source_document_id', $documentId);
            $touched = $this->touch($sourceTable, $ids, $patientId, 'documents', $documentId, still: $stillNamesIt);
            foreach (array_chunk($touched, 500) as $chunk) {
                DB::table($sourceTable)->whereIn('id', $chunk)->where('source_document_id', $documentId)->update(['source_document_id' => null]);
            }
        }
        $linked = DB::table('phr_document_relations')->where('patient_id', $patientId)->where('related_document_id', $documentId)
            ->orderBy('document_id')->pluck('document_id')->map(static fn (mixed $linkedId): int => (int) $linkedId)->all();
        $this->touch('phr_documents', $linked, $patientId, 'documents', $documentId);
    }

    /**
     * Move the updated_at of rows that stand beside the purged record and whose read changes
     * with it, and record each move in phr_purge_touches (#480): the table and id, and the
     * updated_at before and after. Nothing else of the row changes here, so a native restore
     * of an older backup can discount exactly this, and only while the row still has the
     * updated_at written here: any later write moves it again.
     *
     * $still, when given, is checked again on the locked rows: a row that no longer meets it
     * since it was listed is left alone.
     *
     * @param  list<int>  $ids
     * @param  (Closure(Builder): mixed)|null  $still
     * @return list<int> the rows moved
     */
    private function touch(string $table, array $ids, int $patientId, string $purgedType, int $purgedId, bool $standingOnly = false, ?Closure $still = null): array
    {
        $now = now();
        $moved = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = self::touchedRowsQuery($table, $chunk, $patientId, $standingOnly, $still)->get(['id', 'updated_at']);
            if ($rows->isEmpty()) {
                continue;
            }
            foreach ($rows as $row) {
                $moved[] = (int) $row->id;
            }
            DB::table($table)->whereIn('id', $rows->pluck('id')->all())->update(['updated_at' => $now]);
            DB::table('phr_purge_touches')->insert($rows->map(static fn (object $row): array => [
                'patient_id' => $patientId, 'record_table' => $table, 'record_id' => (int) $row->id,
                'purged_resource_type' => $purgedType, 'purged_record_id' => $purgedId,
                'updated_at_before' => $row->updated_at, 'updated_at_after' => $now,
            ])->all());
        }

        return $moved;
    }

    /**
     * The rows touch() moves, read by key under their locks, held to the end of the purge's
     * transaction (#482). The updated_at recorded as before the move is then the latest
     * committed one, not a REPEATABLE READ snapshot's, so a move another purge committed
     * meanwhile stays in the chain a native restore unwinds.
     *
     * @param  list<int>  $ids
     * @param  (Closure(Builder): mixed)|null  $still  checked again on the locked rows
     */
    public static function touchedRowsQuery(string $table, array $ids, int $patientId, bool $standingOnly = false, ?Closure $still = null): Builder
    {
        return DB::table($table)->where('patient_id', $patientId)->whereIn('id', $ids)
            ->when($standingOnly, static fn (Builder $standing) => $standing->whereNull('deleted_at'))
            ->when($still !== null, static fn (Builder $query) => $still($query))
            ->orderBy('id')->lockForUpdate();
    }

    private function deleteDependents(string $table, int $id, int $patientId): void
    {
        if ($table === 'phr_eobs') {
            // A fill's link to one of the claim's lines, and the lines of its correction history.
            DB::table('phr_medication_fill_evidence')
                ->whereIn('eob_line_id', static fn (Builder $lines) => $lines->select('id')->from('phr_eob_lines')->where('eob_id', $id))
                ->delete();
            DB::table('phr_eob_correction_lines')
                ->whereIn('correction_id', static fn (Builder $corrections) => $corrections->select('id')->from('phr_eob_corrections')->where('eob_id', $id))
                ->delete();
        }
        if ($table === 'phr_documents') {
            // Evidence that a fill was also read from this document goes when it names nothing
            // else; a row that also names a claim line stays, and its foreign key clears the
            // document. A fill lists the document in evidence_document_ids either way, even
            // while the document is deleted, so every fill that loses it moves, for
            // changes.list and updated_after (#478, #496); the rows change by the query
            // builder and by the key, which no model event follows.
            $evidence = DB::table('phr_medication_fill_evidence')->where('document_id', $id);
            $fillIds = (clone $evidence)->distinct()->pluck('fill_id')->map(static fn (mixed $fillId): int => (int) $fillId)->all();
            (clone $evidence)->whereNull('eob_line_id')->delete();
            $this->touch('phr_medication_fills', $fillIds, $patientId, 'documents', $id, standingOnly: true);
        }
        foreach (self::DEPENDENTS[$table] ?? [] as [$child, $column]) {
            DB::table($child)->where($column, $id)->delete();
        }
    }

    /** @return array{patient_id: int, resource_type: string, record_id: int, deleted_at: mixed, purged_at: Carbon} */
    private function ledgerRow(int $patientId, string $type, int $id, mixed $deletedAt): array
    {
        return ['patient_id' => $patientId, 'resource_type' => $type, 'record_id' => $id, 'deleted_at' => $deletedAt, 'purged_at' => now()];
    }
}
