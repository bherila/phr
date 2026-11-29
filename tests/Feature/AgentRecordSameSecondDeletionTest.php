<?php

namespace Tests\Feature;

use App\Models\PhrAgentRecordChange;
use App\Models\PhrAllergy;
use App\Models\PhrDocument;
use App\Models\PhrHealthLogEntry;
use App\Models\PhrMedication;
use App\Models\PhrMedicationFill;
use App\Models\PhrPatient;
use App\Models\PhrPatientUserAccess;
use App\Models\User;
use App\Support\AgentApi\AgentApiScopes;
use App\Support\AgentApi\AgentClinicalRecordVersion;
use App\Support\PHR\PhrReviewStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\ConfiguresPassportKeys;
use Tests\TestCase;

/**
 * Deletes, restores and relation changes within one second (#476). Time is frozen, so
 * every step lands in the same second deleted_at and updated_at resolve to; each test
 * fails if a deletion is told apart, or a cascade's membership read, by that second. Every
 * value is synthetic.
 */
final class AgentRecordSameSecondDeletionTest extends TestCase
{
    use ConfiguresPassportKeys;
    use RefreshDatabase;

    private const array DELETE_SCOPES = [AgentApiScopes::CLINICAL_READ, AgentApiScopes::CLINICAL_DELETE];

    private Client $client;

    private User $person;

