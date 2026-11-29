<?php

namespace App\Services\AgentApi;

use App\Models\PhrAgentRecordChange;
use App\Support\AgentApi\AgentClinicalRecordVersion;
use App\Support\AgentApi\AgentRecordSearchCatalog;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Passport;
use WeakMap;

/**
 * The one place a connected app's change to a patient record is written down (#468).
 *
 * Every record type changes.list follows is observed through its model events: while a
 * request that came in through the agent API (REST or MCP, which AuditAgentApiRequest
 * marks) is being handled, each record it creates, updates, deletes, restores or retracts
 * gets one row. The row is written by the model event, so inside the write's own
 * transaction: a write that is refused or rolls back leaves none. Links, which are rows of
 * their own tables and not record columns, and import review decisions are recorded by
 * the shared services that make them, through {@see self::link()} and
 * {@see self::importDecision()}; a document's addendum or amendment link, which is part
 * of what the document says, through {@see self::around()}. Outside an agent request (the browser, a queued job, a
 * console command) nothing is recorded.
 *
 * One request touching a record several times (a restore saves it; an upsert creates then
 * refreshes) still makes one row: the row is keyed by request, type and id, keeps the
 * first version before and takes the last version after. A save that leaves the record's
 * version as it was (a touch of updated_at) is not a change and makes none.
 */
final class AgentRecordChangeRecorder
{
    /** The request attribute AuditAgentApiRequest sets: its request id, which the rows carry. */
    public const string REQUEST_ATTRIBUTE = 'phr.agent_api_request_id';

    /** What wins when one request does several things to a record. */
    private const array PRECEDENCE = [
        PhrAgentRecordChange::REVIEWED => 1,
        PhrAgentRecordChange::LINKED => 1,
        PhrAgentRecordChange::UNLINKED => 1,
        PhrAgentRecordChange::UPDATED => 2,
        PhrAgentRecordChange::RETRACTED => 3,
        PhrAgentRecordChange::RESTORED => 3,
        PhrAgentRecordChange::DELETED => 4,
        PhrAgentRecordChange::CREATED => 4,
    ];

    /** Columns whose change alone is a review decision rather than an edit. */
    private const array REVIEW_COLUMNS = ['review_status', 'review_flags', 'reviewed_at', 'reviewed_by_user_id', 'updated_at'];

    private int $suspended = 0;

    /** @var array<string, array{action: string, before: string|null}> request|type|id => what was written */
    private array $written = [];

    /** @var WeakMap<Model, string|null> the version a record had when its delete or restore began */
    private WeakMap $pending;

    /** @var array<string, string|null> */
    private array $clientNames = [];

    public function __construct(
        private readonly Application $app,
        private readonly AgentClinicalRecordVersion $versions,
    ) {
        $this->pending = new WeakMap;
    }

    /** Observe every record type changes.list follows. */
    public static function observe(Application $app): void
    {
        $recorder = static fn (): self => $app->make(self::class);
        $events = $app->make(Dispatcher::class);
        foreach (self::modelTypes() as $modelClass => $type) {
            $modelClass::created(static fn (Model $model) => $recorder()->created($model, $type));
            $modelClass::updated(static fn (Model $model) => $recorder()->updated($model, $type));
            $modelClass::deleting(static fn (Model $model) => $recorder()->beginning($model));
            $modelClass::deleted(static fn (Model $model) => $recorder()->deleted($model, $type));
            // Every tracked type is soft-deleted; these are SoftDeletes' own events.
            $events->listen('eloquent.restoring: '.$modelClass, static fn (Model $model) => $recorder()->restoring($model, $type));
            $events->listen('eloquent.restored: '.$modelClass, static fn (Model $model) => $recorder()->restored($model, $type));
        }
    }

    /** @return array<class-string<Model>, string> model class => resource type */
    public static function modelTypes(): array
    {
        $types = [];
        foreach (AgentRecordSearchCatalog::ids() as $type) {
            $types[AgentRecordSearchCatalog::definition($type)['model']] = $type;
        }

        return $types;
    }

    /** The resource type a record is recorded under, or null for an untracked model. */
    public static function typeOf(Model $record): ?string
    {
        return self::modelTypes()[$record::class] ?? null;
    }

