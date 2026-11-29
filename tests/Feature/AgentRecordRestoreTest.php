<?php

namespace Tests\Feature;

use App\Models\PhrAgentRecordChange;
use App\Models\PhrAllergy;
use App\Models\PhrCondition;
use App\Models\PhrDocument;
use App\Models\PhrEob;
use App\Models\PhrEobLine;
use App\Models\PhrHealthLog;
use App\Models\PhrHealthLogEntry;
use App\Models\PhrMedication;
use App\Models\PhrMedicationFill;
use App\Models\PhrMedicationFillEvidence;
use App\Models\PhrMedicationTransition;
use App\Models\PhrOfficeVisit;
use App\Models\PhrPatient;
use App\Models\PhrPatientUserAccess;
use App\Models\User;
use App\Services\Mcp\AgentMcpToolsets;
use App\Support\AgentApi\AgentApiScopes;
use App\Support\AgentApi\AgentClinicalRecordVersion;
use App\Support\AgentApi\AgentClinicalResourceCatalog;
use App\Support\AgentApi\AgentRecordSearchCatalog;
use App\Support\PHR\PhrReviewStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ConfiguresPassportKeys;
use Tests\TestCase;

/**
 * Restoring a deleted record (#468): records.restore for agents, under the delete scope of
 * the record's type and by the tombstone's version, and the History page's restore for
 * people who can edit. A restored record is back in reads and changes.list, pending review,
 * with its links; what its delete took comes back with it; a restore that would clash with
 * a standing record is refused with a reason. Every value is synthetic.
 */
final class AgentRecordRestoreTest extends TestCase
{
    use ConfiguresPassportKeys;
    use RefreshDatabase;

    private const string STALE = '0000000000000000000000000000000000000000000000000000000000000000';

    private const array DELETE_SCOPES = [AgentApiScopes::CLINICAL_READ, AgentApiScopes::CLINICAL_DELETE];

    private Client $client;

    private int $nextId = 10;

