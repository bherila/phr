<?php

namespace Tests\Feature;

use App\Models\PhrAgentRecordChange;
use App\Models\PhrAllergy;
use App\Models\PhrDocument;
use App\Models\PhrHealthLog;
use App\Models\PhrHealthLogEntry;
use App\Models\PhrPatient;
use App\Models\PhrPatientUserAccess;
use App\Models\User;
use App\Support\AgentApi\AgentApiScopes;
use App\Support\AgentApi\AgentClinicalRecordVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Tests\Concerns\ConfiguresPassportKeys;
use Tests\TestCase;

/**
 * The per-record log of what connected apps changed (#468): one row per record a request
 * touched, written in the write's transaction, none for a refused write or a person's own
 * change, and pruned after its retention. Every value is synthetic.
 */
final class AgentRecordChangeLogTest extends TestCase
{
    use ConfiguresPassportKeys;
    use RefreshDatabase;

    private const string STALE = '0000000000000000000000000000000000000000000000000000000000000000';

    private Client $client;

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

    public function test_an_upsert_records_who_created_and_updated_the_record_with_its_versions(): void
    {
        [$person, $patient] = $this->person();
        $this->agent($person, [AgentApiScopes::CLINICAL_READ, AgentApiScopes::CLINICAL_WRITE]);
        $url = "/api/v1/patients/{$patient->id}/allergies";

        $created = $this->putJson($url, ['source_document_id' => null, 'expected_version' => null, 'external_id' => 'synthetic-allergy', 'data' => ['substance' => 'Synthetic substance']])->assertCreated();
        $id = (int) $created->json('data.id');
        $row = PhrAgentRecordChange::query()->sole();
        $this->assertSame([$patient->id, 'allergies', $id, 'created', (string) $this->client->getKey(), 'Synthetic Assistant', $person->id, null, $created->json('version')], [
            $row->patient_id, $row->resource_type, $row->record_id, $row->action, $row->oauth_client_id, $row->client_name, $row->acting_user_id, $row->version_before, $row->version_after,
        ]);
        $this->assertSame($created->headers->get('X-Request-Id'), $row->request_id);

        // The same data again changes nothing, and a stale version is refused: neither is a change.
        $this->putJson($url, ['source_document_id' => null, 'expected_version' => null, 'external_id' => 'synthetic-allergy', 'data' => ['substance' => 'Synthetic substance']])->assertOk()->assertJsonPath('outcome', 'unchanged');
        $this->putJson($url, ['source_document_id' => null, 'expected_version' => null, 'external_id' => 'synthetic-allergy', 'expected_version' => self::STALE, 'data' => ['substance' => 'Changed substance']])->assertConflict();
        $this->patchJson("{$url}/{$id}", ['expected_version' => self::STALE, 'data' => ['reaction' => 'Synthetic hives']])->assertConflict();
        $this->assertSame(1, PhrAgentRecordChange::query()->count());

        $this->travel(1)->seconds();
        $updated = $this->patchJson("{$url}/{$id}", ['expected_version' => $created->json('version'), 'data' => ['reaction' => 'Synthetic hives']])->assertOk();
        $row = PhrAgentRecordChange::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(['updated', $created->json('version'), $updated->json('version')], [$row->action, $row->version_before, $row->version_after]);
        $this->assertSame(2, PhrAgentRecordChange::query()->count());
    }

    public function test_a_refused_write_and_a_persons_own_change_record_nothing(): void
    {
        [$person, $patient] = $this->person();
        $id = (int) $this->actingAs($person)->postJson("/api/phr/patients/{$patient->id}/allergies", ['substance' => 'Synthetic substance'])->assertCreated()->json('allergy.id');
        $this->actingAs($person)->patchJson("/api/phr/patients/{$patient->id}/allergies/{$id}", ['reaction' => 'Synthetic hives'])->assertOk();

        // Without the delete scope (403), and for a patient the person cannot reach (404).
        $this->agent($person, [AgentApiScopes::CLINICAL_READ, AgentApiScopes::CLINICAL_WRITE]);
        $version = (string) $this->getJson("/api/v1/patients/{$patient->id}/allergies/{$id}")->assertOk()->json('data.version');
        $this->deleteJson("/api/v1/patients/{$patient->id}/allergies/{$id}", ['expected_version' => $version])->assertForbidden();
        [, $other] = $this->person();
        $this->putJson("/api/v1/patients/{$other->id}/allergies", ['source_document_id' => null, 'expected_version' => null, 'external_id' => 'synthetic', 'data' => ['substance' => 'Synthetic']])->assertNotFound();

        $this->actingAs($person)->deleteJson("/api/phr/patients/{$patient->id}/allergies/{$id}")->assertNoContent();
        $this->assertSame(0, PhrAgentRecordChange::query()->count());
    }