    /**
     * A record linked to, or unlinked from, a visit or an episode. The link is a row of its
     * own, so it changes no version; the row names the other side.
     */
    public function link(int $patientId, string $resourceType, int $recordId, string $relatedType, ?int $relatedId, bool $linked): void
    {
        $this->write($patientId, $resourceType, $recordId, $linked ? PhrAgentRecordChange::LINKED : PhrAgentRecordChange::UNLINKED, null, null, $relatedType, $relatedId);
    }

    /**
     * Run `$change`, which changes a row of another table that is part of what `$record`
     * says (a document's addendum or amendment link, PhrDocumentRelations), and record it
     * as an update of the record (#476). The record's own columns may not change, and
     * within the second updated_at resolves it may fire no event at all, so the versions
     * are read from the stored rows before and after. A save of the record in the same
     * request merges into this row, which keeps this version before.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public function around(Model $record, Closure $change): mixed
    {
        $type = self::typeOf($record);
        if ($type === null || ! $record->exists || ! $this->recording()) {
            return $change();
        }
        $before = $this->currentVersion($record);
        $result = $change();
        $after = $this->currentVersion($record);
        if ($before !== $after) {
            $this->write((int) $record->getAttribute('patient_id'), $type, (int) $record->getKey(), PhrAgentRecordChange::UPDATED, $before, $after);
        }

        return $result;
    }

    /** A decision about a record that changes none of its columns (a fill's answer about its claim). */
    public function reviewed(int $patientId, string $resourceType, int $recordId, ?string $relatedType = null, ?int $relatedId = null): void
    {
        $this->write($patientId, $resourceType, $recordId, PhrAgentRecordChange::REVIEWED, null, null, $relatedType, $relatedId);
    }

    /** An agent's imports.review decision on one proposal. */
    public function importDecision(int $patientId, int $resultId, bool $accepted): void
    {
        $this->write($patientId, 'import-results', $resultId, $accepted ? PhrAgentRecordChange::IMPORT_ACCEPTED : PhrAgentRecordChange::IMPORT_REJECTED, null, null);
    }

    /**
     * Run work that is not the app's own change, such as a queued job, unrecorded.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function without(Closure $work): mixed
    {
        $this->suspend();
        try {
            return $work();
        } finally {
            $this->resume();
        }
    }

    public function suspend(): void
    {
        $this->suspended++;
    }

    public function resume(): void
    {
        $this->suspended = max(0, $this->suspended - 1);
    }

    /** Whether the current request is a connected app's, so its changes are recorded. */
    public function recording(): bool
    {
        return $this->actor() !== null;
    }

    private function created(Model $model, string $type): void
    {
        if (! $this->recording()) {
            return;
        }
        $this->write((int) $model->getAttribute('patient_id'), $type, (int) $model->getKey(), PhrAgentRecordChange::CREATED, null, $this->currentVersion($model));
    }

    private function updated(Model $model, string $type): void
    {
        // A restore saves the record; restored() records it once, as a restore.
        if (! $this->recording() || $this->pending->offsetExists($model)) {
            return;
        }
        $original = clone $model;
        $original->setRawAttributes($model->getRawOriginal());
        $before = $this->versions->for($original);
        $after = $this->currentVersion($model);
        if ($before === $after) {
            return;
        }
        $changed = array_keys($model->getChanges());
        $action = match (true) {
            in_array('retracted_at', $changed, true) && $model->getAttribute('retracted_at') !== null => PhrAgentRecordChange::RETRACTED,
            array_diff($changed, self::REVIEW_COLUMNS) === [] => PhrAgentRecordChange::REVIEWED,
            default => PhrAgentRecordChange::UPDATED,
        };
        $this->write((int) $model->getAttribute('patient_id'), $type, (int) $model->getKey(), $action, $before, $after);
    }

    private function beginning(Model $model): void
    {
        if ($this->recording()) {
            $this->pending[$model] = $this->versions->for($model);
        }
    }

    private function deleted(Model $model, string $type): void
    {
        $before = $this->pending[$model] ?? null;
        unset($this->pending[$model]);
        if (! $this->recording()) {
            return;
        }
        // A soft delete leaves a tombstone, whose version records.restore asks for.
        $after = $model->getAttribute('deleted_at') !== null && $model->exists
            ? $this->versions->tombstone($type, $model)
            : null;
        $this->write((int) $model->getAttribute('patient_id'), $type, (int) $model->getKey(), PhrAgentRecordChange::DELETED, $before, $after);
    }

