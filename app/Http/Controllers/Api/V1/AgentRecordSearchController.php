<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PHR\Access\PhrPatientAccessService;
use App\Support\AgentApi\AgentApiUpdateWindow;
use App\Support\AgentApi\AgentClinicalRecordVersion;
use App\Support\AgentApi\AgentRecordCursor;
use App\Support\AgentApi\AgentRecordSearchCatalog;
use App\Support\PHR\PhrMedicationCategory;
use App\Support\PHR\PhrRecordLifecycle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * @phpstan-type SearchDefinition array{
 *   model: class-string<Model>, event: non-empty-list<string>, summary: non-empty-list<string>,
 *   q: list<string>, provider: list<string>, facility: list<string>, codes: list<string>, code_arrays: list<string>,
 *   sources: list<string>, review: list<string>, source_document: bool, columns?: non-empty-list<string>, scope?: string
 * }
 * @phpstan-type RecordCursor array{event_at: string, resource_type: string, id: int}
 * @phpstan-type ProjectedRecord array{cursor: RecordCursor, payload: array<string, mixed>}
 */
final class AgentRecordSearchController extends Controller
{
    public function __construct(
        private PhrPatientAccessService $accessService,
        private AgentClinicalRecordVersion $versions,
    ) {}

    public function search(Request $request, int $patient): JsonResponse
    {
        return $this->respond($request, $patient, 'search');
    }

    public function timeline(Request $request, int $patient): JsonResponse
    {
        return $this->respond($request, $patient, 'timeline');
    }