    public function test_a_health_log_delete_records_the_log_and_its_entries_are_derivable(): void
    {
        [$person, $patient] = $this->person();
        $logId = (int) $this->actingAs($person)->postJson("/api/phr/patients/{$patient->id}/health-logs", ['name' => 'Synthetic log', 'kind' => 'custom'])->assertCreated()->json('health_log.id');
        foreach (['2026-03-01T08:30:00Z', '2026-03-02T08:30:00Z'] as $at) {
            $this->actingAs($person)->postJson("/api/phr/patients/{$patient->id}/health-logs/{$logId}/entries", ['occurred_at' => $at])->assertCreated();
        }
        $this->agent($person, [AgentApiScopes::CLINICAL_READ, AgentApiScopes::CLINICAL_DELETE]);
        $url = "/api/v1/patients/{$patient->id}/health-logs/{$logId}";
        $version = (string) $this->getJson($url)->assertOk()->json('data.version');

        $deleted = $this->deleteJson($url, ['expected_version' => $version])->assertOk();

        $row = PhrAgentRecordChange::query()->sole();
        $this->assertSame(['health-logs', $logId, 'deleted', $version, $deleted->json('data.version')], [$row->resource_type, $row->record_id, $row->action, $row->version_before, $row->version_after]);
        // The entries went with it at the log's own moment, which is how the History page
        // attributes them to the log's delete and brings them back with it.
        $log = PhrHealthLog::withTrashed()->findOrFail($logId);
        $this->assertSame(2, PhrHealthLogEntry::onlyTrashed()->where('health_log_id', $logId)->where('deleted_at', $log->getRawOriginal('deleted_at'))->count());
        $this->actingAs($person);
        $listed = $this->getJson("/api/phr/patients/{$patient->id}/deleted-records")->assertOk()->json('records');
        $this->assertSame([['health-logs', $logId, 2, 'app', 'Synthetic Assistant']], array_map(
            static fn (array $record): array => [$record['resource_type'], $record['id'], $record['entries_deleted_with'], $record['deleted_by']['kind'], $record['deleted_by']['name']],
            $listed,
        ));
    }

    public function test_links_are_recorded_against_the_record_naming_the_visit(): void
    {
        [$person, $patient] = $this->person();
        $visit = (int) $this->actingAs($person)->postJson("/api/phr/patients/{$patient->id}/office-visits", ['visit_date' => '2026-01-15'])->assertCreated()->json('office_visit.id');
        $lab = (int) $this->actingAs($person)->postJson("/api/phr/patients/{$patient->id}/lab-results", ['analyte' => 'Synthetic analyte'])->assertCreated()->json('lab_result.id');
        $this->agent($person, [AgentApiScopes::CLINICAL_READ, AgentApiScopes::CLINICAL_WRITE]);

        $this->postJson("/api/v1/patients/{$patient->id}/office-visits/{$visit}/links", ['resource_type' => 'lab-result', 'resource_id' => $lab])->assertOk();
        $this->postJson("/api/v1/patients/{$patient->id}/office-visits/{$visit}/links", ['resource_type' => 'lab-result', 'resource_id' => $lab])->assertOk();
        $this->deleteJson("/api/v1/patients/{$patient->id}/office-visits/{$visit}/links/lab-result/{$lab}")->assertOk();

        $this->assertSame([
            ['lab-results', $lab, 'linked', 'office-visits', $visit],
            ['lab-results', $lab, 'unlinked', 'office-visits', $visit],
        ], PhrAgentRecordChange::query()->orderBy('id')->get()->map(static fn (PhrAgentRecordChange $change): array => [
            $change->resource_type, $change->record_id, $change->action, $change->related_resource_type, $change->related_record_id,
        ])->all());
    }

