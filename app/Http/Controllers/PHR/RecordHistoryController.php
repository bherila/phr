<?php

namespace App\Http\Controllers\PHR;

use App\Http\Controllers\Controller;
use App\Models\PhrAgentRecordChange;
use App\Models\PhrPatient;
use App\Models\PhrPatientAccessEvent;
use App\Models\User;
use App\Services\PHR\Access\PhrPatientAccessRecorder;
use App\Services\PHR\Access\PhrPatientAccessService;
use App\Services\PHR\Records\PhrRecordRestoreService;
use App\Services\PHR\Records\RecordRestoreRefused;
use App\Support\AgentApi\AgentClinicalRecordVersion;
use App\Support\AgentApi\AgentRecordSearchCatalog;
use App\Support\PHR\PhrDeletedRecordRetention;
use App\Support\PHR\PhrDeletionCascade;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Laravel\Passport\Passport;

/**
 * A patient's History page (#468): what connected apps changed, record by record, the
 * records deleted from the patient, with a restore for each, and who opened its records
 * (#492). All are for people who can edit the patient, who are also the ones who may
 * restore; a viewer is refused.
 */
final class RecordHistoryController extends Controller
{
    /** Most deleted records one page lists, newest first. */
    public const int DELETED_LIMIT = 200;

    /** Most change rows one page lists. */
    public const int CHANGES_LIMIT = 50;

    /** Most access events one page lists. */
    public const int ACCESS_LIMIT = 50;

    public function __construct(
        private PhrPatientAccessService $accessService,
        private PhrRecordRestoreService $restores,
        private AgentClinicalRecordVersion $versions,
    ) {}

    /**
     * Every soft-deleted record of the patient, newest first, saying who deleted it: the
     * connected app whose change log holds this delete (its row's version is the tombstone's),
     * or else a person in PHR. A health log's entries deleted with it are counted on the log,
     * which brings them back; an entry deleted on its own is listed.
     */
    public function deleted(Request $request, int $patient): JsonResponse
    {
        $validated = $request->validate([
            'resource_type' => ['sometimes', 'string', Rule::in(AgentRecordSearchCatalog::ids())],
        ]);
        $resolved = $this->editablePatient($request, $patient);
        $types = isset($validated['resource_type']) ? [(string) $validated['resource_type']] : AgentRecordSearchCatalog::ids();

        $rows = [];
        foreach ($types as $type) {
            foreach ($this->deletedOfType($resolved, $type) as $record) {
                $rows[] = ['type' => $type, 'record' => $record];
            }
        }
        usort($rows, static fn (array $left, array $right): int => [(string) $right['record']->getRawOriginal('deleted_at'), $right['type'], $right['record']->getKey()]
            <=> [(string) $left['record']->getRawOriginal('deleted_at'), $left['type'], $left['record']->getKey()]);
        $truncated = count($rows) > self::DELETED_LIMIT;
        $rows = array_slice($rows, 0, self::DELETED_LIMIT);

        $tombstones = [];
        foreach ($rows as $index => $row) {
            $tombstones[$index] = $this->versions->tombstone($row['type'], $row['record']);
        }
        $deleters = $tombstones === [] ? collect() : PhrAgentRecordChange::query()
            ->where('patient_id', $resolved->id)
            ->where('action', PhrAgentRecordChange::DELETED)
            ->whereIn('version_after', array_values($tombstones))
            ->get(['version_after', 'client_name', 'oauth_client_id'])
            ->keyBy('version_after');
        $logIds = [];
        foreach ($rows as $row) {
            if ($row['type'] === 'health-logs') {
                $logIds[] = (int) $row['record']->getKey();
            }
        }
        $entriesWithLog = $this->entriesDeletedWithLogs((int) $resolved->id, $logIds);

        $records = [];
        foreach ($rows as $index => $row) {
            /** @var Model $record */
            $record = $row['record'];
            $deleter = $deleters->get($tombstones[$index]);
            $deletedAt = $record->getRawOriginal('deleted_at');
            $records[] = [
                'resource_type' => $row['type'],
                'id' => (int) $record->getKey(),
                'label' => $this->label($row['type'], $record),
                'deleted_at' => Carbon::parse((string) $deletedAt)->toIso8601String(),
                // When phr:deleted-records:purge removes it for good (#469); null while the purge is off.
                'purge_at' => PhrDeletedRecordRetention::purgeAt($deletedAt)?->toIso8601String(),
                'deleted_by' => $deleter instanceof PhrAgentRecordChange
                    ? ['kind' => 'app', 'name' => $deleter->client_name, 'client_id' => $deleter->oauth_client_id]
                    : ['kind' => 'person', 'name' => null, 'client_id' => null],
                'version' => $tombstones[$index],
                'health_log_id' => $row['type'] === 'health-log-entries' ? (int) $record->getAttribute('health_log_id') : null,
                'entries_deleted_with' => $row['type'] === 'health-logs' ? ($entriesWithLog[(int) $record->getKey()] ?? 0) : null,
                'blocked_reason' => match (true) {
                    $row['type'] === 'health-log-entries' && (bool) $record->getAttribute('log_deleted') => RecordRestoreRefused::PARENT_DELETED,
                    PhrDeletedRecordRetention::isDue($deletedAt) => RecordRestoreRefused::PURGED,
                    default => null,
                },
            ];
        }

        return response()->json([
            'records' => $records,
            'truncated' => $truncated,
            'limit' => self::DELETED_LIMIT,
            'retention_days' => PhrDeletedRecordRetention::days(),
        ]);
    }