    private function restoring(Model $model, string $type): void
    {
        if ($this->recording()) {
            $this->pending[$model] = $this->versions->tombstone($type, $model);
        }
    }

    private function restored(Model $model, string $type): void
    {
        $before = $this->pending[$model] ?? null;
        unset($this->pending[$model]);
        if (! $this->recording()) {
            return;
        }
        $this->write((int) $model->getAttribute('patient_id'), $type, (int) $model->getKey(), PhrAgentRecordChange::RESTORED, $before, $this->currentVersion($model));
    }

    /** The version a read of the record now returns: the stored row, with its defaults and types. */
    private function currentVersion(Model $model): ?string
    {
        $fresh = $model->newQueryWithoutScopes()->whereKey($model->getKey())->first();

        return $fresh instanceof Model ? $this->versions->for($fresh) : null;
    }

    private function write(
        int $patientId,
        string $resourceType,
        int $recordId,
        string $action,
        ?string $before,
        ?string $after,
        ?string $relatedType = null,
        ?int $relatedId = null,
    ): void {
        $actor = $this->actor();
        if ($actor === null || $patientId <= 0) {
            return;
        }
        $key = $actor['request_id'].'|'.$resourceType.'|'.$recordId;
        $earlier = $this->written[$key] ?? null;
        if ($earlier !== null) {
            $merged = $action === PhrAgentRecordChange::DELETED || self::PRECEDENCE[$action] >= self::PRECEDENCE[$earlier['action']]
                ? $action
                : $earlier['action'];
            $updated = PhrAgentRecordChange::query()
                ->where('request_id', $actor['request_id'])
                ->where('resource_type', $resourceType)
                ->where('record_id', $recordId)
                ->update(['action' => $merged, 'version_after' => $after, ...($relatedType === null ? [] : ['related_resource_type' => $relatedType, 'related_record_id' => $relatedId])]);
            if ($updated > 0) {
                $this->written[$key] = ['action' => $merged, 'before' => $earlier['before']];

                return;
            }
            // The transaction that wrote the earlier row rolled back (a retried write): start again.
        }

        PhrAgentRecordChange::query()->create([
            'patient_id' => $patientId,
            'resource_type' => $resourceType,
            'record_id' => $recordId,
            'action' => $action,
            'related_resource_type' => $relatedType,
            'related_record_id' => $relatedId,
            'oauth_client_id' => $actor['client_id'],
            'client_name' => $this->clientName($actor['client_id']),
            'acting_user_id' => $actor['user_id'],
            'version_before' => $before,
            'version_after' => $after,
            'request_id' => $actor['request_id'],
            'created_at' => now(),
        ]);
        $this->written[$key] = ['action' => $action, 'before' => $before];
    }

    /** @return array{request_id: string, client_id: string, user_id: int|null}|null */
    private function actor(): ?array
    {
        if ($this->suspended > 0 || ! $this->app->bound('request')) {
            return null;
        }
        $request = $this->app->make(Request::class);
        $requestId = $request->attributes->get(self::REQUEST_ATTRIBUTE);
        if (! is_string($requestId) || $requestId === '') {
            return null;
        }
        $user = $request->user('api');
        if ($user === null) {
            return null;
        }
        $token = $user->token();
        $clientId = $token instanceof AccessToken ? ($token->toArray()['oauth_client_id'] ?? null) : null;
        if (! is_string($clientId) || ! Str::isUuid($clientId)) {
            return null;
        }
        $userId = $user->getAuthIdentifier();

        return ['request_id' => $requestId, 'client_id' => $clientId, 'user_id' => is_numeric($userId) ? (int) $userId : null];
    }

    private function clientName(string $clientId): ?string
    {
        if (! array_key_exists($clientId, $this->clientNames)) {
            $name = Passport::client()->newQuery()->whereKey($clientId)->value('name');
            $this->clientNames[$clientId] = is_string($name) && $name !== '' ? mb_substr($name, 0, 255) : null;
        }

        return $this->clientNames[$clientId];
    }
}