    public function test_the_history_pages_are_for_people_who_can_edit_and_filter_by_app_and_action(): void
    {
        [$person, $patient] = $this->person();
        $this->agent($person, [AgentApiScopes::CLINICAL_READ, AgentApiScopes::CLINICAL_WRITE, AgentApiScopes::CLINICAL_DELETE]);
        $first = $this->putJson("/api/v1/patients/{$patient->id}/conditions", ['source_document_id' => null, 'expected_version' => null, 'external_id' => 'synthetic-condition', 'data' => ['name' => 'Synthetic condition']])->assertCreated();
        $this->deleteJson("/api/v1/patients/{$patient->id}/conditions/{$first->json('data.id')}", ['expected_version' => $first->json('version')])->assertOk();
        $otherClient = Client::query()->create([
            'name' => 'Synthetic Other App', 'secret' => null, 'provider' => 'users',
            'redirect_uris' => ['https://other.example.test/callback'], 'grant_types' => ['authorization_code'], 'revoked' => false,
        ]);
        Passport::actingAs($person, [AgentApiScopes::CLINICAL_WRITE], 'api', $otherClient);
        $this->putJson("/api/v1/patients/{$patient->id}/allergies", ['source_document_id' => null, 'expected_version' => null, 'external_id' => 'synthetic-allergy', 'data' => ['substance' => 'Synthetic substance']])->assertCreated();

        $this->actingAs($person);
        $all = $this->getJson("/api/phr/patients/{$patient->id}/app-changes")->assertOk();
        $this->assertSame(['created', 'deleted', 'created'], array_column($all->json('changes'), 'action'));
        $this->assertSame([false, true, false], array_column($all->json('changes'), 'restorable'));
        $this->assertSame(['Synthetic Assistant', 'Synthetic Other App'], array_column($all->json('apps'), 'name'));
        $this->assertSame(['allergies'], array_column($this->getJson("/api/phr/patients/{$patient->id}/app-changes?client_id={$otherClient->getKey()}")->json('changes'), 'resource_type'));
        $this->assertSame(['conditions'], array_column($this->getJson("/api/phr/patients/{$patient->id}/app-changes?action=deleted")->json('changes'), 'resource_type'));

        $viewer = $this->createUser();
        PhrPatientUserAccess::query()->create(['patient_id' => $patient->id, 'user_id' => $viewer->id, 'access_level' => PhrPatientUserAccess::LEVEL_VIEWER, 'granted_by_user_id' => $person->id, 'granted_at' => now()]);
        $this->actingAs($viewer);
        $this->getJson("/api/phr/patients/{$patient->id}/app-changes")->assertForbidden();
        $this->getJson("/api/phr/patients/{$patient->id}/deleted-records")->assertForbidden();
        $this->postJson("/api/phr/patients/{$patient->id}/deleted-records/conditions/{$first->json('data.id')}/restore")->assertForbidden();
        $stranger = $this->createUser();
        $this->actingAs($stranger);
        $this->getJson("/api/phr/patients/{$patient->id}/app-changes")->assertNotFound();
    }

    public function test_rows_older_than_the_retention_are_pruned(): void
    {
        [$person, $patient] = $this->person();
        $row = static fn (Carbon $at): array => [
            'patient_id' => $patient->id, 'resource_type' => 'allergies', 'record_id' => 1, 'action' => 'created',
            'oauth_client_id' => '00000000-0000-4000-8000-000000000468', 'client_name' => 'Synthetic Assistant', 'acting_user_id' => $person->id, 'created_at' => $at,
        ];
        PhrAgentRecordChange::query()->create($row(now()->subDays(731)));
        $kept = PhrAgentRecordChange::query()->create($row(now()->subDays(729)));

        $this->artisan('phr:agent-api:prune-record-changes')->assertSuccessful();
        $this->assertSame([$kept->id], PhrAgentRecordChange::query()->pluck('id')->all());

        config(['agent_api.record_change_retention_days' => 30]);
        $this->artisan('phr:agent-api:prune-record-changes')->assertSuccessful();
        $this->assertSame(0, PhrAgentRecordChange::query()->count());
    }

    public function test_a_tombstone_version_names_the_delete(): void
    {
        [$person, $patient] = $this->person();
        $id = (int) $this->actingAs($person)->postJson("/api/phr/patients/{$patient->id}/allergies", ['substance' => 'Synthetic substance'])->assertCreated()->json('allergy.id');
        $this->actingAs($person)->deleteJson("/api/phr/patients/{$patient->id}/allergies/{$id}")->assertNoContent();
        $versions = app(AgentClinicalRecordVersion::class);
        $record = PhrAllergy::withTrashed()->findOrFail($id);
        $first = $versions->tombstone('allergies', $record);
        $this->assertSame($first, $versions->tombstone('allergies', $record->fresh()));
        $this->assertNotSame($first, $versions->tombstone('conditions', $record));
        $record->forceFill(['deleted_at' => now()->addMinute()]);
        $this->assertNotSame($first, $versions->tombstone('allergies', $record));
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
}