    /**
     * Return current resource states that changed within a fixed snapshot.
     * Removed/retracted records become tombstones so a synchronizer never has
     * to infer deletion from their absence in an ordinary list response.
     */
    public function changes(Request $request, int $patient): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['sometimes', 'integer', 'between:1,100'],
            'cursor' => ['sometimes', 'string', 'max:2048'],
            'resource_type' => ['sometimes', 'array', 'min:1', 'max:'.AgentRecordSearchCatalog::RESOURCE_TYPE_COUNT],
            'resource_type.*' => ['string', 'distinct', Rule::in(AgentRecordSearchCatalog::ids())],
            'updated_after' => ['sometimes', 'date'],
            'watermark' => ['sometimes', 'date'],
        ]);
        $resolvedPatient = $this->accessService->accessiblePatientWithCurrentGrant(
            $patient,
            (int) $request->user('api')?->id,
        );
        $limit = (int) ($validated['limit'] ?? 25);
        $cursor = AgentRecordCursor::decode(isset($validated['cursor']) ? (string) $validated['cursor'] : null);
        $watermark = Carbon::parse((string) ($validated['watermark'] ?? now()))->utc();
        $records = collect();

        foreach ($this->resourceTypes($request, $validated) as $type) {
            $records = $records->concat($this->changesForType(
                (string) $type,
                AgentRecordSearchCatalog::definition((string) $type),
                (int) $resolvedPatient->id,
                $validated,
                $cursor,
                $watermark,
                $limit + 1,
            ));
        }
        $ordered = $records->sort(fn (array $left, array $right): int => $this->compare($left, $right))->values();
        $hasMore = $ordered->count() > $limit;
        $page = $ordered->take($limit)->values();
        $last = $page->last();

        return response()->json([
            'patient_id' => (int) $resolvedPatient->id,
            'data' => $page->map(fn (array $change): array => $change['payload'])->values(),
            'pagination' => [
                'limit' => $limit,
                'has_more' => $hasMore,
                'next_cursor' => $hasMore && is_array($last) ? AgentRecordCursor::encode($last['cursor']) : null,
                'watermark' => $watermark->toIso8601String(),
            ],
        ]);
    }

    private function respond(Request $request, int $patient, string $view): JsonResponse
    {
        $validated = $request->validate($this->rules());
        $resolvedPatient = $this->accessService->accessiblePatientWithCurrentGrant(
            $patient,
            (int) $request->user('api')?->id,
        );
        $limit = (int) ($validated['limit'] ?? 25);
        $cursor = AgentRecordCursor::decode(isset($validated['cursor']) ? (string) $validated['cursor'] : null);
        $types = $this->resourceTypes($request, $validated);
        $records = collect();

        foreach ($types as $type) {
            $definition = AgentRecordSearchCatalog::definition((string) $type);
            $records = $records->concat($this->recordsForType(
                (string) $type,
                $definition,
                (int) $resolvedPatient->id,
                $validated,
                $cursor,
                $limit + 1,
            ));
        }

        $ordered = $records
            ->sort(fn (array $left, array $right): int => $this->compare($left, $right))
            ->values();
        $hasMore = $ordered->count() > $limit;
        $page = $ordered->take($limit)->values();
        $last = $page->last();

        return response()->json([
            'view' => $view,
            'patient_id' => $resolvedPatient->id,
            'data' => $page->map(fn (array $record): array => $record['payload'])->values(),
            'pagination' => [
                'limit' => $limit,
                'has_more' => $hasMore,
                'next_cursor' => $hasMore && is_array($last)
                    ? AgentRecordCursor::encode($last['cursor'])
                    : null,
            ],
        ]);
    }

    /**
     * The requested types, or every type the token may read. A type behind a
     * further scope (documents, behind documents:read) is left out of the
     * default, and naming it without that scope is refused.
     *
     * @param  array<string, mixed>  $validated
     * @return list<string>
     */
    private function resourceTypes(Request $request, array $validated): array
    {
        $readable = static fn (string $type): bool => ($scope = AgentRecordSearchCatalog::requiredScope($type)) === null
            || (bool) $request->user('api')?->tokenCan($scope);
        if (! isset($validated['resource_type'])) {
            return array_values(array_filter(AgentRecordSearchCatalog::ids(), $readable));
        }
        $types = array_values(array_map(strval(...), (array) $validated['resource_type']));
        foreach ($types as $type) {
            abort_unless($readable($type), 403, "Reading {$type} needs the ".AgentRecordSearchCatalog::requiredScope($type).' scope.');
        }

        return $types;
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'limit' => ['sometimes', 'integer', 'between:1,100'],
            'cursor' => ['sometimes', 'string', 'max:2048'],
            'resource_type' => ['sometimes', 'array', 'min:1', 'max:'.AgentRecordSearchCatalog::RESOURCE_TYPE_COUNT],
            'resource_type.*' => ['string', 'distinct', Rule::in(AgentRecordSearchCatalog::ids())],
            'q' => ['sometimes', 'string', 'max:200'],
            'date_from' => ['sometimes', 'date'],
            'date_to' => ['sometimes', 'date', 'after_or_equal:date_from'],
            'provider' => ['sometimes', 'string', 'max:200'],
            'facility' => ['sometimes', 'string', 'max:200'],
            'code' => ['sometimes', 'string', 'max:100'],
            'source' => ['sometimes', 'string', 'max:100'],
            'review_status' => ['sometimes', 'string', 'max:50'],
            'updated_after' => ['sometimes', 'date'],
            'updated_before' => ['sometimes', 'date', 'after_or_equal:updated_after'],
            // Medication settings (#413); records of other types are unaffected.
            'medication_category' => ['sometimes', 'array', 'min:1', 'max:'.count(PhrMedicationCategory::FILTERS)],
            'medication_category.*' => ['string', 'distinct', Rule::in(PhrMedicationCategory::FILTERS)],
        ];
    }

    /**
     * @param  SearchDefinition  $definition
     * @param  array<string, mixed>  $validated
     * @param  RecordCursor|null  $cursor
     * @return Collection<int, ProjectedRecord>
     */
    private function recordsForType(
        string $type,
        array $definition,
        int $patientId,
        array $validated,
        ?array $cursor,
        int $limit,
    ): Collection {
        /** @var class-string<Model> $modelClass */
        $modelClass = $definition['model'];
        $model = new $modelClass;
        $eventColumns = array_map(
            fn (string $column): string => $model->qualifyColumn($column),
            $definition['event'],
        );
        $eventExpression = count($eventColumns) === 1
            ? $eventColumns[0]
            : 'COALESCE('.implode(', ', $eventColumns).')';
        $query = $modelClass::query()
            ->where($model->qualifyColumn('patient_id'), $patientId)
            ->addSelect($this->columns($definition, $model))
            ->selectRaw("{$eventExpression} as agent_event_at");

        PhrRecordLifecycle::scopeLive($query);
        AgentApiUpdateWindow::apply($query, $validated, $model->qualifyColumn('patient_id'));
        $this->applyFilters($query, $definition, $validated, $eventExpression);
        if ($type === 'medications' && isset($validated['medication_category'])) {
            PhrMedicationCategory::scope($query, array_values(array_map('strval', (array) $validated['medication_category'])), $model->qualifyColumn('category'));
        }
        $this->applyCursor($query, $type, $cursor, $eventExpression, $model->qualifyColumn('id'));

        $records = [];
        foreach ($query
            ->orderByRaw("{$eventExpression} DESC")
            ->orderByDesc($model->qualifyColumn('id'))
            ->limit($limit)
            ->get() as $record) {
            $records[] = $this->project($type, $definition, $record);
        }

        return collect($records);
    }

    /**
     * @param  SearchDefinition  $definition
     * @param  array<string, mixed>  $validated
     * @param  RecordCursor|null  $cursor
     * @return Collection<int, array{cursor: RecordCursor, payload: array{resource_type: string, id: int, patient_id: int, change_type: string, changed_at: string, data?: array<string, mixed>, version?: string}}>
     */
    private function changesForType(
        string $type,
        array $definition,
        int $patientId,
        array $validated,
        ?array $cursor,
        Carbon $watermark,
        int $limit,
    ): Collection {
        /** @var class-string<Model> $modelClass */
        $modelClass = $definition['model'];
        $model = new $modelClass;
        $updatedAt = $model->qualifyColumn('updated_at');
        $query = $modelClass::query();
        if (in_array(SoftDeletes::class, class_uses_recursive($modelClass), true)) {
            $query->withoutGlobalScope(SoftDeletingScope::class);
        }
        $query
            ->where($model->qualifyColumn('patient_id'), $patientId)
            ->addSelect($this->columns($definition, $model))
            ->selectRaw("{$updatedAt} as agent_event_at")
            ->where($updatedAt, '<=', $watermark);
        if (isset($validated['updated_after'])) {
            $query->where($updatedAt, '>=', Carbon::parse((string) $validated['updated_after'])->utc());
        }
        $this->applyCursor($query, $type, $cursor, $updatedAt, $model->qualifyColumn('id'));

        $records = [];
        foreach ($query->orderByDesc($updatedAt)->orderByDesc($model->qualifyColumn('id'))->limit($limit)->get() as $record) {
            $projected = $this->project($type, $definition, $record);
            $lifecycle = PhrRecordLifecycle::of($record);
            $eventAt = (string) $record->getAttribute('agent_event_at');
            $payload = $lifecycle === PhrRecordLifecycle::ACTIVE
                ? [
                    'resource_type' => $type,
                    'id' => (int) $record->getKey(),
                    'patient_id' => $patientId,
                    'change_type' => 'upsert',
                    'changed_at' => Carbon::parse($eventAt)->toIso8601String(),
                    'data' => $projected['payload'],
                ]
                : [
                    'resource_type' => $type,
                    'id' => (int) $record->getKey(),
                    'patient_id' => $patientId,
                    'change_type' => $lifecycle,
                    'changed_at' => Carbon::parse($eventAt)->toIso8601String(),
                ];
            if ($lifecycle === PhrRecordLifecycle::DELETED) {
                // A deleted record's version is what records.restore takes (#468).
                $payload['version'] = $this->versions->tombstone($type, $record);
            }
            $records[] = ['cursor' => $projected['cursor'], 'payload' => $payload];
        }

        return collect($records);
    }

    /**
     * Every column, unless the type names the few it projects (a document's
     * extracted text is never read here).
     *
     * @param  SearchDefinition  $definition
     * @return list<string>
     */
    private function columns(array $definition, Model $model): array
    {
        return array_map(
            static fn (string $column): string => $model->qualifyColumn($column),
            $definition['columns'] ?? ['*'],
        );
    }

    /**
     * @param  Builder<Model>  $query
     * @param  SearchDefinition  $definition
     * @param  array<string, mixed>  $validated
     */
    private function applyFilters(Builder $query, array $definition, array $validated, string $eventExpression): void
    {
        if (isset($validated['date_from'])) {
            $query->whereRaw("{$eventExpression} >= ?", [Carbon::parse((string) $validated['date_from'])->toDateString()]);
        }
        if (isset($validated['date_to'])) {
            $query->whereRaw("{$eventExpression} <= ?", [Carbon::parse((string) $validated['date_to'])->endOfDay()->toDateTimeString()]);
        }
        foreach (['q', 'provider', 'facility'] as $filter) {
            if (! isset($validated[$filter])) {
                continue;
            }
            /** @var list<string> $columns */
            $columns = $definition[$filter];
            if ($columns === []) {
                $query->whereRaw('1 = 0');

                continue;
            }
            $literal = str_replace(
                ['!', '%', '_'],
                ['!!', '!%', '!_'],
                mb_strtolower((string) $validated[$filter]),
            );
            $needle = '%'.$literal.'%';
            $query->where(function (Builder $matches) use ($columns, $needle): void {
                foreach ($columns as $index => $column) {
                    $method = $index === 0 ? 'whereRaw' : 'orWhereRaw';
                    $matches->{$method}(
                        'LOWER('.$matches->getModel()->qualifyColumn($column).") LIKE ? ESCAPE '!'",
                        [$needle],
                    );
                }
            });
        }
        foreach (['source' => 'sources', 'review_status' => 'review'] as $filter => $key) {
            if (! isset($validated[$filter])) {
                continue;
            }
            $columns = $definition[$key];
            if ($columns === []) {
                $query->whereRaw('1 = 0');

                continue;
            }
            $value = mb_strtolower((string) $validated[$filter]);
            $query->where(function (Builder $matches) use ($columns, $value): void {
                foreach ($columns as $index => $column) {
                    $method = $index === 0 ? 'whereRaw' : 'orWhereRaw';
                    $matches->{$method}('LOWER('.$matches->getModel()->qualifyColumn($column).') = ?', [$value]);
                }
            });
        }
        if (isset($validated['code'])) {
            $this->applyCodeFilter($query, $definition, mb_strtolower((string) $validated['code']));
        }
    }

    /**
     * @param  Builder<Model>  $query
     * @param  SearchDefinition  $definition
     */
    private function applyCodeFilter(Builder $query, array $definition, string $code): void
    {
        if ($definition['codes'] === [] && $definition['code_arrays'] === []) {
            $query->whereRaw('1 = 0');

            return;
        }
        $query->where(function (Builder $matches) use ($definition, $code): void {
            $hasPredicate = false;
            foreach ($definition['codes'] as $column) {
                $method = $hasPredicate ? 'orWhereRaw' : 'whereRaw';
                $matches->{$method}('LOWER('.$matches->getModel()->qualifyColumn($column).') = ?', [$code]);
                $hasPredicate = true;
            }
            foreach ($definition['code_arrays'] as $column) {
                $method = $hasPredicate ? 'orWhereRaw' : 'whereRaw';
                $qualified = $matches->getModel()->qualifyColumn($column);
                $driver = $matches->getModel()->getConnection()->getDriverName();
                if ($driver === 'sqlite') {
                    $matches->{$method}(
                        "EXISTS (SELECT 1 FROM json_each({$qualified}) AS agent_codes WHERE LOWER(json_extract(agent_codes.value, '$.code')) = ?)",
                        [$code],
                    );
                } elseif ($driver === 'pgsql') {
                    $matches->{$method}(
                        "EXISTS (SELECT 1 FROM jsonb_array_elements(CASE WHEN jsonb_typeof(CAST({$qualified} AS jsonb)) = 'array' THEN CAST({$qualified} AS jsonb) ELSE '[]'::jsonb END) AS agent_codes WHERE LOWER(agent_codes->>'code') = ?)",
                        [$code],
                    );
                } else {
                    $escapedCode = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $code);
                    // Restrict JSON_SEARCH to array-element code fields. LOWER
                    // keeps the exact comparison case-insensitive, while the
                    // explicit escape character prevents wildcard broadening.
                    $matches->{$method}(
                        "JSON_SEARCH(LOWER({$qualified}), 'one', ?, '!', '$[*].code') IS NOT NULL",
                        [$escapedCode],
                    );
                }
                $hasPredicate = true;
            }
        });
    }

    /**
     * @param  Builder<Model>  $query
     * @param  RecordCursor|null  $cursor
     */
    private function applyCursor(Builder $query, string $type, ?array $cursor, string $eventExpression, string $idColumn): void
    {
        if ($cursor === null) {
            return;
        }
        $typeOrder = strcmp($type, $cursor['resource_type']);
        $query->where(function (Builder $after) use ($cursor, $eventExpression, $idColumn, $typeOrder): void {
            $after->whereRaw("{$eventExpression} < ?", [$cursor['event_at']]);
            if ($typeOrder > 0) {
                $after->orWhereRaw("{$eventExpression} = ?", [$cursor['event_at']]);
            } elseif ($typeOrder === 0) {
                $after->orWhereRaw("{$eventExpression} = ? AND {$idColumn} < ?", [$cursor['event_at'], $cursor['id']]);
            }
        });
    }

    /**
     * @param  SearchDefinition  $definition
     * @return ProjectedRecord
     */
    private function project(string $type, array $definition, Model $record): array
    {
        $eventAt = (string) $record->getAttribute('agent_event_at');
        $first = function (array $columns) use ($record): ?string {
            foreach ($columns as $column) {
                $value = $record->getAttribute($column);
                if (is_scalar($value) && trim((string) $value) !== '') {
                    return (string) $value;
                }
            }

            return null;
        };
        $codes = [];
        foreach (array_merge($definition['codes'], $definition['code_arrays']) as $column) {
            $value = $record->getAttribute($column);
            $values = is_array($value) ? $value : [$value];
            foreach ($values as $item) {
                $code = is_array($item) ? ($item['code'] ?? null) : $item;
                if (is_scalar($code) && trim((string) $code) !== '') {
                    $codes[(string) $code] = (string) $code;
                }
            }
        }
        $summary = $first($definition['summary']);
        // A medication off the home list says which list it is on: a hospital order
        // is not something the patient takes at home (#413).
        $category = $type === 'medications' ? $record->getAttribute('category') : null;
        if ($summary !== null && is_string($category) && ! PhrMedicationCategory::isHomeList($category)) {
            $summary .= ' ('.PhrMedicationCategory::label($category).')';
        }
        // A transition says what happened and when in the stay: "Held at admission".
        $phase = $type === 'medication-transitions' ? $record->getAttribute('phase') : null;
        if ($summary !== null && is_string($phase) && $phase !== '') {
            $summary = ucfirst($summary).' at '.$phase;
        }
        $payload = [
            'resource_type' => $type,
            'id' => (int) $record->getKey(),
            'patient_id' => (int) $record->getAttribute('patient_id'),
            'event_at' => Carbon::parse($eventAt)->toIso8601String(),
            'updated_at' => $record->getAttribute('updated_at')?->toIso8601String(),
            'summary' => $summary,
            'provider' => $first($definition['provider']),
            'facility' => $first($definition['facility']),
            'codes' => array_values($codes),
            'source' => $first($definition['sources']),
            'review_status' => $first($definition['review']),
            'source_document_id' => $definition['source_document']
                ? $record->getAttribute('source_document_id')
                : null,
        ];

        return [
            'cursor' => ['event_at' => $eventAt, 'resource_type' => $type, 'id' => (int) $record->getKey()],
            'payload' => $payload,
        ];
    }

    /**
     * @param  ProjectedRecord  $left
     * @param  ProjectedRecord  $right
     */
    private function compare(array $left, array $right): int
    {
        return strcmp($right['cursor']['event_at'], $left['cursor']['event_at'])
            ?: strcmp($left['cursor']['resource_type'], $right['cursor']['resource_type'])
            ?: ($right['cursor']['id'] <=> $left['cursor']['id']);
    }
}