    /** A person's restore from the page: the record as it is deleted now, or the version they saw. */
    public function restore(Request $request, int $patient, string $type, int $record): JsonResponse
    {
        $validated = $request->validate([
            'expected_version' => ['sometimes', 'nullable', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $resolved = $this->editablePatient($request, $patient);
        try {
            $result = $this->restores->restore($resolved, $type, $record, isset($validated['expected_version']) ? (string) $validated['expected_version'] : null);
        } catch (RecordRestoreRefused $refused) {
            return response()->json(['message' => $refused->getMessage(), 'reason' => $refused->reason], 409);
        }

        return response()->json([
            'outcome' => $result->outcome,
            'resource_type' => $result->resourceType,
            'id' => (int) $result->record->getKey(),
            'review_status' => $result->record->getAttribute('review_status'),
            'restored_with' => $result->restoredWith,
        ]);
    }

    /**
     * The patient's connected-app change log, newest first, filtered by app and action. A
     * delete whose record is still deleted, by that same delete, can be restored from here.
     */
    public function changes(Request $request, int $patient): JsonResponse
    {
        $validated = $request->validate([
            'client_id' => ['sometimes', 'string', 'max:64'],
            'action' => ['sometimes', 'string', Rule::in(PhrAgentRecordChange::ACTIONS)],
            'before_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $resolved = $this->editablePatient($request, $patient);

        $query = PhrAgentRecordChange::query()->where('patient_id', $resolved->id)->with('actingUser:id,name');
        if (isset($validated['client_id'])) {
            $query->where('oauth_client_id', (string) $validated['client_id']);
        }
        if (isset($validated['action'])) {
            $query->where('action', (string) $validated['action']);
        }
        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }
        $page = $query->orderByDesc('id')->limit(self::CHANGES_LIMIT + 1)->get();
        $hasMore = $page->count() > self::CHANGES_LIMIT;
        $page = $page->take(self::CHANGES_LIMIT)->values();
        $restorable = $this->restorableDeletes((int) $resolved->id, $page->all());

        $apps = PhrAgentRecordChange::query()->where('patient_id', $resolved->id)
            ->select('oauth_client_id')->selectRaw('MAX(id) as latest_id')->groupBy('oauth_client_id')->get();
        $latestNames = PhrAgentRecordChange::query()->whereIn('id', $apps->pluck('latest_id')->all())->pluck('client_name', 'oauth_client_id');
        $currentNames = Passport::client()->newQuery()->whereIn('id', $apps->pluck('oauth_client_id')->all())->pluck('name', 'id');

        return response()->json([
            'changes' => $page->map(fn (PhrAgentRecordChange $change): array => [
                'id' => $change->id,
                'resource_type' => $change->resource_type,
                'record_id' => $change->record_id,
                'action' => $change->action,
                'related_resource_type' => $change->related_resource_type,
                'related_record_id' => $change->related_record_id,
                'client_id' => $change->oauth_client_id,
                'client_name' => $change->client_name,
                'acting_user_name' => $change->actingUser?->name,
                'created_at' => $change->created_at?->toIso8601String(),
                'restorable' => isset($restorable[$change->id]),
                'version' => $restorable[$change->id] ?? null,
            ])->values(),
            'apps' => $apps->map(static fn ($app): array => [
                'client_id' => (string) $app->oauth_client_id,
                'name' => $currentNames->get($app->oauth_client_id) ?? $latestNames->get($app->oauth_client_id),
            ])->sortBy(static fn (array $app): string => mb_strtolower((string) $app['name']))->values(),
            'actions' => PhrAgentRecordChange::ACTIONS,
            'next_before_id' => $hasMore ? $page->last()?->id : null,
        ]);
    }

    /**
     * Who opened the patient's records in PHR (#492), newest first, filtered by person, kind
     * and a time range (`from` inclusive, `to` exclusive; the page sends the viewer's local
     * day boundaries). For the owner and managers, like the rest of History.
     */
    public function access(Request $request, int $patient): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['sometimes', 'integer', 'min:1'],
            'kind' => ['sometimes', 'string', Rule::in(PhrPatientAccessEvent::KINDS)],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
            'before_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $resolved = $this->editablePatient($request, $patient);
        $timezone = (string) config('app.timezone');

        $query = PhrPatientAccessEvent::query()->where('patient_id', $resolved->id);
        if (isset($validated['user_id'])) {
            $query->where('user_id', (int) $validated['user_id']);
        }
        if (isset($validated['kind'])) {
            $query->where('kind', (string) $validated['kind']);
        }
        if (isset($validated['from'])) {
            $query->where('occurred_at', '>=', Carbon::parse((string) $validated['from'])->setTimezone($timezone));
        }
        if (isset($validated['to'])) {
            $query->where('occurred_at', '<', Carbon::parse((string) $validated['to'])->setTimezone($timezone));
        }
        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }
        $page = $query->orderByDesc('id')->limit(self::ACCESS_LIMIT + 1)->get();
        $hasMore = $page->count() > self::ACCESS_LIMIT;
        $page = $page->take(self::ACCESS_LIMIT)->values();

        $userIds = PhrPatientAccessEvent::query()->where('patient_id', $resolved->id)->whereNotNull('user_id')->distinct()->pluck('user_id')->all();
        $names = User::query()->whereIn('id', $userIds)->get(['id', 'name', 'email'])
            ->mapWithKeys(static fn (User $user): array => [(int) $user->id => self::personName($user)]);

        return response()->json([
            'events' => $page->map(static fn (PhrPatientAccessEvent $event): array => [
                'id' => $event->id,
                'user_id' => $event->user_id,
                'user_name' => $event->user_id === null ? null : $names->get($event->user_id),
                'kind' => $event->kind,
                'resource_type' => $event->resource_type,
                'resource_id' => $event->resource_id,
                'occurred_at' => $event->occurred_at->toIso8601String(),
            ])->values(),
            'people' => $names->map(static fn (?string $name, int $id): array => ['user_id' => $id, 'name' => $name])
                ->sortBy(static fn (array $person): string => mb_strtolower((string) $person['name']))->values(),
            'kinds' => PhrPatientAccessEvent::KINDS,
            'next_before_id' => $hasMore ? $page->last()?->id : null,
            'retention_days' => PhrPatientAccessRecorder::retentionDays(),
        ]);
    }

    private static function personName(User $user): ?string
    {
        foreach ([$user->name, $user->email] as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }

    private function editablePatient(Request $request, int $patient): PhrPatient
    {
        return $this->accessService->writablePatient($patient, (int) $request->user()?->id);
    }

    /** @return list<Model> */
    private function deletedOfType(PhrPatient $patient, string $type): array
    {
        $definition = AgentRecordSearchCatalog::definition($type);
        /** @var class-string<Model> $modelClass */
        $modelClass = $definition['model'];
        $model = new $modelClass;
        $table = $model->getTable();
        $columns = array_map(static fn (string $column): string => $table.'.'.$column, $definition['columns'] ?? ['*']);
        $query = $modelClass::query()->withoutGlobalScope(SoftDeletingScope::class)->whereNotNull($table.'.deleted_at')
            ->where($table.'.patient_id', $patient->id)->select($columns);
        if ($type === 'health-log-entries') {
            // The entries deleted with their log come back with it, so the log stands for them.
            // One deleted on its own, even in the same second, is listed (#476).
            $query->whereNotExists(static fn (QueryBuilder $logs) => PhrDeletionCascade::joins($logs->selectRaw('1')->from('phr_health_logs')
                ->whereColumn('phr_health_logs.id', $table.'.health_log_id')
                ->whereNotNull('phr_health_logs.deleted_at'), $table, 'phr_health_logs'))
                ->selectSub(static fn (QueryBuilder $logs) => $logs->selectRaw('COUNT(*)')->from('phr_health_logs')
                    ->whereColumn('phr_health_logs.id', $table.'.health_log_id')->whereNotNull('phr_health_logs.deleted_at'), 'log_deleted');
        }

        return $query->orderByDesc($table.'.deleted_at')->orderByDesc($table.'.id')->limit(self::DELETED_LIMIT + 1)->get()->all();
    }

    /**
     * @param  list<int>  $logIds
     * @return array<int, int> log id => entries deleted with it
     */
    private function entriesDeletedWithLogs(int $patientId, array $logIds): array
    {
        if ($logIds === []) {
            return [];
        }
        $counts = PhrDeletionCascade::joins(DB::table('phr_health_log_entries as entries')
            ->join('phr_health_logs as logs', 'logs.id', '=', 'entries.health_log_id')
            ->whereNotNull('entries.deleted_at')->whereNotNull('logs.deleted_at'), 'entries', 'logs')
            ->where('entries.patient_id', $patientId)
            ->whereIn('entries.health_log_id', $logIds)
            ->groupBy('entries.health_log_id')
            ->selectRaw('entries.health_log_id as log_id, COUNT(*) as aggregate')
            ->get();
        $map = [];
        foreach ($counts as $row) {
            $map[(int) $row->log_id] = (int) $row->aggregate;
        }

        return $map;
    }

    private function label(string $type, Model $record): ?string
    {
        foreach (AgentRecordSearchCatalog::definition($type)['summary'] as $column) {
            $value = $record->getAttribute($column);
            if (is_scalar($value) && trim((string) $value) !== '') {
                return mb_strimwidth((string) $value, 0, 200, '…');
            }
        }

        return null;
    }

    /**
     * The delete rows whose record is still deleted by that very delete, with the tombstone
     * version a restore of it sends.
     *
     * @param  list<PhrAgentRecordChange>  $changes
     * @return array<int, string> change id => tombstone version
     */
    private function restorableDeletes(int $patientId, array $changes): array
    {
        $byType = [];
        foreach ($changes as $change) {
            if ($change->action === PhrAgentRecordChange::DELETED && $change->record_id !== null && $change->version_after !== null
                && in_array($change->resource_type, AgentRecordSearchCatalog::ids(), true)) {
                $byType[$change->resource_type][] = $change;
            }
        }
        $restorable = [];
        foreach ($byType as $type => $rows) {
            /** @var class-string<Model> $modelClass */
            $modelClass = AgentRecordSearchCatalog::definition($type)['model'];
            $table = (new $modelClass)->getTable();
            $trashed = $modelClass::query()->withoutGlobalScope(SoftDeletingScope::class)->whereNotNull($table.'.deleted_at')->where($table.'.patient_id', $patientId)
                ->whereIn('id', array_map(static fn (PhrAgentRecordChange $change): int => (int) $change->record_id, $rows))
                ->get([$table.'.id', $table.'.deleted_at', $table.'.deletion_id'])->keyBy('id');
            foreach ($rows as $change) {
                $record = $trashed->get($change->record_id);
                if ($record instanceof Model && hash_equals($this->versions->tombstone($type, $record), (string) $change->version_after)) {
                    $restorable[$change->id] = (string) $change->version_after;
                }
            }
        }

        return $restorable;
    }
}
