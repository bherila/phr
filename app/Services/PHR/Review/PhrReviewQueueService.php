<?php

namespace App\Services\PHR\Review;

use App\GenAiProcessor\Models\GenAiImportJob;
use App\GenAiProcessor\Models\GenAiImportResult;
use App\Http\Resources\PHR\MedicationFillResource;
use App\Models\PassportClient;
use App\Models\PhrAllergy;
use App\Models\PhrCondition;
use App\Models\PhrDicomStudy;
use App\Models\PhrDocument;
use App\Models\PhrEhiPackage;
use App\Models\PhrEhiProposal;
use App\Models\PhrEhiSource;
use App\Models\PhrEhiUpload;
use App\Models\PhrEob;
use App\Models\PhrEpisode;
use App\Models\PhrGoal;
use App\Models\PhrHealthLog;
use App\Models\PhrImmunization;
use App\Models\PhrLabResult;
use App\Models\PhrMedication;
use App\Models\PhrMedicationFill;
use App\Models\PhrMedicationFillEvidence;
use App\Models\PhrMedicationTransition;
use App\Models\PhrOfficeVisit;
use App\Models\PhrPatient;
use App\Models\PhrPatientVital;
use App\Models\PhrProcedure;
use App\Services\PHR\Fills\FillEobLinker;
use App\Services\PHR\Fills\PatientNameMatcher;
use App\Services\PHR\Import\Ehi\EhiImportPresenter;
use App\Services\PHR\Import\PhrImportJobDao;
use App\Services\PHR\Import\PhrImportJobPresenter;
use App\Services\PHR\Import\PhrWithdrawalDocuments;
use App\Services\PHR\Labs\PhrLabTrends;
use App\Support\AgentApi\AgentClinicalRecordVersion;
use App\Support\PHR\DisplayPreferences;
use App\Support\PHR\PhrMedicationCategory;
use App\Support\PHR\PhrRecordLifecycle;
use App\Support\PHR\PhrReviewStatus;
use App\Support\PHR\PhrSourceWithdrawal;
use App\Support\PHR\Validation\EpisodeDataRules;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What waits for a person's review in one patient's record, read side only.
 *
 * Three existing review flows feed it, and each keeps its own decision path:
 * clinical records in `pending_review` (decided on the browser review route of
 * their section), AI import proposals (PhrImportReviewService, as the Imports
 * page and the agent API's imports.review use) and EHI export proposals
 * (EhiProposalService). Nothing here writes; clinical decisions use the same
 * locked review service in single or batch requests, and proposals keep their routes.
 *
 * The caller resolves the patient first. Every query is scoped to it and the
 * number of queries is fixed, not proportional to what is pending.
 */
final readonly class PhrReviewQueueService
{
    /** Clinical sections whose records carry a review status: page id => model. */
    public const array CLINICAL = [
        'labs' => PhrLabResult::class,
        'vitals' => PhrPatientVital::class,
        'office-visits' => PhrOfficeVisit::class,
        'medications' => PhrMedication::class,
        'medication-fills' => PhrMedicationFill::class,
        'conditions' => PhrCondition::class,
        'procedures' => PhrProcedure::class,
        'immunizations' => PhrImmunization::class,
        'allergies' => PhrAllergy::class,
        // Documents wait for review too (phr#408): only a confirmed one is exported.
        'documents' => PhrDocument::class,
        // What happened to a home medication during a stay (#414). Not a page of its own:
        // its items open the visit they belong to.
        'medication-transitions' => PhrMedicationTransition::class,
    ];

    /** Clinical review kinds with no page of their own: kind => the page their items open in. */
    public const array SECTION_PAGES = ['medication-transitions' => 'office-visits'];

    /** The browser review route's segment, where it differs from the page id. */
    public const array REVIEW_SEGMENTS = ['labs' => 'lab-results'];

    /** EHI mappings and the section their records land in. */
    public const array EHI_SECTIONS = ['immunization' => 'immunizations', 'document' => 'documents', 'lab_result' => 'labs', 'encounter' => 'office-visits'];

    /** Rows listed per section, AI import or EHI export; the rest stay countable. */
    public const int ITEM_LIMIT = 200;

    private const array SOURCE_LABELS = [
        'ccda' => 'C-CDA import',
        'fhir' => 'FHIR import',
        'genai' => 'AI extraction',
    ];

    /** Importers that read a file with PHR's own parsers. */
    private const array PARSED_SOURCES = ['ccda', 'fhir'];

    public function __construct(
        private PhrImportJobDao $jobs,
        private PhrImportJobPresenter $jobPresenter,
        private EhiImportPresenter $ehiPresenter,
        private AgentClinicalRecordVersion $versions,
        private PatientNameMatcher $names,
        private FillEobLinker $eobLinker,
        private PhrLabTrends $labTrends,
    ) {}

    /**
     * Pending counts per section and in all, with each section's record count,
     * in four queries. A confirmed fill still needing its claim settled counts toward the
     * total: it is listed, and nothing else would bring a person to it.
     *
     * @return array{total: int, sections: array<string, array{pending: int, records: int}>, ai_results: int, claims_to_match: int}
     */
    public function summary(PhrPatient $patient): array
    {
        $sections = $this->sectionCounts([(int) $patient->id])[(int) $patient->id] ?? [];
        $aiResults = $this->pendingAiResultQuery($patient)->count();
        $claimsToMatch = $this->confirmedFillsToMatch($patient)->count();
        $total = $aiResults + $claimsToMatch;
        foreach ($sections as $counts) {
            $total += $counts['pending'];
        }
        // Not records and never reviewed: the sidebar shows how many are in progress.
        $goals = PhrGoal::query()->where('patient_id', $patient->id)->where('status', '!=', PhrGoal::FINISHED)->count();
        if ($goals > 0) {
            $sections['goals'] = ['pending' => 0, 'records' => $goals];
        }

        return ['total' => $total, 'sections' => $sections, 'ai_results' => $aiResults, 'claims_to_match' => $claimsToMatch];
    }

    /**
     * Confirmed fills flagged because their pharmacy claim was left for a person. Approving a
     * fill settles its facts and not its claim, and review is not reopened for one, so these
     * are listed beside what is pending instead of being lost.
     *
     * @return Builder<PhrMedicationFill>
     */
    private function confirmedFillsToMatch(PhrPatient $patient): Builder
    {
        $query = PhrMedicationFill::query()->where('patient_id', $patient->id)->where('review_status', PhrReviewStatus::CONFIRMED)
            ->whereIn('id', fn ($flags) => $flags->select('fill_id')->from('phr_medication_fill_evidence')
                ->where('patient_id', $patient->id)->where('source_kind', PhrMedicationFillEvidence::KIND_EOB_LINK_OPEN));
        PhrRecordLifecycle::scopeLive($query);

        return $query;
    }

    /**
     * Per patient and section: records still standing and those waiting for review
     * (clinical records in pending_review, and reviewable EHI proposals for the
     * section their records land in).
     *
     * @param  list<int>  $patientIds
     * @return array<int, array<string, array{pending: int, records: int}>>
     */
    public function sectionCounts(array $patientIds): array
    {
        return $this->tally($patientIds)['sections'];
    }

    /**
     * The patient-selection page: per accessible patient, its record count, latest
     * change and pending count; and across them, what needs attention (imports and
     * AI extractions ready to review, failed imports of the last 30 days). Patients
     * themselves come from the patient list the page already holds.
     *
     * @param  list<int>  $patientIds  already resolved as readable by the caller
     * @return array{patients: list<array{id: int, records: int, last_updated: string|null, pending: int}>, attention: list<array<string, mixed>>}
     */
    public function overview(array $patientIds): array
    {
        $tally = $this->tally($patientIds);
        $aiPending = $this->pendingAiResultCounts($patientIds);
        $since = now()->subDays(30);
        // The attention list shows the newest jobs only; the counts above cover them all.
        $jobs = GenAiImportJob::query()
            ->whereIn('context_json->patient_id', $patientIds)
            ->where(fn (Builder $query) => $query
                ->whereHas('results', fn (Builder $results) => $results->where('status', 'pending_review'))
                ->orWhere(fn (Builder $failed) => $failed->where('status', 'failed')->where('updated_at', '>=', $since)))
            ->with('sourceDocument:id,patient_id,genai_job_id,deleted_at,title,original_filename')
            ->withCount(['results as pending_results_count' => fn (Builder $results) => $results->where('status', 'pending_review')])
            ->latest('id')->limit(100)->get()
            // The job's own context names the patient, and its document must agree,
            // as PhrImportJobDao::forPatient requires.
            ->filter(static fn (GenAiImportJob $job): bool => $job->sourceDocument !== null
                && (int) $job->sourceDocument->patient_id === (int) ($job->getContextArray()['patient_id'] ?? 0));

        $attention = [];
        foreach ($jobs as $job) {
            $patientId = (int) $job->sourceDocument?->patient_id;
            $document = $job->sourceDocument->title ?? $job->sourceDocument->original_filename ?? null;
            $pending = (int) $job->getAttribute('pending_results_count');
            if ($pending > 0) {
                $attention[] = ['kind' => 'ready', 'origin' => 'ai', 'patient_id' => $patientId, 'count' => $pending, 'name' => $document, 'date' => ($job->parsed_at ?? $job->updated_at)?->toIso8601String()];
            } elseif ($job->status === 'failed') {
                $attention[] = ['kind' => 'failed', 'origin' => 'ai', 'patient_id' => $patientId, 'count' => 0, 'name' => $document, 'date' => $job->updated_at?->toIso8601String()];
            }
        }
        foreach ($tally['packages'] as $patientId => $packages) {
            foreach ($packages as $packageId => $count) {
                $attention[] = ['kind' => 'ready', 'origin' => 'ehi', 'patient_id' => $patientId, 'count' => $count, 'name' => null, 'date' => $tally['package_dates'][$packageId] ?? null];
            }
        }
        foreach ($tally['clinical_pending'] as $patientId => $count) {
            if ($count > 0) {
                $attention[] = ['kind' => 'ready', 'origin' => 'records', 'patient_id' => $patientId, 'count' => $count, 'name' => null, 'date' => $tally['updated'][$patientId] ?? null];
            }
        }
        PhrEhiUpload::query()->whereIn('patient_id', $patientIds)->where('status', PhrEhiUpload::STATUS_FAILED)
            ->where('updated_at', '>=', $since)->latest('id')->limit(20)->get(['id', 'patient_id', 'updated_at'])
            ->each(function (PhrEhiUpload $upload) use (&$attention): void {
                $attention[] = ['kind' => 'failed', 'origin' => 'upload', 'patient_id' => (int) $upload->patient_id, 'count' => 0, 'name' => null, 'date' => $upload->updated_at?->toIso8601String()];
            });
        usort($attention, static fn (array $a, array $b): int => [$a['kind'] === 'failed' ? 1 : 0, $b['date'] ?? ''] <=> [$b['kind'] === 'failed' ? 1 : 0, $a['date'] ?? '']);

        return [
            'patients' => array_map(fn (int $id): array => [
                'id' => $id,
                'records' => array_sum(array_column($tally['sections'][$id] ?? [], 'records')),
                'last_updated' => $tally['updated'][$id] ?? null,
                'pending' => array_sum(array_column($tally['sections'][$id] ?? [], 'pending')) + ($aiPending[$id] ?? 0),
            ], $patientIds),
            'attention' => array_slice($attention, 0, 20),
        ];
    }

    /**
     * Pending AI import proposals per patient, over every eligible job, in one aggregate
     * query. Eligible means what PhrImportJobDao::forPatient means (and the Review page
     * lists): the job's context names the patient and its source document belongs to that
     * patient, with no document of another patient on the job.
     *
     * @param  list<int>  $patientIds
     * @return array<int, int>
     */
    private function pendingAiResultCounts(array $patientIds): array
    {
        if ($patientIds === []) {
            return [];
        }

        return GenAiImportResult::query()->toBase()
            ->join('genai_import_jobs', 'genai_import_jobs.id', '=', 'genai_import_results.job_id')
            ->join('phr_documents', 'phr_documents.genai_job_id', '=', 'genai_import_jobs.id')
            ->where('genai_import_results.status', 'pending_review')
            ->whereIn('phr_documents.patient_id', $patientIds)
            ->when(
                DB::connection()->getDriverName() === 'pgsql',
                // PostgreSQL reads a JSON path as text and will not compare that with a bigint.
                static fn ($query) => $query->whereRaw("CAST(genai_import_jobs.context_json->>'patient_id' AS BIGINT) = phr_documents.patient_id"),
                static fn ($query) => $query->whereColumn('genai_import_jobs.context_json->patient_id', 'phr_documents.patient_id'),
            )
            ->whereNotExists(static fn ($other) => $other->selectRaw('1')->from('phr_documents as other_documents')
                ->whereColumn('other_documents.genai_job_id', 'genai_import_jobs.id')
                ->whereColumn('other_documents.patient_id', '!=', 'phr_documents.patient_id'))
            ->groupBy('phr_documents.patient_id')
            ->selectRaw('phr_documents.patient_id as patient_id, count(distinct genai_import_results.id) as aggregate')
            ->pluck('aggregate', 'patient_id')
            ->mapWithKeys(static fn (mixed $count, mixed $patientId): array => [(int) $patientId => (int) $count])
            ->all();
    }

    /**
     * One union query over every section, plus one aggregate of reviewable EHI
     * proposals, however many patients and sections.
     *
     * @param  list<int>  $patientIds
     * @return array{sections: array<int, array<string, array{pending: int, records: int}>>, updated: array<int, string>, clinical_pending: array<int, int>, packages: array<int, array<int, int>>, package_dates: array<int, string>} package dates by package id
     */
    private function tally(array $patientIds): array
    {
        $tally = ['sections' => [], 'updated' => [], 'clinical_pending' => [], 'packages' => [], 'package_dates' => []];
        if ($patientIds === []) {
            return $tally;
        }

        $parts = [];
        foreach (self::CLINICAL as $page => $model) {
            $query = $model::query()->whereIn('patient_id', $patientIds)->where('review_status', '!=', PhrReviewStatus::REJECTED);
            PhrRecordLifecycle::scopeLive($query);
            $parts[] = $query->toBase()->selectRaw(
                'patient_id, ? as section, count(*) as records, sum(case when review_status = ? then 1 else 0 end) as pending, max(updated_at) as last_updated',
                [$page, PhrReviewStatus::PENDING],
            )->groupBy('patient_id');
        }
        // Episodes of care (#415) have no page of their own: they wait with the visits they group.
        $episodes = PhrEpisode::query()->whereIn('patient_id', $patientIds)->where('review_status', PhrReviewStatus::PENDING);
        PhrRecordLifecycle::scopeLive($episodes);
        $parts[] = $episodes->toBase()->selectRaw(
            'patient_id, ? as section, count(*) as records, count(*) as pending, max(updated_at) as last_updated',
            ['episodes'],
        )->groupBy('patient_id');
        foreach (['health-log' => PhrHealthLog::class, 'imaging' => PhrDicomStudy::class] as $page => $model) {
            $parts[] = $model::query()->whereIn('patient_id', $patientIds)->toBase()
                ->selectRaw('patient_id, ? as section, count(*) as records, 0 as pending, max(updated_at) as last_updated', [$page])
                ->groupBy('patient_id');
        }
        $union = array_shift($parts);
        foreach ($parts as $part) {
            $union->unionAll($part);
        }

        $pendingEpisodes = [];
        foreach ($union->get() as $row) {
            $patientId = (int) $row->patient_id;
            if ((string) $row->section === 'episodes') {
                $pendingEpisodes[$patientId] = (int) $row->pending;

                continue;
            }
            $tally['sections'][$patientId][(string) $row->section] = ['pending' => (int) $row->pending, 'records' => (int) $row->records];
            if (isset(self::CLINICAL[(string) $row->section])) {
                $tally['clinical_pending'][$patientId] = ($tally['clinical_pending'][$patientId] ?? 0) + (int) $row->pending;
            }
            if ($row->last_updated !== null) {
                $updated = Carbon::parse((string) $row->last_updated)->toIso8601String();
                if ($updated > ($tally['updated'][$patientId] ?? '')) {
                    $tally['updated'][$patientId] = $updated;
                }
            }
        }

        foreach ($pendingEpisodes as $patientId => $pending) {
            $tally['sections'][$patientId]['office-visits'] ??= ['pending' => 0, 'records' => 0];
            $tally['sections'][$patientId]['office-visits']['pending'] += $pending;
            $tally['clinical_pending'][$patientId] = ($tally['clinical_pending'][$patientId] ?? 0) + $pending;
        }

        // Agent-written EOBs waiting for review count with the documents they came from.
        PhrEob::query()->whereIn('patient_id', $patientIds)->where('review_status', PhrReviewStatus::PENDING)
            ->toBase()->selectRaw('patient_id, count(*) as aggregate')->groupBy('patient_id')->get()
            ->each(function (object $row) use (&$tally): void {
                $patientId = (int) $row->patient_id;
                $tally['sections'][$patientId]['documents'] ??= ['pending' => 0, 'records' => 0];
                $tally['sections'][$patientId]['documents']['pending'] += (int) $row->aggregate;
                $tally['clinical_pending'][$patientId] = ($tally['clinical_pending'][$patientId] ?? 0) + (int) $row->aggregate;
            });

        $this->pendingEhiProposals()->whereIn('patient_id', $patientIds)
            ->selectRaw('patient_id, package_id, mapping, count(*) as aggregate, max(created_at) as proposed_at')
            ->groupBy('patient_id', 'package_id', 'mapping')
            ->toBase()->get()
            ->each(function (object $row) use (&$tally): void {
                $patientId = (int) $row->patient_id;
                $tally['packages'][$patientId][(int) $row->package_id] = ($tally['packages'][$patientId][(int) $row->package_id] ?? 0) + (int) $row->aggregate;
                if ($row->proposed_at !== null) {
                    $tally['package_dates'][(int) $row->package_id] = max($tally['package_dates'][(int) $row->package_id] ?? '', Carbon::parse((string) $row->proposed_at)->toIso8601String());
                }
                $section = self::EHI_SECTIONS[(string) $row->mapping] ?? null;
                if ($section !== null) {
                    $tally['sections'][$patientId][$section] ??= ['pending' => 0, 'records' => 0];
                    $tally['sections'][$patientId][$section]['pending'] += (int) $row->aggregate;
                }
            });

        return $tally;
    }

    /**
     * Every pending item, grouped by where it came from: records by import source
     * and source document, one group per AI import, one per EHI export.
     *
     * @return list<array<string, mixed>>
     */
    public function groups(PhrPatient $patient): array
    {
        return [...$this->recordGroups($patient), ...$this->aiGroups($patient), ...$this->ehiGroups($patient)];
    }

    /** @return list<array<string, mixed>> */
    private function recordGroups(PhrPatient $patient): array
    {
        $rows = [];
        foreach (self::CLINICAL as $page => $model) {
            $query = $model::query()->where('patient_id', $patient->id)->where('review_status', PhrReviewStatus::PENDING);
            if ($model === PhrDocument::class) {
                // A document's link is part of its version.
                $query->with('relatesTo');
            }
            PhrRecordLifecycle::scopeLive($query);
            if ($model === PhrMedicationTransition::class) {
                // A transition is described by the medications it names: one query for them all.
                $query->with(['homeMedication:id,name', 'orderMedication:id,name']);
            }
            $records = $query->orderByDesc('updated_at')->orderByDesc('id')->limit(self::ITEM_LIMIT + 1)->get();
            foreach ($records->take(self::ITEM_LIMIT) as $record) {
                $rows[] = [$page, $record];
            }
            if ($records->count() > self::ITEM_LIMIT) {
                $rows[] = [$page, null];
            }
        }
        $claimsToMatch = $this->confirmedFillsToMatch($patient)->orderByDesc('filled_on')->orderByDesc('id')->limit(self::ITEM_LIMIT)->get();
        foreach ($claimsToMatch as $fill) {
            $rows[] = ['medication-fills', $fill];
        }
        // EOBs wait for review like records but are not a clinical section; they list with documents.
        $eobs = PhrEob::query()->where('patient_id', $patient->id)->where('review_status', PhrReviewStatus::PENDING)
            ->orderByDesc('updated_at')->orderByDesc('id')->limit(self::ITEM_LIMIT + 1)->get();
        foreach ($eobs->take(self::ITEM_LIMIT) as $eob) {
            $rows[] = ['eobs', $eob];
        }
        if ($eobs->count() > self::ITEM_LIMIT) {
            $rows[] = ['eobs', null];
        }
        $episodeQuery = PhrEpisode::query()->where('patient_id', $patient->id)->where('review_status', PhrReviewStatus::PENDING);
        PhrRecordLifecycle::scopeLive($episodeQuery);
        $episodes = $episodeQuery->orderByDesc('updated_at')->orderByDesc('id')->limit(self::ITEM_LIMIT + 1)->get();
        foreach ($episodes->take(self::ITEM_LIMIT) as $episode) {
            $rows[] = ['episodes', $episode];
        }
        if ($episodes->count() > self::ITEM_LIMIT) {
            $rows[] = ['episodes', null];
        }

        $documentIds = array_values(array_unique(array_filter(array_map(
            static fn (array $row): ?int => $row[1]?->getAttribute('source_document_id'),
            $rows,
        ))));
        $documents = $documentIds === [] ? collect() : PhrDocument::query()->where('patient_id', $patient->id)
            ->whereIn('id', $documentIds)->pluck('title', 'id');
        $clientIds = array_values(array_unique(array_filter(array_map(
            static fn (array $row): ?string => self::agentClientId($row[1]?->getAttribute('import_source')),
            $rows,
        ), static fn (?string $id): bool => Str::isUuid($id))));
        $clients = $clientIds === [] ? collect() : PassportClient::query()->whereIn('id', $clientIds)->pluck('name', 'id');

        $mismatched = $this->medicationsFromMismatchedFills($patient, $rows);
        $duplicates = $this->openDuplicates($patient, $rows);
        $eobCandidates = $this->eobCandidates($patient, $rows);
        $labIds = array_values(array_map(static fn (array $row): int => (int) $row[1]->getKey(), array_filter($rows, static fn (array $row): bool => $row[1] instanceof PhrLabResult)));
        $withdrawals = PhrWithdrawalDocuments::forReview((int) $patient->id, $rows);
        $previousLabs = $labIds === [] ? [] : $this->labTrends->previous($patient, $labIds);
        $groups = [];
        $truncated = [];
        foreach ($rows as [$page, $record]) {
            if ($record === null) {
                $truncated[] = $page;

                continue;
            }
            $source = $record->getAttribute('import_source');
            $documentId = $record->getAttribute('source_document_id');
            $key = 'records:'.($source ?? '').':'.($documentId ?? '');
            $clientId = self::agentClientId($source);
            // An already confirmed fill is not a proposal from its source; it waits for a claim.
            if ($page === 'medication-fills' && $record->getAttribute('review_status') === PhrReviewStatus::CONFIRMED) {
                $groups['records:claims-to-match'] ??= [
                    'key' => 'records:claims-to-match',
                    'origin' => 'records',
                    'label' => 'Insurance claims to match',
                    'name' => null,
                    'parsed_by_phr' => true,
                    'ai_read' => false,
                    'document_id' => null,
                    'date' => null,
                    'items' => [],
                ];
                $groups['records:claims-to-match']['items'][] = $this->recordItem($page, $record, $patient, $mismatched, $duplicates, $eobCandidates);

                continue;
            }
            $groups[$key] ??= [
                'key' => $key,
                'origin' => 'records',
                'label' => $this->sourceLabel($source),
                'name' => $documentId !== null ? ($documents[$documentId] ?? null) : ($clientId !== null ? ($clients[$clientId] ?? null) : null),
                'parsed_by_phr' => in_array($source, self::PARSED_SOURCES, true),
                'ai_read' => $source === 'genai',
                'document_id' => $documentId !== null && isset($documents[$documentId]) ? (int) $documentId : null,
                'date' => null,
                'items' => [],
            ];
            $updated = $record->getAttribute('updated_at');
            if ($updated instanceof CarbonInterface && ($groups[$key]['date'] === null || $updated->toIso8601String() > $groups[$key]['date'])) {
                $groups[$key]['date'] = $updated->toIso8601String();
            }
            $files = $withdrawals[$record->getTable()][(int) $record->getKey()] ?? [];
            $groups[$key]['items'][] = [
                ...($files === [] ? [] : ['withdrawal_document_ids' => $files]),
                ...$this->recordItem($page, $record, $patient, $mismatched, $duplicates, $eobCandidates),
                ...($record instanceof PhrLabResult ? ['lab' => $this->labFacts($record, $previousLabs[(int) $record->getKey()] ?? null)] : []),
            ];
        }

        return array_map(static fn (array $group): array => [
            ...$group,
            'total' => count($group['items']),
            // A section with more pending rows than listed says so on every group,
            // since the unlisted rows may belong to any of them.
            'truncated_sections' => $truncated,
        ], array_values($groups));
    }

    /**
     * Rejected medications and fills, newest first. Their lists leave rejected records out, so
     * this is where a person finds one again and approves it after all, through its own review
     * route. All of them: nowhere else reaches an older one, and it is read only when opened.
     *
     * @return list<array<string, mixed>>
     */
    public function rejectedMedications(PhrPatient $patient): array
    {
        $items = [];
        foreach (['medication-fills', 'medications'] as $page) {
            $model = self::CLINICAL[$page];
            $query = $model::query()->where('patient_id', $patient->id)->where('review_status', PhrReviewStatus::REJECTED);
            PhrRecordLifecycle::scopeLive($query);
            foreach ($query->orderByDesc('updated_at')->orderByDesc('id')->get() as $record) {
                $items[] = $this->recordItem($page, $record, $patient, []);
            }
        }

        return $items;
    }

    /**
     * @param  array<int, string>  $mismatched
     * @param  array<int, array<string, mixed>>  $duplicates  open possible-duplicate detail by fill id
     * @param  array<int, list<array<string, mixed>>>  $eobCandidates  claims on offer by flagged fill id
     * @return array<string, mixed>
     */
    private function recordItem(string $page, Model $record, PhrPatient $patient, array $mismatched, array $duplicates = [], array $eobCandidates = []): array
    {
        [$title, $detail] = $this->describe($page, $record);
        $created = $record->getAttribute('created_at');
        $updated = $record->getAttribute('updated_at');

        $duplicate = $page === 'medication-fills' ? ($duplicates[(int) $record->getKey()] ?? null) : null;
        $candidates = $page === 'medication-fills' ? ($eobCandidates[(int) $record->getKey()] ?? null) : null;

        return [
            'type' => 'record',
            'key' => "record:{$page}:{$record->getKey()}",
            'id' => (int) $record->getKey(),
            'section' => match ($page) {
                'eobs' => 'documents',
                // An episode groups visits and opens beside them on the Visits page.
                'episodes' => 'office-visits',
                default => self::SECTION_PAGES[$page] ?? $page,
            },
            'review_segment' => self::REVIEW_SEGMENTS[$page] ?? $page,
            ...($page === 'eobs' ? ['open_path' => '/phr/patient/'.$patient->id.'/eobs/'.$record->getKey()] : []),
            ...($page === 'episodes' ? ['open_path' => '/phr/patient/'.$patient->id.'/office-visits/episode/'.$record->getKey()] : []),
            ...($record instanceof PhrMedicationTransition ? ['open_path' => '/phr/patient/'.$patient->id.'/office-visits/'.$record->office_visit_id] : []),
            'title' => $title,
            'detail' => $detail,
            // Why a person should look closely, beyond the record being new.
            'flags' => [
                ...$this->flags($page, $record, $patient, $mismatched),
                ...($duplicate === null ? [] : [['code' => 'possible_duplicate', 'message' => 'Possible duplicate of a fill already in the record. Compare them, then merge or keep both.']]),
                ...($candidates === null ? [] : [['code' => PhrMedicationFillEvidence::KIND_EOB_LINK_OPEN, 'message' => MedicationFillResource::EOB_LINK_OPEN_MESSAGE]]),
            ],
            ...($duplicate === null ? [] : ['duplicate' => $duplicate]),
            ...($candidates === null ? [] : ['eob_candidates' => $candidates]),
            ...($page === 'medication-fills' ? ['review_status' => $record->getAttribute('review_status')] : []),
            // A record changed after it was added was updated by its source (or an
            // agent), which reopened its review. Earlier values are not kept, so
            // there is no field-level difference to show.
            'change' => $created instanceof CarbonInterface && $updated instanceof CarbonInterface && $updated->greaterThan($created) ? 'update' : 'new',
            'version' => $this->versions->for($record),
            'updated_at' => $updated instanceof CarbonInterface ? $updated->toIso8601String() : null,
        ];
    }

    /**
     * What a person needs to judge a lab result in place, beside the others of its report: the
     * value, the range it is read against, and the measurement before it.
     *
     * @param  array{at: string|null, value: float|null, current: float|null, unit: string|null}|null  $previous
     * @return array<string, mixed>
     */
    private function labFacts(PhrLabResult $result, ?array $previous): array
    {
        return [
            'panel' => $result->test_name,
            // When it was drawn, as the trends use: with the lab, this is what one report is.
            'at' => ($result->collection_datetime ?? $result->result_datetime)?->toDateTimeString(),
            'resulting_lab' => $result->resulting_lab,
            'value' => $result->displayValue(),
            'value_numeric' => $result->value_numeric,
            'value_comparator' => $result->value_comparator,
            'unit' => $result->unit,
            'range_min' => $result->range_min,
            'range_max' => $result->range_max,
            'range_min_inclusive' => $result->range_min_inclusive,
            'range_max_inclusive' => $result->range_max_inclusive,
            'range_unit' => $result->range_unit,
            'reference_range_text' => $result->reference_range_text,
            'abnormal_flag' => $result->abnormal_flag,
            'previous' => $previous,
        ];
    }

    /**
     * A fill keeps the patient of the document it came from, whatever name is printed
     * on it; a name that is not the patient's is flagged here so a person confirms it.
     *
     * @param  array<int, string>  $mismatched  medication id to the other name printed on its fill
     * @return list<array{code: string, message: string}>
     */
    private function flags(string $page, Model $record, PhrPatient $patient, array $mismatched): array
    {
        if ($page === 'medications' && isset($mismatched[(int) $record->getKey()])) {
            $printed = $mismatched[(int) $record->getKey()];

            return [['code' => 'patient_name_mismatch', 'message' => "Added from a fill printed for \"{$printed}\", not {$patient->display_name}. Confirm it belongs here."]];
        }
        if ($page === 'medications' && $record instanceof PhrMedication) {
            // What the import flagged on the row itself: a request that may be a statement already listed (#413).
            return array_map(
                static fn (array $flag): array => ['code' => $flag['code'], 'message' => $flag['message']],
                $record->review_flags ?? [],
            );
        }
        if ($page !== 'medication-fills') {
            // A record whose source has since withdrawn it says so in its notes, or a visit or document in its status.
            $withdrawn = $record->getAttributes()[match ($page) {
                'office-visits' => 'encounter_state',
                'documents' => 'doc_status',
                default => 'notes',
            }] ?? null;

            return PhrSourceWithdrawal::flags($withdrawn === 'entered-in-error' ? PhrSourceWithdrawal::NOTES[PhrSourceWithdrawal::ENTERED_IN_ERROR] : $withdrawn);
        }
        $printed = $record->getAttribute('patient_name_as_printed');
        if (! is_string($printed) || ! $this->names->mismatches($patient, $printed)) {
            return [];
        }

        return [['code' => 'patient_name_mismatch', 'message' => "Printed for \"{$printed}\", not {$patient->display_name}. Kept on this patient; confirm it belongs here."]];
    }

    /**
     * Medications on this page whose fills carry another person's printed name:
     * medication id to that name. One query for the whole page.
     *
     * @param  list<array{0: string, 1: Model|null}>  $rows
     * @return array<int, string>
     */
    private function medicationsFromMismatchedFills(PhrPatient $patient, array $rows): array
    {
        $ids = [];
        foreach ($rows as [$page, $record]) {
            if ($page === 'medications' && $record !== null) {
                $ids[] = (int) $record->getKey();
            }
        }
        if ($ids === []) {
            return [];
        }
        $found = [];
        $fills = PhrMedicationFill::query()->where('patient_id', $patient->id)->whereIn('medication_id', $ids)
            ->whereNotNull('patient_name_as_printed')->get(['medication_id', 'patient_name_as_printed']);
        foreach ($fills as $fill) {
            if ($this->names->mismatches($patient, $fill->patient_name_as_printed)) {
                $found[(int) $fill->medication_id] ??= (string) $fill->patient_name_as_printed;
            }
        }

        return $found;
    }

    /**
     * For each pending fill carrying an open possible_duplicate flag: the fill and the
     * existing fills it may duplicate, side by side. Two queries for the fills' evidence
     * and candidates, one for the documents' titles, however many fills are listed.
     *
     * @param  list<array{0: string, 1: Model|null}>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function openDuplicates(PhrPatient $patient, array $rows): array
    {
        $fills = [];
        foreach ($rows as [$page, $record]) {
            if ($page === 'medication-fills' && $record instanceof PhrMedicationFill) {
                $fills[(int) $record->id] = $record;
            }
        }
        if ($fills === []) {
            return [];
        }
        $flags = PhrMedicationFillEvidence::query()->where('patient_id', $patient->id)->whereIn('fill_id', array_keys($fills))
            ->where('source_kind', 'possible_duplicate')->whereNotNull('related_fill_id')->orderBy('id')->get();
        if ($flags->isEmpty()) {
            return [];
        }
        $candidates = PhrMedicationFill::query()->where('patient_id', $patient->id)->whereNull('retracted_at')
            ->where('review_status', '!=', PhrReviewStatus::REJECTED)
            ->whereIn('id', $flags->pluck('related_fill_id')->unique()->values())->get()->keyBy('id');
        $all = collect($fills)->only($flags->pluck('fill_id')->all())->union($candidates->all());
        $evidence = PhrMedicationFillEvidence::query()->where('patient_id', $patient->id)->whereIn('fill_id', $all->keys())
            // A line of a deleted claim (#444) is no longer a source.
            ->where(fn (Builder $query) => $query->whereNotNull('document_id')->orWhereHas('eobLine', fn (Builder $lines) => $lines->onStandingClaims()))
            ->get()->groupBy('fill_id');
        $documentIds = $all->pluck('source_document_id')->merge($evidence->flatten(1)->pluck('document_id'))->filter()->unique()->values();
        $titles = $documentIds->isEmpty() ? collect() : PhrDocument::query()->where('patient_id', $patient->id)
            ->whereIn('id', $documentIds)->get(['id', 'title', 'original_filename'])
            ->mapWithKeys(fn (PhrDocument $document): array => [(int) $document->id => (string) ($document->title ?? $document->original_filename ?? 'Document')]);

        $found = [];
        foreach ($flags as $flag) {
            $candidate = $candidates->get((int) $flag->related_fill_id);
            $fill = $fills[(int) $flag->fill_id] ?? null;
            if ($candidate === null || $fill === null) {
                continue;
            }
            $found[(int) $fill->id] ??= ['fill' => $this->fillSummary($fill, $evidence->get($fill->id, collect()), $titles), 'candidates' => []];
            $found[(int) $fill->id]['candidates'][] = $this->fillSummary($candidate, $evidence->get($candidate->id, collect()), $titles);
        }

        return $found;
    }

    /**
     * The pharmacy claims on offer for each listed fill carrying the flag. A fixed number of
     * queries for the whole page, and none when no listed fill is flagged.
     *
     * @param  list<array{0: string, 1: Model|null}>  $rows
     * @return array<int, list<array<string, mixed>>>
     */
    private function eobCandidates(PhrPatient $patient, array $rows): array
    {
        $fillIds = [];
        foreach ($rows as [$page, $record]) {
            if ($page === 'medication-fills' && $record !== null) {
                $fillIds[] = (int) $record->getKey();
            }
        }
        if ($fillIds === []) {
            return [];
        }
        $flagged = PhrMedicationFillEvidence::query()->where('patient_id', $patient->id)->whereIn('fill_id', $fillIds)
            ->where('source_kind', PhrMedicationFillEvidence::KIND_EOB_LINK_OPEN)->pluck('fill_id')->map(static fn (mixed $id): int => (int) $id)->all();
        if ($flagged === []) {
            return [];
        }

        return array_intersect_key($this->eobLinker->candidates((int) $patient->id), array_flip($flagged));
    }

    /**
     * What a person compares to tell two fills apart.
     *
     * @param  Collection<int, PhrMedicationFillEvidence>  $evidence
     * @param  Collection<int, string>  $titles
     * @return array<string, mixed>
     */
    private function fillSummary(PhrMedicationFill $fill, Collection $evidence, Collection $titles): array
    {
        $sources = [];
        $label = static fn (string $kind): string => Str::headline($kind === 'eob' ? 'EOB' : $kind);
        $sources[] = $this->join([$label((string) $fill->source_kind), $fill->source_document_id !== null ? $titles->get((int) $fill->source_document_id) : null]) ?? 'Entered by hand';
        foreach ($evidence as $item) {
            $sources[] = $item->eob_line_id !== null
                ? ($item->source_kind === PhrMedicationFillEvidence::KIND_AUTO_EOB_LINK ? 'EOB line (matched automatically)' : 'EOB line')
                : ($this->join([$label((string) $item->source_kind), $item->document_id !== null ? $titles->get((int) $item->document_id) : null]) ?? 'Document');
        }
        $quantity = rtrim(rtrim((string) $fill->quantity, '0'), '.');

        return [
            'id' => (int) $fill->id,
            'filled_on' => $fill->filled_on->toDateString(),
            'name' => (string) ($fill->brand_name ?: $fill->drug_as_printed ?: implode(', ', $fill->substance_names ?? []) ?: 'Prescription fill'),
            'strength' => $fill->strengths === null || $fill->strengths === [] ? null : implode(', ', $fill->strengths),
            'quantity' => $quantity === '' ? null : trim($quantity.' '.($fill->quantity_unit ?? '')),
            'pharmacy' => $fill->pharmacy_name,
            'rx_number' => $fill->rx_number,
            'sources' => array_values(array_unique($sources)),
            'review_status' => $fill->review_status,
        ];
    }

    /** @return array{0: string, 1: string|null} */
    private function describe(string $page, Model $record): array
    {
        $a = static fn (string $field): mixed => $record->getAttribute($field);

        return match ($page) {
            'labs' => [
                (string) ($a('analyte') ?: $a('test_name') ?: 'Lab result'),
                $this->join([$this->measure($record instanceof PhrLabResult ? $record->displayValue() : $a('value'), $a('unit')), $a('test_name') !== $a('analyte') ? $a('test_name') : null, $this->date($a('result_datetime') ?? $a('collection_datetime'))]),
            ],
            'vitals' => [(string) ($a('vital_name') ?: 'Vital'), $this->join([$this->measure($record instanceof PhrPatientVital ? $record->displayValue() : $a('vital_value'), $record instanceof PhrPatientVital ? $record->displayUnit() : $a('unit')), $this->date($a('observed_at') ?? $a('vital_date'))])],
            'office-visits' => [
                (string) ($a('visit_type') ?: $a('chief_complaint') ?: 'Visit'),
                $this->join([$this->date($a('visit_started_at') ?? $a('visit_date')), $a('provider_name'), $a('facility_name')]),
            ],
            'medications' => [(string) ($a('name') ?: 'Medication'), $this->join([
                PhrMedicationCategory::isHomeList($a('category')) ? null : PhrMedicationCategory::label($a('category')),
                $this->measure($a('dose'), $a('dose_unit')),
                $a('frequency'),
                $a('as_needed') ? 'as needed'.($a('as_needed_reason') ? ' for '.$a('as_needed_reason') : '') : null,
                $a('rate'),
                $a('route'),
            ])],
            'medication-fills' => [
                (string) ($a('brand_name') ?: $a('drug_as_printed') ?: 'Prescription fill'),
                $this->join([$this->date($a('filled_on')), $a('pharmacy_name'), $a('quantity') ? 'qty '.rtrim(rtrim((string) $a('quantity'), '0'), '.') : null]),
            ],
            'eobs' => [
                (string) ($a('provider_name') ?: 'Explanation of benefits').($a('claim_number') ? ' · claim '.$a('claim_number') : ''),
                $this->join([$a('administrator') ?? $a('carrier'), $a('claim_type'), $this->date($a('processed_date'))]),
            ],
            'conditions' => [
                (string) ($a('name') ?: 'Condition'),
                $this->join([$a('icd10_code') ? 'ICD-10 '.$a('icd10_code') : null, $a('onset_date') ? 'onset '.$this->date($a('onset_date')) : null]),
            ],
            'procedures' => [(string) ($a('name') ?: 'Procedure'), $this->join([$this->date($a('performed_at') ?? $a('performed_on')), $a('performer_name')])],
            'immunizations' => [(string) ($a('vaccine_name') ?: 'Immunization'), $this->join([$this->date($a('administered_on')), $a('dose_number') ? 'dose '.$a('dose_number') : null])],
            'allergies' => [(string) ($a('substance') ?: 'Allergy'), $this->join([$a('reaction'), $a('severity')])],
            'documents' => [
                (string) ($a('title') ?: $a('original_filename') ?: 'Document'),
                $this->join([$a('document_type') ? Str::headline((string) $a('document_type')) : null, $this->date($a('observed_at'))]),
            ],
            'episodes' => [
                (string) ($a('title') ?: 'Episode'),
                $this->join(['Episode', EpisodeDataRules::KINDS[(string) $a('kind')] ?? null, $this->date($a('started_at')), $a('ended_at') ? 'to '.$this->date($a('ended_at')) : null]),
            ],
            'medication-transitions' => $this->describeTransition($record),
            default => [Str::headline($page), null],
        };
    }

    /**
     * "lisinopril 10 mg tablet held at admission", with the order that carries it on.
     *
     * @return array{0: string, 1: string|null}
     */
    private function describeTransition(Model $record): array
    {
        if (! $record instanceof PhrMedicationTransition) {
            return ['Medication change', null];
        }
        $home = $record->homeMedication?->name;
        $order = $record->orderMedication?->name;
        $title = sprintf('%s %s at %s', $home ?? $order ?? 'Medication', $record->action, $record->phase);

        return [$title, $this->join([$home !== null && $order !== null ? 'now '.$order : null, $record->note])];
    }

    /** @return list<array<string, mixed>> */
    private function aiGroups(PhrPatient $patient): array
    {
        $results = $this->pendingAiResultQuery($patient)
            ->orderByDesc('job_id')->orderBy('result_index')->orderBy('id')
            ->get();
        if ($results->isEmpty()) {
            return [];
        }
        $jobs = $this->jobs->forPatient($patient)->whereIn('id', $results->pluck('job_id')->unique()->values())
            ->with('sourceDocument:id,patient_id,genai_job_id,deleted_at,title,original_filename')
            ->get()->keyBy('id');

        $groups = [];
        foreach ($results->groupBy('job_id') as $jobId => $jobResults) {
            $job = $jobs->get($jobId);
            if (! $job instanceof GenAiImportJob) {
                continue;
            }
            $document = $job->sourceDocument;
            $groups[] = [
                'key' => "ai:{$job->id}",
                'origin' => 'ai',
                'label' => 'AI extraction',
                'name' => $document->title ?? $document->original_filename ?? null,
                'parsed_by_phr' => false,
                'ai_read' => true,
                'execution_mode' => $job->execution_mode,
                'document_id' => $document !== null && $document->deleted_at === null ? (int) $document->id : null,
                'date' => ($job->parsed_at ?? $job->created_at)?->toIso8601String(),
                'total' => $jobResults->count(),
                'truncated_sections' => [],
                'items' => $jobResults->take(self::ITEM_LIMIT)->map(fn (GenAiImportResult $result): array => [
                    'type' => 'ai_result',
                    'key' => "ai_result:{$result->id}",
                    'id' => (int) $result->id,
                    'import_id' => (int) $job->id,
                    'job_type' => $job->job_type,
                    'result' => $this->jobPresenter->result($result),
                ])->values()->all(),
            ];
        }

        return $groups;
    }

    /** @return list<array<string, mixed>> */
    private function ehiGroups(PhrPatient $patient): array
    {
        $totals = $this->pendingEhiProposals()->where('patient_id', $patient->id)
            ->selectRaw('package_id, count(*) as aggregate')->groupBy('package_id')
            ->toBase()->pluck('aggregate', 'package_id');
        if ($totals->isEmpty()) {
            return [];
        }
        $packages = PhrEhiPackage::query()->where('patient_id', $patient->id)->whereIn('id', $totals->keys())->orderByDesc('id')->get();
        $sources = PhrEhiSource::query()->whereIn('id', $packages->pluck('source_id')->filter()->unique()->values())->pluck('label', 'id');
        // Ids alone, then the first rows of each package: two queries however
        // many packages there are, without loading every proposal's payload.
        $firstIds = [];
        $this->pendingEhiProposals()->where('patient_id', $patient->id)->whereIn('package_id', $packages->pluck('id'))
            ->orderBy('id')->toBase()->get(['phr_ehi_proposals.id', 'phr_ehi_proposals.package_id'])
            ->each(function (object $row) use (&$firstIds): void {
                if (count($firstIds[(int) $row->package_id] ?? []) < self::ITEM_LIMIT) {
                    $firstIds[(int) $row->package_id][] = (int) $row->id;
                }
            });
        $proposals = PhrEhiProposal::query()->where('patient_id', $patient->id)
            ->whereIn('id', array_merge([], ...array_values($firstIds)))
            ->orderBy('id')->get();
        $documentText = $this->ehiPresenter->documentText($proposals);
        $proposals = $proposals->groupBy('package_id');

        return $packages->map(fn (PhrEhiPackage $package): array => [
            'key' => "ehi:{$package->id}",
            'origin' => 'ehi',
            'label' => 'EHI export',
            'name' => $package->source_id !== null ? ($sources[$package->source_id] ?? null) : null,
            'parsed_by_phr' => true,
            'ai_read' => false,
            'package_id' => (int) $package->id,
            'document_id' => null,
            'date' => $package->created_at?->toIso8601String(),
            'total' => (int) $totals[$package->id],
            'truncated_sections' => [],
            'items' => ($proposals->get($package->id) ?? collect())->map(fn (PhrEhiProposal $proposal): array => [
                'type' => 'ehi_proposal',
                'key' => "ehi_proposal:{$proposal->id}",
                'id' => (int) $proposal->id,
                'package_id' => (int) $package->id,
                'section' => self::EHI_SECTIONS[$proposal->mapping] ?? 'documents',
                'proposal' => $this->ehiPresenter->proposal($proposal, true, $documentText),
            ])->values()->all(),
        ])->values()->all();
    }

    /** @return Builder<GenAiImportResult> */
    private function pendingAiResultQuery(PhrPatient $patient): Builder
    {
        return GenAiImportResult::query()
            ->where('status', 'pending_review')
            ->whereIn('job_id', $this->jobs->forPatient($patient)->select('id'));
    }

    /**
     * Pending proposals of a completed preview: the only ones a reviewer can decide.
     *
     * @return Builder<PhrEhiProposal>
     */
    private function pendingEhiProposals(): Builder
    {
        return PhrEhiProposal::query()
            ->where('status', PhrEhiProposal::STATUS_PENDING)
            ->tap(static fn (Builder $query) => PhrEhiProposal::constrainToCompletedPreview($query->getQuery()));
    }

    private function sourceLabel(?string $source): string
    {
        return match (true) {
            $source === null || $source === '' => 'Added in PHR',
            isset(self::SOURCE_LABELS[$source]) => self::SOURCE_LABELS[$source],
            self::agentClientId($source) !== null => 'From a connected app',
            str_contains($source, 'eob') || str_contains($source, 'meritain') || str_contains($source, 'delta') => 'Insurance claim import',
            default => 'Import',
        };
    }

    private static function agentClientId(mixed $source): ?string
    {
        return is_string($source) && str_starts_with($source, 'agent-client:') ? substr($source, strlen('agent-client:')) : null;
    }

    private function measure(mixed $value, mixed $unit): ?string
    {
        $text = trim(((string) ($value ?? '')).' '.((string) ($unit ?? '')));

        return $text === '' ? null : $text;
    }

    private function date(mixed $value): ?string
    {
        return $value instanceof CarbonInterface ? DisplayPreferences::writeDate($value, auth()->user()) : null;
    }

    /** @param  list<mixed>  $parts */
    private function join(array $parts): ?string
    {
        $text = implode(' · ', array_filter(array_map(static fn (mixed $part): string => is_scalar($part) ? trim((string) $part) : '', $parts), static fn (string $part): bool => $part !== ''));

        return $text === '' ? null : $text;
    }
}