    private PhrPatient $patient;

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
        $this->person = $this->createUser();
        $this->patient = PhrPatient::query()->create(['owner_user_id' => $this->person->id, 'display_name' => 'Pat Example']);
        PhrPatientUserAccess::query()->create([
            'patient_id' => $this->patient->id, 'user_id' => $this->person->id, 'access_level' => PhrPatientUserAccess::LEVEL_OWNER,
            'granted_by_user_id' => $this->person->id, 'granted_at' => now(),
        ]);
    }

    /**
     * Deleted, restored and deleted again in one second: the second tombstone differs from
     * the first, so a delayed restore carrying the first is refused and the newer delete stands.
     */
    public function test_a_tombstone_names_its_own_deletion_even_within_one_second(): void
    {
        $id = (int) $this->actingAs($this->person)->postJson($this->browser('allergies'), ['substance' => 'Synthetic substance'])->assertCreated()->json('allergy.id');
        $first = $this->agentDeletes('allergies', $id);
        $this->restore('allergies', $id, $first)->assertOk()->assertJsonPath('outcome', 'restored');
        $second = $this->agentDeletes('allergies', $id);

        $this->assertNotSame($first, $second);
        $this->restore('allergies', $id, $first)->assertConflict();
        $this->assertNotNull(PhrAllergy::withTrashed()->findOrFail($id)->deleted_at, 'The stale tombstone undid nothing.');
        $this->restore('allergies', $id, $second)->assertOk()->assertJsonPath('outcome', 'restored');
        $this->assertNull(PhrAllergy::withTrashed()->findOrFail($id)->deletion_id, 'A standing record has no deletion.');
    }

    /**
     * An entry deleted on its own, then its log, in the same second: the log's restore brings
     * back only the entries its delete took, and the History page lists the other entry.
     */
    public function test_an_entry_deleted_on_its_own_in_the_same_second_as_its_log_is_not_part_of_the_log_delete(): void
    {
        $log = (int) $this->actingAs($this->person)->postJson($this->browser('health-logs'), ['name' => 'Synthetic log', 'kind' => 'custom'])->assertCreated()->json('health_log.id');
        $entries = [];
        foreach (['2026-03-01T08:30:00Z', '2026-03-02T08:30:00Z'] as $at) {
            $entries[] = (int) $this->actingAs($this->person)->postJson($this->browser("health-logs/{$log}/entries"), ['occurred_at' => $at])->assertCreated()->json('entry.id');
        }
        $this->actingAs($this->person)->deleteJson($this->browser("health-logs/{$log}/entries/{$entries[0]}"))->assertNoContent();
        $tombstone = $this->agentDeletes('health-logs', $log, "/api/v1/patients/{$this->patient->id}/health-logs/{$log}");
        $this->assertSame(
            PhrHealthLogEntry::withTrashed()->findOrFail($entries[0])->getRawOriginal('deleted_at'),
            PhrHealthLogEntry::withTrashed()->findOrFail($entries[1])->getRawOriginal('deleted_at'),
            'Both entries were deleted in the same second.',
        );

        $deleted = collect($this->actingAs($this->person)->getJson("/api/phr/patients/{$this->patient->id}/deleted-records")->assertOk()->json('records'));
        $this->assertSame([$entries[0]], $deleted->where('resource_type', 'health-log-entries')->pluck('id')->all(), 'The entry deleted on its own is listed.');
        $this->assertSame(1, $deleted->firstWhere('resource_type', 'health-logs')['entries_deleted_with']);

        $this->agent();
        $this->restore('health-logs', $log, $tombstone)->assertOk()
            ->assertJsonPath('restored_with', [['resource_type' => 'health-log-entries', 'id' => $entries[1]]]);
        $this->assertSame([$entries[1]], PhrHealthLogEntry::query()->where('health_log_id', $log)->pluck('id')->all());
        $this->assertNotNull(PhrHealthLogEntry::withTrashed()->findOrFail($entries[0])->deleted_at);
    }

    /**
     * A person deletes the medication a fill created, then the fill is deleted, in the same
     * second: restoring the fill does not bring back the medication someone deleted on its own.
     */
    public function test_a_fill_restore_does_not_revive_a_medication_deleted_on_its_own_in_the_same_second(): void
    {
        $fill = $this->fill();
        $medication = (int) PhrMedicationFill::query()->findOrFail($fill)->medication_id;
        $this->actingAs($this->person)->deleteJson($this->browser("medications/{$medication}"))->assertNoContent();
        $tombstone = $this->agentDeletes('medication-fills', $fill);
        $this->assertSame(
            PhrMedication::withTrashed()->findOrFail($medication)->getRawOriginal('deleted_at'),
            PhrMedicationFill::withTrashed()->findOrFail($fill)->getRawOriginal('deleted_at'),
        );

        $this->restore('medication-fills', $fill, $tombstone)->assertOk()->assertJsonPath('restored_with', []);

        $this->assertNotNull(PhrMedication::withTrashed()->findOrFail($medication)->deleted_at, 'The medication deleted on its own stays deleted.');
        $this->assertNotSame($medication, PhrMedicationFill::query()->findOrFail($fill)->medication_id, 'The fill is linked as a new fill is.');
    }

    /**
     * The fill's delete releases its medication and its restore brings it back, again and again
     * in one second, and the medication goes each time the fill does: the restore is a
     * lifecycle save, not an edit, so orphan cleanup still applies once the fill goes again.
     */
    public function test_a_restored_fills_untouched_medication_is_still_cleaned_up_when_the_fill_goes_again(): void
    {
        $fill = $this->fill();
        $medication = (int) PhrMedicationFill::query()->findOrFail($fill)->medication_id;
        $tombstone = $this->agentDeletes('medication-fills', $fill);
        $this->assertNotNull(PhrMedication::withTrashed()->findOrFail($medication)->deleted_at);

        // Later than the medication was made: the restore moves its updated_at past created_at.
        $this->travel(1)->minutes();
        $this->restore('medication-fills', $fill, $tombstone)->assertOk()->assertJsonPath('restored_with', [['resource_type' => 'medications', 'id' => $medication]]);
        $restored = PhrMedication::query()->findOrFail($medication);
        $this->assertTrue($restored->updated_at?->gt($restored->created_at));
        $this->assertNull($restored->edited_at);

        $again = $this->agentDeletes('medication-fills', $fill);
        $this->assertNotNull(PhrMedication::withTrashed()->findOrFail($medication)->deleted_at, 'The untouched medication went with the fill again.');
        $this->restore('medication-fills', $fill, $again)->assertOk()->assertJsonPath('restored_with', [['resource_type' => 'medications', 'id' => $medication]]);

        // A person's edit is kept, whatever happens to the fill after it.
        $this->actingAs($this->person)->patchJson($this->browser("medications/{$medication}"), ['name' => 'Synthetic drug, renamed'])->assertOk();
        $this->assertNotNull(PhrMedication::query()->findOrFail($medication)->edited_at);
        $this->agentDeletes('medication-fills', $fill);
        $this->assertNull(PhrMedication::query()->findOrFail($medication)->deleted_at, 'An edited medication stays.');
    }

    /**
     * An agent changes only a pending document's addendum link, in the same second its
     * updated_at already holds: the History change log has exactly one row for it, with the
     * versions before and after.
     */
    public function test_a_relation_only_document_change_writes_one_change_row(): void
    {
        $original = $this->document('synthetic-note.pdf');
        $addendum = $this->document('synthetic-addendum.pdf');
        Passport::actingAs($this->person, [AgentApiScopes::DOCUMENTS_READ, AgentApiScopes::DOCUMENTS_WRITE], 'api', $this->client);
        $url = "/api/v1/patients/{$this->patient->id}/documents/{$addendum->id}";
        $before = (string) $this->getJson($url)->assertOk()->json('data.version');

        $after = $this->patchJson($url, ['expected_version' => $before, 'data' => ['relates_to' => ['document_id' => $original->id, 'relation' => 'appends']]])
            ->assertOk()->assertJsonPath('outcome', 'updated')->json('version');

        $this->assertSame(now()->toDateTimeString(), PhrDocument::query()->findOrFail($addendum->id)->updated_at?->toDateTimeString(), 'updated_at did not move.');
        $rows = PhrAgentRecordChange::query()->where('resource_type', 'documents')->where('record_id', $addendum->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame([PhrAgentRecordChange::UPDATED, $before, $after], [$rows[0]->action, $rows[0]->version_before, $rows[0]->version_after]);

        // A link and a column in one change are still one row, from the version the app read.
        $title = $this->patchJson($url, ['expected_version' => $after, 'data' => ['title' => 'Synthetic addendum, retitled', 'relates_to' => null]])
            ->assertOk()->assertJsonPath('outcome', 'updated')->json('version');
        $rows = PhrAgentRecordChange::query()->where('resource_type', 'documents')->where('record_id', $addendum->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame([$after, $title], [$rows[1]->version_before, $rows[1]->version_after]);
    }

    /** The tombstone version of the agent's delete, after it reads the record's version. */
    private function agentDeletes(string $resource, int $id, ?string $url = null): string
    {
        $this->agent();
        $url ??= "/api/v1/patients/{$this->patient->id}/{$resource}/{$id}";
        $version = (string) $this->getJson($url)->assertOk()->json('data.version');
        $tombstone = (string) $this->deleteJson($url, ['expected_version' => $version])->assertOk()->assertJsonPath('outcome', 'deleted')->json('data.version');
        $model = match ($resource) {
            'allergies' => PhrAllergy::class,
            'medication-fills' => PhrMedicationFill::class,
            default => null,
        };
        if ($model !== null) {
            $this->assertSame(app(AgentClinicalRecordVersion::class)->tombstone($resource, $model::withTrashed()->findOrFail($id)), $tombstone);
        }

        return $tombstone;
    }

    /** @return TestResponse<Response> */
    private function restore(string $resource, int $id, string $version): TestResponse
    {
        $this->agent();

        return $this->postJson("/api/v1/patients/{$this->patient->id}/records/restore", ['resource_type' => $resource, 'record_id' => $id, 'expected_version' => $version]);
    }

    private function fill(): int
    {
        $fill = (int) $this->actingAs($this->person)->postJson($this->browser('medication-fills'), ['filled_on' => '2026-01-15', 'quantity' => '30', 'drug_as_printed' => 'Synthetic drug 10 mg tab'])
            ->assertCreated()->json('medication_fill.id');
        $medication = PhrMedication::query()->findOrFail(PhrMedicationFill::query()->findOrFail($fill)->medication_id);
        $this->assertSame([PhrReviewStatus::PENDING, null], [$medication->review_status, $medication->edited_at]);

        return $fill;
    }

    private function document(string $filename): PhrDocument
    {
        $bytes = '%PDF-1.4 synthetic same-second document '.$filename;
        $path = 'documents/'.Str::uuid()->toString().'/'.$filename;
        Storage::disk(PhrDocument::STORAGE_DISK)->put($path, $bytes);

        return PhrDocument::query()->create([
            'patient_id' => $this->patient->id, 'user_id' => $this->person->id, 'title' => $filename, 'document_type' => 'other',
            'original_filename' => $filename, 'storage_disk' => PhrDocument::STORAGE_DISK, 'storage_path' => $path,
            'mime_type' => 'application/pdf', 'byte_size' => strlen($bytes), 'file_hash' => hash('sha256', $bytes),
            'source' => 'manual_upload', 'review_status' => PhrReviewStatus::PENDING,
        ]);
    }

    private function browser(string $path): string
    {
        return "/api/phr/patients/{$this->patient->id}/{$path}";
    }

    private function agent(): void
    {
        Passport::actingAs($this->person, [...self::DELETE_SCOPES, AgentApiScopes::DOCUMENTS_READ], 'api', $this->client);
    }
}