    private string $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePassportKeys();
        Storage::fake(PhrDocument::STORAGE_DISK);
        $this->travelTo(Carbon::parse('2026-03-04 05:06:07'));
        $this->client = Client::query()->create([
            'name' => 'Synthetic Assistant', 'secret' => null, 'provider' => 'users',
            'redirect_uris' => ['https://client.example.test/callback'], 'grant_types' => ['authorization_code', 'refresh_token'], 'revoked' => false,
        ]);
    }

    /**
     * Every writable clinical type, with the smallest record a person creates in the
     * browser (transitions have no browser create, so the test writes one).
     *
     * @return array<string, array{string, string|null, array<string, mixed>}>
     */
    public static function clinicalResources(): array
    {
        return [
            'allergies' => ['allergies', 'allergy', ['substance' => 'Synthetic substance']],
            'conditions' => ['conditions', 'condition', ['name' => 'Synthetic condition']],
            'immunizations' => ['immunizations', 'immunization', ['vaccine_name' => 'Synthetic vaccine']],
            'lab-results' => ['lab-results', 'lab_result', ['analyte' => 'Synthetic analyte']],
            'medications' => ['medications', 'medication', ['name' => 'Synthetic medication']],
            'medication-fills' => ['medication-fills', 'medication_fill', ['filled_on' => '2026-01-15', 'quantity' => '30', 'drug_as_printed' => 'Synthetic drug 10 mg tab']],
            'office-visits' => ['office-visits', 'office_visit', ['visit_date' => '2026-01-15']],
            'procedures' => ['procedures', 'procedure', ['name' => 'Synthetic procedure']],
            'vitals' => ['vitals', 'vital', ['vital_name' => 'Heart Rate']],
            'episodes' => ['episodes', 'episode', ['title' => 'Synthetic episode']],
            'medication-transitions' => ['medication-transitions', null, []],
        ];
    }

    public function test_every_type_changes_list_follows_can_be_restored(): void
    {
        $covered = [...array_keys(self::clinicalResources()), 'documents', 'eobs', 'health-logs', 'health-log-entries'];
        $types = AgentRecordSearchCatalog::ids();
        sort($covered);
        sort($types);

        $this->assertSame($types, $covered);
        $writable = AgentClinicalResourceCatalog::writableIds();
        sort($writable);
        $clinical = array_keys(self::clinicalResources());
        sort($clinical);
        $this->assertSame($writable, $clinical);
    }

    /** @param  array<string, mixed>  $payload */
    #[DataProvider('clinicalResources')]
    public function test_an_agent_restores_a_deleted_clinical_record_pending_review(string $resource, ?string $key, array $payload): void
    {
        [$person, $patient] = $this->person();
        $id = $key === null
            ? (int) $this->transition($patient)->id
            : (int) $this->actingAs($person)->postJson("/api/phr/patients/{$patient->id}/{$resource}", $payload)->assertCreated()->json("{$key}.id");
        $model = AgentClinicalResourceCatalog::definition($resource)['model'];
        $model::query()->whereKey($id)->update(['review_status' => PhrReviewStatus::CONFIRMED]);
        $tombstone = $this->agentDeletes($person, $patient, $resource, $id);

        $this->travel(1)->minutes();
        $this->agent($person, self::DELETE_SCOPES);
        $restored = $this->restore($patient, $resource, $id, $tombstone['version'])->assertOk()->assertJsonPath('outcome', 'restored')->json();

        $record = $model::query()->findOrFail($id);
        $this->assertSame(PhrReviewStatus::PENDING, $record->review_status);
        $read = $this->getJson("/api/v1/patients/{$patient->id}/{$resource}/{$id}")->assertOk()->json('data');
        $this->assertSame($read['version'], $restored['version']);
        $this->assertSame(['resource_type' => $resource, 'id' => $id, 'patient_id' => $patient->id, 'change_type' => 'upsert', 'changed_at' => now()->toIso8601String()], $restored['data']);
        $this->assertChangeIsAnUpsert($patient, $resource, $restored['data']);
        $change = PhrAgentRecordChange::query()->where('action', 'restored')->where('resource_type', $resource)->sole();
        $this->assertSame([$resource, $id, $tombstone['version'], $restored['version']], [$change->resource_type, $change->record_id, $change->version_before, $change->version_after]);

        // Again, with any version: it already stands.
        $this->restore($patient, $resource, $id, self::STALE)->assertOk()->assertJsonPath('outcome', 'unchanged')->assertJsonPath('version', $restored['version']);
        $this->assertSame(1, PhrAgentRecordChange::query()->where('action', 'restored')->where('resource_type', $resource)->count());
    }

    public function test_a_restored_record_keeps_its_encounter_link(): void
    {
        [$person, $patient] = $this->person();
        $visit = (int) $this->actingAs($person)->postJson("/api/phr/patients/{$patient->id}/office-visits", ['visit_date' => '2026-01-15'])->assertCreated()->json('office_visit.id');
        $lab = (int) $this->actingAs($person)->postJson("/api/phr/patients/{$patient->id}/lab-results", ['analyte' => 'Synthetic analyte'])->assertCreated()->json('lab_result.id');
        $this->actingAs($person)->postJson("/api/phr/patients/{$patient->id}/office-visits/{$visit}/links", ['links' => [['type' => 'lab-result', 'id' => $lab]]])->assertOk();
        $this->agent($person, self::DELETE_SCOPES);
        $this->assertSame($visit, $this->getJson("/api/v1/patients/{$patient->id}/lab-results/{$lab}")->assertOk()->json('data.encounter_id'));
        $tombstone = $this->agentDeletes($person, $patient, 'lab-results', $lab);

        $this->restore($patient, 'lab-results', $lab, $tombstone['version'])->assertOk();

        $this->assertSame($visit, $this->getJson("/api/v1/patients/{$patient->id}/lab-results/{$lab}")->assertOk()->json('data.encounter_id'));
    }

    public function test_a_fill_comes_back_with_the_medication_its_delete_released(): void
    {
        [$person, $patient] = $this->person();
        $fill = (int) $this->actingAs($person)->postJson("/api/phr/patients/{$patient->id}/medication-fills", ['filled_on' => '2026-01-15', 'quantity' => '30', 'drug_as_printed' => 'Synthetic drug 10 mg tab'])
            ->assertCreated()->json('medication_fill.id');
        $medication = (int) PhrMedicationFill::query()->findOrFail($fill)->medication_id;
        $tombstone = $this->agentDeletes($person, $patient, 'medication-fills', $fill);
        $this->assertNull(PhrMedication::query()->find($medication));

        $this->restore($patient, 'medication-fills', $fill, $tombstone['version'])->assertOk()
            ->assertJsonPath('restored_with', [['resource_type' => 'medications', 'id' => $medication]]);

        $this->assertSame($medication, PhrMedicationFill::query()->findOrFail($fill)->medication_id);
        $this->assertSame(PhrReviewStatus::PENDING, PhrMedication::query()->findOrFail($medication)->review_status);
    }

    public function test_a_document_needs_documents_delete_and_comes_back_pending(): void
    {
        [$person, $patient] = $this->person();
        $document = $this->document($patient, $person, 'synthetic-letter.pdf', null);
        $this->agent($person, [AgentApiScopes::DOCUMENTS_READ, AgentApiScopes::DOCUMENTS_DELETE]);
        $version = (string) $this->getJson("/api/v1/patients/{$patient->id}/documents/{$document->id}")->assertOk()->json('data.version');
        $tombstone = $this->deleteJson("/api/v1/patients/{$patient->id}/documents/{$document->id}", ['expected_version' => $version])->assertOk()->json('data');

        $this->agent($person, self::DELETE_SCOPES);
        $this->restore($patient, 'documents', $document->id, $tombstone['version'])->assertForbidden();
        $this->assertNotNull(PhrDocument::withTrashed()->findOrFail($document->id)->deleted_at);

        $this->agent($person, [AgentApiScopes::DOCUMENTS_READ, AgentApiScopes::DOCUMENTS_DELETE]);
        $this->restore($patient, 'documents', $document->id, $tombstone['version'])->assertOk()->assertJsonPath('outcome', 'restored');
        $this->getJson("/api/v1/patients/{$patient->id}/documents/{$document->id}")->assertOk()->assertJsonPath('data.review_status', PhrReviewStatus::PENDING);
        $this->assertChangeIsAnUpsert($patient, 'documents', ['resource_type' => 'documents', 'id' => $document->id, 'patient_id' => $patient->id, 'change_type' => 'upsert', 'changed_at' => now()->toIso8601String()]);
    }

    public function test_a_document_whose_file_another_document_now_holds_is_refused(): void
    {
        [$person, $patient] = $this->person();
        $first = $this->document($patient, $person, 'synthetic-statement.pdf', 'synthetic-source');
        $first->delete();
        $this->document($patient, $person, 'synthetic-statement-again.pdf', 'synthetic-source');
        $tombstone = app(AgentClinicalRecordVersion::class)->tombstone('documents', PhrDocument::withTrashed()->findOrFail($first->id));
        $this->agent($person, [AgentApiScopes::DOCUMENTS_DELETE]);

        $this->restore($patient, 'documents', $first->id, $tombstone)->assertConflict()->assertJsonPath('reason', 'duplicate_file');

        $this->assertNotNull(PhrDocument::withTrashed()->findOrFail($first->id)->deleted_at);
        $this->assertSame(0, PhrAgentRecordChange::query()->count());
    }

    public function test_an_eob_comes_back_with_the_fills_a_person_linked_to_it(): void
    {
        [$person, $patient] = $this->person();
        $eob = PhrEob::query()->create([
            'patient_id' => $patient->id, 'user_id' => $person->id, 'import_source' => 'synthetic', 'external_id' => 'eob-1', 'claim_number' => 'CLM-1',
            'claim_type' => 'pharmacy', 'provider_name' => 'Example Pharmacy', 'review_status' => PhrReviewStatus::CONFIRMED, 'processed_date' => '2026-01-15',
        ]);
        $line = PhrEobLine::query()->create(['eob_id' => $eob->id, 'patient_id' => $patient->id, 'line_number' => 1, 'procedure_code' => 'RX', 'code_type' => 'pharmacy_plan', 'service_start' => '2026-01-15', 'service_end' => '2026-01-15']);
        $fill = PhrMedicationFill::factory()->create(['patient_id' => $patient->id, 'user_id' => $person->id, 'import_source' => 'synthetic', 'external_id' => 'fill-1']);
        PhrMedicationFillEvidence::query()->create(['patient_id' => $patient->id, 'fill_id' => $fill->id, 'eob_line_id' => $line->id, 'source_kind' => 'eob', 'evidence_key' => str_repeat('a', 40)]);
        $tombstone = $this->agentDeletes($person, $patient, 'eobs', (int) $eob->id, "/api/v1/patients/{$patient->id}/eobs/{$eob->id}");
        $this->assertSame([], $this->getJson("/api/v1/patients/{$patient->id}/medication-fills/{$fill->id}")->assertOk()->json('data.eob_line_ids'));

        $this->travel(1)->minutes();
        $this->restore($patient, 'eobs', (int) $eob->id, $tombstone['version'])->assertOk()->assertJsonPath('outcome', 'restored');

        $this->getJson("/api/v1/patients/{$patient->id}/eobs/{$eob->id}")->assertOk()->assertJsonPath('data.review_status', PhrReviewStatus::PENDING);
        $this->assertSame([(int) $line->id], $this->getJson("/api/v1/patients/{$patient->id}/medication-fills/{$fill->id}")->assertOk()->json('data.eob_line_ids'));
        // The fill moves in changes.list, so a client mirroring it sees the link again.
        $this->assertSame(now()->toDateTimeString(), PhrMedicationFill::query()->findOrFail($fill->id)->updated_at?->toDateTimeString());
    }

    public function test_a_health_log_comes_back_with_the_entries_deleted_with_it_and_not_an_earlier_one(): void
    {
        [$person, $patient] = $this->person();
        $log = (int) $this->actingAs($person)->postJson("/api/phr/patients/{$patient->id}/health-logs", ['name' => 'Synthetic log', 'kind' => 'custom'])->assertCreated()->json('health_log.id');
        $entries = [];
        foreach (['2026-03-01T08:30:00Z', '2026-03-02T08:30:00Z', '2026-03-03T08:30:00Z'] as $at) {
            $entries[] = (int) $this->actingAs($person)->postJson("/api/phr/patients/{$patient->id}/health-logs/{$log}/entries", ['occurred_at' => $at])->assertCreated()->json('entry.id');
        }
        $this->actingAs($person)->deleteJson("/api/phr/patients/{$patient->id}/health-logs/{$log}/entries/{$entries[0]}")->assertNoContent();
        $this->travel(1)->minutes();
        $tombstone = $this->agentDeletes($person, $patient, 'health-logs', $log, "/api/v1/patients/{$patient->id}/health-logs/{$log}");

        // An entry of a deleted log is restored through its log.
        $entryTombstone = app(AgentClinicalRecordVersion::class)->tombstone('health-log-entries', PhrHealthLogEntry::withTrashed()->findOrFail($entries[1]));
        $this->restore($patient, 'health-log-entries', $entries[1], $entryTombstone)->assertConflict()->assertJsonPath('reason', 'parent_deleted');

        $this->restore($patient, 'health-logs', $log, $tombstone['version'])->assertOk()
            ->assertJsonPath('restored_with', [['resource_type' => 'health-log-entries', 'id' => $entries[1]], ['resource_type' => 'health-log-entries', 'id' => $entries[2]]]);

        $this->assertSame([$entries[1], $entries[2]], PhrHealthLogEntry::query()->where('health_log_id', $log)->orderBy('id')->pluck('id')->all());
        $this->assertTrue((bool) PhrHealthLog::query()->findOrFail($log)->name_reserved);
        $this->assertSame(2, $this->getJson("/api/v1/patients/{$patient->id}/health-logs/{$log}")->assertOk()->json('data.entries_count'));
        $changes = $this->getJson("/api/v1/patients/{$patient->id}/changes?".http_build_query(['resource_type' => ['health-log-entries']]))->assertOk()->json('data');
        $this->assertSame(['deleted', 'upsert', 'upsert'], collect($changes)->sortBy('id')->pluck('change_type')->values()->all());

        // The entry deleted on its own, before the log, is restored on its own now.
        $earlier = app(AgentClinicalRecordVersion::class)->tombstone('health-log-entries', PhrHealthLogEntry::withTrashed()->findOrFail($entries[0]));
        $this->restore($patient, 'health-log-entries', $entries[0], $earlier)->assertOk()->assertJsonPath('outcome', 'restored');
    }

    public function test_a_health_log_whose_name_was_reused_is_refused_and_nothing_changes(): void
    {
        [$person, $patient] = $this->person();
        $log = (int) $this->actingAs($person)->postJson("/api/phr/patients/{$patient->id}/health-logs", ['name' => 'Synthetic log', 'kind' => 'custom'])->assertCreated()->json('health_log.id');
        $tombstone = $this->agentDeletes($person, $patient, 'health-logs', $log, "/api/v1/patients/{$patient->id}/health-logs/{$log}");
        $this->actingAs($person)->postJson("/api/phr/patients/{$patient->id}/health-logs", ['name' => 'Synthetic log', 'kind' => 'symptom'])->assertCreated();
        $before = PhrHealthLog::withTrashed()->orderBy('id')->get()->toArray();
        $changes = PhrAgentRecordChange::query()->count();

        $this->agent($person, self::DELETE_SCOPES);
        $this->restore($patient, 'health-logs', $log, $tombstone['version'])->assertConflict()->assertJsonPath('reason', 'name_reserved');

        $this->assertSame($before, PhrHealthLog::withTrashed()->orderBy('id')->get()->toArray());
        $this->assertSame($changes, PhrAgentRecordChange::query()->count());
    }

    public function test_the_tombstone_version_and_the_access_rules_are_enforced(): void
    {
        [$person, $patient] = $this->person();
        $id = (int) $this->actingAs($person)->postJson("/api/phr/patients/{$patient->id}/allergies", ['substance' => 'Synthetic substance'])->assertCreated()->json('allergy.id');
        $tombstone = $this->agentDeletes($person, $patient, 'allergies', $id);

        // A stale tombstone, a missing version and a malformed type change nothing.
        $this->restore($patient, 'allergies', $id, self::STALE)->assertConflict();
        $this->postJson("/api/v1/patients/{$patient->id}/records/restore", ['resource_type' => 'allergies', 'record_id' => $id])->assertUnprocessable();
        $this->restore($patient, 'patients', $id, $tombstone['version'])->assertUnprocessable();
        // Another patient's id answers as missing; so does a patient the person cannot reach.
        [, $other] = $this->person();
        PhrPatientUserAccess::query()->create(['patient_id' => $other->id, 'user_id' => $person->id, 'access_level' => PhrPatientUserAccess::LEVEL_MANAGER, 'granted_by_user_id' => $other->owner_user_id, 'granted_at' => now()]);
        $this->restore($other, 'allergies', $id, $tombstone['version'])->assertNotFound();
        [, $unreachable] = $this->person();
        $this->restore($unreachable, 'allergies', $id, $tombstone['version'])->assertNotFound();
        // Writing is not deleting: without clinical:delete the restore is refused.
        $this->agent($person, [AgentApiScopes::CLINICAL_READ, AgentApiScopes::CLINICAL_WRITE]);
        $this->restore($patient, 'allergies', $id, $tombstone['version'])->assertForbidden();
        // A viewer may not restore.
        $viewer = $this->createUser();
        PhrPatientUserAccess::query()->create(['patient_id' => $patient->id, 'user_id' => $viewer->id, 'access_level' => PhrPatientUserAccess::LEVEL_VIEWER, 'granted_by_user_id' => $person->id, 'granted_at' => now()]);
        $this->agent($viewer, self::DELETE_SCOPES);
        $this->restore($patient, 'allergies', $id, $tombstone['version'])->assertForbidden();

        $this->assertNotNull(PhrAllergy::withTrashed()->findOrFail($id)->deleted_at);
        $this->assertSame(0, PhrAgentRecordChange::query()->where('action', 'restored')->count());
    }

    public function test_records_restore_over_mcp_lands_in_clinical_writes(): void
    {
        [$person, $patient] = $this->person();
        $id = (int) $this->actingAs($person)->postJson("/api/phr/patients/{$patient->id}/conditions", ['name' => 'Synthetic condition'])->assertCreated()->json('condition.id');
        $tombstone = $this->agentDeletes($person, $patient, 'conditions', $id);
        $this->mcpSession($person, [AgentApiScopes::MCP_USE, ...self::DELETE_SCOPES]);

        $restored = $this->tool('records.restore', ['resource_type' => 'conditions', 'patient_id' => $patient->id, 'record_id' => $id, 'expected_version' => $tombstone['version']]);

        $this->assertSame('restored', $restored['outcome']);
        $this->assertSame(PhrReviewStatus::PENDING, PhrCondition::query()->findOrFail($id)->review_status);
        $this->assertSame('clinical_writes', AgentMcpToolsets::toolsetFor('records.restore'));
        $this->assertSame(1, PhrAgentRecordChange::query()->where('action', 'restored')->count());
    }

    public function test_a_person_restores_from_the_history_page_and_no_app_change_is_recorded(): void
    {
        [$person, $patient] = $this->person();
        $id = (int) $this->actingAs($person)->postJson("/api/phr/patients/{$patient->id}/procedures", ['name' => 'Synthetic procedure'])->assertCreated()->json('procedure.id');
        $tombstone = $this->agentDeletes($person, $patient, 'procedures', $id);
        $this->actingAs($person);
        $listed = $this->getJson("/api/phr/patients/{$patient->id}/deleted-records")->assertOk()->json('records.0');
        $this->assertSame(['procedures', $id, 'Synthetic procedure', 'app', 'Synthetic Assistant', $tombstone['version']], [
            $listed['resource_type'], $listed['id'], $listed['label'], $listed['deleted_by']['kind'], $listed['deleted_by']['name'], $listed['version'],
        ]);

        $this->postJson("/api/phr/patients/{$patient->id}/deleted-records/procedures/{$id}/restore", ['expected_version' => $tombstone['version']])
            ->assertOk()->assertJsonPath('outcome', 'restored')->assertJsonPath('review_status', PhrReviewStatus::PENDING);
        $this->postJson("/api/phr/patients/{$patient->id}/deleted-records/procedures/{$id}/restore")->assertOk()->assertJsonPath('outcome', 'unchanged');

        $this->assertSame([], $this->getJson("/api/phr/patients/{$patient->id}/deleted-records")->assertOk()->json('records'));
        $this->assertSame(0, PhrAgentRecordChange::query()->where('action', 'restored')->count());
        // A person's own delete is attributed to a person (a delete is told apart from an
        // earlier one by its time, to the second).
        $this->travel(1)->seconds();
        $this->actingAs($person)->deleteJson("/api/phr/patients/{$patient->id}/procedures/{$id}")->assertNoContent();
        $this->assertSame('person', $this->getJson("/api/phr/patients/{$patient->id}/deleted-records")->assertOk()->json('records.0.deleted_by.kind'));
    }

    /**
     * The agent deletes the record by its current version and answers with its tombstone.
     *
     * @return array<string, mixed>
     */
    private function agentDeletes(User $person, PhrPatient $patient, string $resource, int $id, ?string $url = null): array
    {
        $this->agent($person, self::DELETE_SCOPES);
        $url ??= "/api/v1/patients/{$patient->id}/{$resource}/{$id}";
        $version = (string) $this->getJson($url)->assertOk()->json('data.version');
        $tombstone = $this->deleteJson($url, ['expected_version' => $version])->assertOk()->json('data');
        $this->assertSame(app(AgentClinicalRecordVersion::class)->tombstone($resource, AgentRecordSearchCatalog::definition($resource)['model']::withTrashed()->findOrFail($id)), $tombstone['version']);
        $feed = $this->getJson("/api/v1/patients/{$patient->id}/changes?".http_build_query(['resource_type' => [$resource]]))->assertOk()->json('data');
        $this->assertContains($tombstone, $feed);

        return $tombstone;
    }

    private function restore(PhrPatient $patient, string $resource, int $id, string $version): TestResponse
    {
        return $this->postJson("/api/v1/patients/{$patient->id}/records/restore", ['resource_type' => $resource, 'record_id' => $id, 'expected_version' => $version]);
    }

    /** @param  array<string, mixed>  $expected */
    private function assertChangeIsAnUpsert(PhrPatient $patient, string $resource, array $expected): void
    {
        $this->agent(User::query()->findOrFail($patient->owner_user_id), [AgentApiScopes::CLINICAL_READ, AgentApiScopes::DOCUMENTS_READ, AgentApiScopes::CLINICAL_DELETE, AgentApiScopes::DOCUMENTS_DELETE]);
        $entry = collect($this->getJson("/api/v1/patients/{$patient->id}/changes?".http_build_query(['resource_type' => [$resource]]))->assertOk()->json('data'))
            ->firstWhere('id', $expected['id']);
        $this->assertIsArray($entry);
        $this->assertSame($expected, array_intersect_key($entry, $expected));
        $this->assertArrayHasKey('data', $entry);
    }

    private function document(PhrPatient $patient, User $person, string $filename, ?string $importSource): PhrDocument
    {
        $bytes = '%PDF-1.4 synthetic restore document';
        $path = 'documents/'.Str::uuid()->toString().'/'.$filename;
        Storage::disk(PhrDocument::STORAGE_DISK)->put($path, $bytes);

        return PhrDocument::query()->create([
            'patient_id' => $patient->id, 'user_id' => $person->id, 'title' => $filename, 'document_type' => 'other',
            'original_filename' => $filename, 'storage_disk' => PhrDocument::STORAGE_DISK, 'storage_path' => $path,
            'mime_type' => 'application/pdf', 'byte_size' => strlen($bytes), 'file_hash' => hash('sha256', $bytes),
            'source' => 'manual_upload', 'import_source' => $importSource, 'external_id' => $importSource === null ? null : Str::uuid()->toString(),
        ]);
    }

    private function transition(PhrPatient $patient): PhrMedicationTransition
    {
        $visit = PhrOfficeVisit::query()->create([
            'patient_id' => $patient->id, 'user_id' => $patient->owner_user_id, 'visit_date' => '2026-02-09', 'encounter_class' => 'IMP',
        ]);
        $medication = PhrMedication::query()->create([
            'patient_id' => $patient->id, 'user_id' => $patient->owner_user_id, 'name' => 'Synthetic home medication 10 mg oral tablet',
            'status' => 'active', 'category' => 'community', 'review_status' => PhrReviewStatus::CONFIRMED,
        ]);

        return PhrMedicationTransition::query()->create([
            'patient_id' => $patient->id, 'user_id' => $patient->owner_user_id, 'office_visit_id' => $visit->id,
            'home_medication_id' => $medication->id, 'phase' => 'admission', 'action' => 'held', 'review_status' => PhrReviewStatus::CONFIRMED,
        ]);
    }

    /** @return array{0: User, 1: PhrPatient} */
    private function person(): array
    {
        $owner = $this->createUser();
        $patient = PhrPatient::query()->create(['owner_user_id' => $owner->id, 'display_name' => 'Pat Example']);
        PhrPatientUserAccess::query()->create([
            'patient_id' => $patient->id, 'user_id' => $owner->id, 'access_level' => PhrPatientUserAccess::LEVEL_OWNER,
            'granted_by_user_id' => $owner->id, 'granted_at' => now(),
        ]);

        return [$owner, $patient];
    }

    /** @param  list<string>  $scopes */
    private function agent(User $user, array $scopes): void
    {
        Passport::actingAs($user, $scopes, 'api', $this->client);
    }

    /** @param  list<string>  $scopes */
    private function mcpSession(User $user, array $scopes): void
    {
        unset($this->session);
        $this->agent($user, $scopes);
        $init = $this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'Synthetic', 'version' => '1.0.0'],
        ]], '/api/v1/mcp?toolsets=all');
        $this->session = (string) $init->headers->get('Mcp-Session-Id');
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function tool(string $name, array $arguments): array
    {
        $response = $this->mcp(['jsonrpc' => '2.0', 'id' => ++$this->nextId, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]]);
        $result = $response->json('result') ?? $this->fail('No result: '.$response->getContent());
        $this->assertFalse($result['isError'] ?? false, $name.': '.json_encode($result));

        return $result['structuredContent'];
    }

    /** @param  array<string, mixed>  $message */
    private function mcp(array $message, string $url = '/api/v1/mcp'): TestResponse
    {
        $headers = ['Mcp-Protocol-Version' => '2025-06-18'];
        if (isset($this->session) && $message['method'] !== 'initialize') {
            $headers['Mcp-Session-Id'] = $this->session;
        }

        return $this->postJson($url, $message, $headers)->assertOk();
    }
}
