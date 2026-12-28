<?php

namespace Tests\Feature\PHR;

use App\Models\PhrAllergy;
use App\Models\PhrDocument;
use App\Models\PhrGoal;
use App\Models\PhrHealthLog;
use App\Models\PhrHealthLogEntry;
use App\Models\PhrLabResult;
use App\Models\PhrMedication;
use App\Models\PhrMedicationFill;
use App\Models\PhrPatient;
use App\Models\PhrPatientUserAccess;
use App\Models\User;
use App\Services\PHR\Documents\PhrDocumentRelations;
use App\Services\PHR\HealthLog\PhrHealthLogService;
use App\Services\PHR\Import\PhrFhirImporter;
use App\Services\PHR\Import\PhrImportModelUpserter;
use App\Support\PHR\PhrReviewStatus;
use App\Support\PHR\PhrRowLock;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Tests\Support\FakesOpenFda;
use Tests\TestCase;

/**
 * Read-then-write races (#470). Each test lets a write read its row, then commits a change
 * as another request would, then lets the first write go on with the model it read. SQLite
 * has no row locks and serializes writers, so these exercise the stale-model path: the write
 * must re-read the row under its lock (PhrRowLock) and be refused or re-based on it.
 */
final class PhrConcurrentWriteTest extends TestCase
{
    use FakesOpenFda;

    private User $owner;

    private PhrPatient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake(PhrDocument::STORAGE_DISK);
        $this->owner = $this->createUser();
        $this->patient = PhrPatient::query()->create([
            'owner_user_id' => $this->owner->id, 'display_name' => 'Synthetic Patient', 'relationship' => 'self',
        ]);
        PhrPatientUserAccess::query()->create([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'access_level' => PhrPatientUserAccess::LEVEL_OWNER,
            'granted_by_user_id' => $this->owner->id, 'granted_at' => now(),
        ]);
    }

    public function test_the_helper_refuses_a_row_deleted_or_retracted_since_it_was_read(): void
    {
        $deleted = $this->document('Synthetic deleted');
        $retracted = $this->document('Synthetic retracted');
        $alreadyRetracted = $this->document('Synthetic retracted before the read', ['retracted_at' => now()]);
        $live = $this->document('Synthetic live');
        PhrDocument::query()->whereKey($deleted->id)->delete();
        PhrDocument::query()->whereKey($retracted->id)->update(['retracted_at' => now()]);
        PhrDocument::query()->whereKey($live->id)->update(['title' => 'Synthetic live, edited']);

        DB::transaction(function () use ($deleted, $retracted, $alreadyRetracted, $live): void {
            foreach ([$deleted, $retracted] as $stale) {
                try {
                    PhrRowLock::refresh($stale);
                    $this->fail('A row withdrawn since the read must be refused.');
                } catch (ModelNotFoundException) {
                }
            }
            // A row that was already retracted when read is as writable as it was.
            $this->assertSame($alreadyRetracted->id, PhrRowLock::refresh($alreadyRetracted)->id);
            $this->assertSame('Synthetic live, edited', PhrRowLock::refresh($live)->title);
        });
    }

    public function test_the_helper_locks_a_parent_and_refuses_one_deleted_since(): void
    {
        $logId = $this->healthLog('Synthetic parent log');
        $entry = $this->healthLogEntry($logId);
        PhrHealthLog::query()->whereKey($logId)->firstOrFail()->delete();

        $this->expectException(ModelNotFoundException::class);
        DB::transaction(static fn () => PhrRowLock::parent($entry, 'healthLog'));
    }

    public function test_the_helper_refuses_to_run_outside_a_transaction(): void
    {
        $document = $this->document('Synthetic outside a transaction');
        // The test case's own transaction is not one a write would hold its lock in.
        DB::rollBack();
        try {
            $this->expectException(LogicException::class);
            PhrRowLock::refresh($document);
        } finally {
            DB::beginTransaction();
        }
    }

    public function test_a_browser_document_edit_applies_to_the_document_as_it_now_stands(): void
    {
        $document = $this->document('Synthetic original title');
        $this->afterFirstRead(PhrDocument::class, $document->id, static function () use ($document): void {
            PhrDocument::query()->whereKey($document->id)->update(['title' => 'Synthetic agent title']);
        });

        // The person sets the title the form showed. Compared with the stale read it is no
        // change, so it would be dropped; compared with the stored row it is one.
        $this->actingAs($this->owner)->patchJson($this->documentUrl($document), ['title' => 'Synthetic original title'])
            ->assertOk()->assertJsonPath('document.title', 'Synthetic original title');
        $this->assertSame('Synthetic original title', $document->refresh()->title);
    }

    public function test_a_browser_document_edit_does_not_link_a_document_deleted_since_it_was_read(): void
    {
        $document = $this->document('Synthetic addendum');
        $target = $this->document('Synthetic note');
        $this->afterFirstRead(PhrDocument::class, $document->id, static function () use ($document): void {
            PhrDocument::query()->whereKey($document->id)->update(['deleted_at' => now()]);
        });

        $this->actingAs($this->owner)->patchJson($this->documentUrl($document), [
            'relates_to' => ['document_id' => $target->id, 'relation' => 'appends'],
        ])->assertNotFound();
        $this->assertDatabaseMissing('phr_document_relations', ['document_id' => $document->id]);
    }

    public function test_a_browser_document_link_walks_the_chain_only_once_it_holds_the_patient_lock(): void
    {
        // Both documents are read with no link between them, as two requests would read them.
        $first = $this->document('Synthetic note A');
        $second = $this->document('Synthetic note B');
        // Another request linking B to A holds the patient's lock and commits while this one
        // waits for it (#473). Had this request walked the chain before taking the lock, it
        // would have found B unlinked and closed the loop A -> B -> A.
        $linkedBack = false;
        $this->afterFirstRead(PhrPatient::class, $this->patient->id, function () use ($first, $second, &$linkedBack): void {
            $this->relate($second, $first);
            $linkedBack = true;
        }, static fn (): bool => DB::transactionLevel() > 1);

        // (The refusal rolls back the test's stand-in for the other request too: on one
        // SQLite connection it cannot commit apart from this one.)
        $this->actingAs($this->owner)->patchJson($this->documentUrl($first), [
            'relates_to' => ['document_id' => $second->id, 'relation' => 'appends'],
        ])->assertUnprocessable();
        $this->assertTrue($linkedBack, 'The link write took the patient lock inside its transaction.');
        $this->assertDatabaseMissing('phr_document_relations', ['document_id' => $first->id]);
    }

    public function test_a_document_link_from_stale_models_is_refused_once_another_request_linked_back(): void
    {
        $first = $this->document('Synthetic stale A');
        $second = $this->document('Synthetic stale B');
        // B -> A commits as another request after both models were read.
        $this->relate($second, $first);

        try {
            app(PhrDocumentRelations::class)->set($first, ['document_id' => (int) $second->id, 'relation' => 'appends']);
            $this->fail('A link closing a loop must be refused.');
        } catch (UnprocessableEntityHttpException) {
        }
        $this->assertDatabaseMissing('phr_document_relations', ['document_id' => $first->id]);
    }

    public function test_a_browser_document_delete_keeps_the_tombstone_of_a_delete_committed_since(): void
    {
        $document = $this->document('Synthetic deleted twice');
        $this->afterFirstRead(PhrDocument::class, $document->id, function () use ($document): void {
            PhrDocument::query()->whereKey($document->id)->update(['deleted_at' => '2026-01-01 00:00:00']);
        });

        $this->actingAs($this->owner)->deleteJson($this->documentUrl($document))->assertNotFound();
        $this->assertSame('2026-01-01 00:00:00', (string) DB::table('phr_documents')->where('id', $document->id)->value('deleted_at'));
    }

    public function test_a_browser_record_delete_keeps_the_tombstone_of_a_delete_committed_since(): void
    {
        $allergy = PhrAllergy::query()->create([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'substance' => 'Synthetic pollen',
        ]);
        $this->afterFirstRead(PhrAllergy::class, $allergy->id, static function () use ($allergy): void {
            PhrAllergy::query()->whereKey($allergy->id)->update(['deleted_at' => '2026-01-01 00:00:00']);
        });

        $this->actingAs($this->owner)->deleteJson("/api/phr/patients/{$this->patient->id}/allergies/{$allergy->id}")->assertNotFound();
        $this->assertSame('2026-01-01 00:00:00', (string) DB::table('phr_allergies')->where('id', $allergy->id)->value('deleted_at'));
    }

    public function test_a_browser_fill_delete_releases_the_medication_the_fill_is_on_now(): void
    {
        $this->fakeOpenFda(['00020-800-01']);
        $fill = $this->actingAs($this->owner)->postJson("/api/phr/patients/{$this->patient->id}/medication-fills", [
            'ndc' => '58151-0155-77', 'filled_on' => '2026-10-28', 'quantity' => '90', 'quantity_unit' => 'tablet', 'pharmacy_name' => 'Example Pharmacy',
        ])->assertCreated()->json('medication_fill');
        $first = (int) $fill['medication_id'];
        // Another unreviewed entry the linker made, which the fill moves to after the read below.
        $moved = PhrMedication::query()->create([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'name' => 'Synthetic moved-to medication',
            'import_source' => 'phr-fill', 'external_id' => 'fill:synthetic-moved', 'review_status' => PhrReviewStatus::PENDING,
        ]);
        $this->afterFirstRead(PhrMedicationFill::class, (int) $fill['id'], static function () use ($fill, $first, $moved): void {
            PhrMedicationFill::query()->whereKey($fill['id'])->update(['medication_id' => $moved->id]);
            // That request's own link change already withdrew the entry the fill left.
            PhrMedication::query()->whereKey($first)->delete();
        });

        $this->actingAs($this->owner)->deleteJson("/api/phr/patients/{$this->patient->id}/medication-fills/{$fill['id']}")->assertNoContent();
        $this->assertSoftDeleted('phr_medications', ['id' => $moved->id]);
    }

    public function test_a_browser_health_log_edit_applies_to_the_log_as_it_now_stands(): void
    {
        $logId = $this->healthLog('Synthetic original log');
        $this->afterFirstRead(PhrHealthLog::class, $logId, static function () use ($logId): void {
            PhrHealthLog::query()->whereKey($logId)->update(['name' => 'Synthetic renamed log']);
        });

        $this->actingAs($this->owner)->patchJson("/api/phr/patients/{$this->patient->id}/health-logs/{$logId}", ['name' => 'Synthetic original log'])
            ->assertOk()->assertJsonPath('health_log.name', 'Synthetic original log');
        $this->assertSame('Synthetic original log', PhrHealthLog::query()->findOrFail($logId)->name);
    }

    public function test_a_browser_health_log_entry_edit_is_refused_once_its_log_is_deleted(): void
    {
        $logId = $this->healthLog('Synthetic deleted log');
        $entryId = $this->healthLogEntry($logId)->id;
        $this->afterFirstRead(PhrHealthLogEntry::class, $entryId, $this->deleteLog($logId));

        $this->actingAs($this->owner)->patchJson("/api/phr/patients/{$this->patient->id}/health-logs/{$logId}/entries/{$entryId}", ['title' => 'Synthetic late edit'])
            ->assertNotFound();
        $this->assertSame('Synthetic entry', DB::table('phr_health_log_entries')->where('id', $entryId)->value('title'));
    }

    public function test_a_browser_health_log_entry_delete_keeps_the_tombstone_its_logs_delete_set(): void
    {
        $logId = $this->healthLog('Synthetic deleted log');
        $entryId = $this->healthLogEntry($logId)->id;
        Carbon::setTestNow('2026-01-01 00:00:00');
        $deleteLog = $this->deleteLog($logId);
        $this->afterFirstRead(PhrHealthLogEntry::class, $entryId, static function () use ($deleteLog): void {
            $deleteLog();
            // The stale request's own delete runs later.
            Carbon::setTestNow('2026-01-02 00:00:00');
        });

        try {
            $this->actingAs($this->owner)->deleteJson("/api/phr/patients/{$this->patient->id}/health-logs/{$logId}/entries/{$entryId}")
                ->assertNotFound();
        } finally {
            Carbon::setTestNow();
        }
        $this->assertSame('2026-01-01 00:00:00', (string) DB::table('phr_health_log_entries')->where('id', $entryId)->value('deleted_at'));
    }

    public function test_an_import_reopens_the_review_a_person_gave_since_it_read_the_record(): void
    {
        $identity = ['patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'import_source' => 'genai', 'external_id' => 'synthetic-allergy-1'];
        $allergy = PhrAllergy::query()->create([...$identity, 'substance' => 'Synthetic pollen', 'review_status' => PhrReviewStatus::PENDING]);
        $this->afterFirstRead(PhrAllergy::class, $allergy->id, static function () use ($allergy): void {
            // A person confirms what they saw: the content before this import.
            PhrAllergy::query()->whereKey($allergy->id)->update(['review_status' => PhrReviewStatus::CONFIRMED]);
        });

        app(PhrImportModelUpserter::class)->upsert(PhrAllergy::class, [...$identity, 'substance' => 'Synthetic tree pollen'], PhrReviewStatus::PENDING);

        $allergy->refresh();
        $this->assertSame('Synthetic tree pollen', $allergy->substance);
        $this->assertSame(PhrReviewStatus::PENDING, $allergy->review_status, 'the confirmation was of the old content');
    }

    public function test_a_browser_patient_edit_applies_to_the_patient_as_it_now_stands(): void
    {
        $this->afterFirstRead(PhrPatient::class, $this->patient->id, function (): void {
            PhrPatient::query()->whereKey($this->patient->id)->update(['relationship' => 'parent']);
        }, onlyWhen: static fn (): bool => request()->isMethod('PATCH'));

        $this->actingAs($this->owner)->patchJson("/api/phr/patients/{$this->patient->id}", ['display_name' => 'Synthetic Patient', 'relationship' => 'self'])
            ->assertOk()->assertJsonPath('patient.relationship', 'self');
        $this->assertSame('self', $this->patient->refresh()->relationship);
    }

    public function test_a_fhir_import_names_a_result_by_its_panel_as_the_row_now_stands(): void
    {
        $bundle = ['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => [['fullUrl' => 'urn:uuid:na', 'resource' => [
            'resourceType' => 'Observation', 'id' => 'na', 'status' => 'final', 'category' => [['coding' => [['code' => 'laboratory']]]],
            'code' => ['text' => 'Sodium'], 'effectiveDateTime' => '2026-01-01T08:00:00Z', 'valueQuantity' => ['value' => 140, 'unit' => 'mmol/L'],
        ]]]];
        app(PhrFhirImporter::class)->importBundle($bundle, $this->patient, $this->owner->id);
        $lab = PhrLabResult::query()->where('patient_id', $this->patient->id)->sole();
        $this->assertSame('Sodium', $lab->test_name, 'Its own name: the bundle has no panel for it');
        // A person says which panel it was in after the import reads the result. The source, which
        // has renamed the result, still says nothing of a panel.
        $this->afterFirstRead(PhrLabResult::class, $lab->id, static function () use ($lab): void {
            PhrLabResult::query()->whereKey($lab->id)->update(['test_name' => 'BMP']);
        });
        $bundle['entry'][0]['resource']['code']['text'] = 'Sodium, serum';

        app(PhrFhirImporter::class)->importBundle($bundle, $this->patient, $this->owner->id);
        $this->assertSame(['BMP', 'Sodium, serum'], array_values($lab->refresh()->only(['test_name', 'analyte'])));
    }

    public function test_a_source_withdrawing_a_record_adds_to_the_notes_as_they_now_stand_and_restores_no_deleted_one(): void
    {
        $identity = ['patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'import_source' => 'fhir', 'review_status' => PhrReviewStatus::CONFIRMED];
        [$noted, $rejected, $deleted] = array_map(static fn (string $id): PhrAllergy => PhrAllergy::query()->create([...$identity, 'external_id' => 'AllergyIntolerance/'.$id, 'substance' => 'Synthetic pollen']), ['noted', 'rejected', 'deleted']);
        // What a person does to each after the import first reads it.
        $this->afterFirstRead(PhrAllergy::class, $noted->id, static fn () => PhrAllergy::query()->whereKey($noted->id)->update(['notes' => 'A person wrote this.']));
        $this->afterFirstRead(PhrAllergy::class, $rejected->id, static fn () => PhrAllergy::query()->whereKey($rejected->id)->update(['review_status' => PhrReviewStatus::REJECTED]));
        $this->afterFirstRead(PhrAllergy::class, $deleted->id, static fn () => PhrAllergy::query()->whereKey($deleted->id)->update(['deleted_at' => now()]));

        $result = app(PhrFhirImporter::class)->importBundle(['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => array_map(static fn (string $id): array => ['resource' => [
            'resourceType' => 'AllergyIntolerance', 'id' => $id, 'code' => ['text' => 'Synthetic pollen'], 'verificationStatus' => ['coding' => [['code' => 'entered-in-error']]],
        ]], ['noted', 'rejected', 'deleted'])], $this->patient, $this->owner->id);

        $this->assertSame([1, 2], [$result->updated, $result->skipped]);
        $this->assertSame(["The source says this was entered in error.\nA person wrote this.", PhrReviewStatus::PENDING], [$noted->refresh()->notes, $noted->review_status]);
        $this->assertSame([null, PhrReviewStatus::REJECTED], [$rejected->refresh()->notes, $rejected->review_status]);
        $this->assertSame([null, PhrReviewStatus::CONFIRMED], [DB::table('phr_allergies')->where('id', $deleted->id)->value('notes'), DB::table('phr_allergies')->where('id', $deleted->id)->value('review_status')]);
    }

    public function test_an_older_file_undoes_no_withdrawal_made_while_it_is_read(): void
    {
        $allergy = PhrAllergy::query()->create(['patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'import_source' => 'fhir', 'review_status' => PhrReviewStatus::CONFIRMED, 'external_id' => 'AllergyIntolerance/read', 'substance' => 'Synthetic pollen']);
        $this->afterFirstRead(PhrAllergy::class, $allergy->id, static fn () => PhrAllergy::query()->whereKey($allergy->id)->update(['notes' => 'The source says this was entered in error.']));

        $result = app(PhrFhirImporter::class)->importBundle(['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => [['resource' => [
            'resourceType' => 'AllergyIntolerance', 'id' => 'read', 'code' => ['text' => 'Synthetic pollen'], 'criticality' => 'high',
        ]]]], $this->patient, $this->owner->id);

        $this->assertSame([0, 1], [$result->updated, $result->unchanged]);
        $this->assertSame(['The source says this was entered in error.', null], [$allergy->refresh()->notes, $allergy->criticality]);
    }

    public function test_choosing_a_lab_test_reaches_no_result_changed_while_the_others_are_read(): void
    {
        [$first, $second] = array_map(fn (string $value): PhrLabResult => PhrLabResult::query()->create([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'review_status' => PhrReviewStatus::CONFIRMED,
            'analyte' => 'Natrium', 'value' => $value, 'unit' => 'mmol/L', 'result_datetime' => '2026-01-01 08:00:00',
        ]), ['140', '141']);
        $url = "/api/phr/patients/{$this->patient->id}";
        $seen = $this->actingAs($this->owner)->getJson("{$url}/lab-trends/{$first->id}")->assertOk()->json('series');
        $this->afterFirstRead(PhrLabResult::class, $first->id, static function () use ($second): void {
            PhrLabResult::query()->whereKey($second->id)->update(['analyte' => 'Kalium']);
        });

        $this->patchJson("{$url}/lab-results/loinc-code", ['loinc_code' => '2951-2', 'series' => $seen, 'result_ids' => [$first->id, $second->id]])->assertConflict();
        $this->assertSame([null, null], [$first->refresh()->loinc_code, $second->refresh()->loinc_code]);
    }

    public function test_a_second_goal_for_a_measurement_is_refused_once_another_request_set_one(): void
    {
        // Set by another request after this one read the patient and before it holds the patient.
        $this->afterFirstRead(PhrPatient::class, $this->patient->id, fn () => $this->weightGoal());

        $this->actingAs($this->owner)->postJson("/api/phr/patients/{$this->patient->id}/goals", [
            'measure' => 'weight', 'unit' => 'lb', 'direction' => 'under', 'target_high' => 150, 'set_on' => now()->toDateString(),
        ])->assertUnprocessable()->assertJsonValidationErrorFor('measure');

        $this->assertSame(['160.000000'], PhrGoal::query()->pluck('target_high')->all());
    }

    public function test_a_goal_edit_applies_to_the_goal_as_it_now_stands_and_not_to_a_deleted_one(): void
    {
        $goal = $this->weightGoal();
        $this->afterFirstRead(PhrGoal::class, $goal->id, static function () use ($goal): void {
            PhrGoal::query()->whereKey($goal->id)->update(['set_on' => now()->toDateString()]);
        });
        // Before the day the goal was read with, but not before the day it has now.
        $this->actingAs($this->owner)->patchJson($this->goalUrl($goal), ['status' => 'finished', 'finished_on' => now()->subDays(5)->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrorFor('finished_on');
        $this->assertSame(PhrGoal::ACTIVE, $goal->refresh()->status);

        $deleted = $this->weightGoal();
        $this->afterFirstRead(PhrGoal::class, $deleted->id, static fn () => PhrGoal::query()->whereKey($deleted->id)->delete());
        $this->actingAs($this->owner)->patchJson($this->goalUrl($deleted), ['plan' => [['text' => 'Synthetic walk']]])->assertNotFound();
        $this->assertSame(0, DB::table('phr_goal_plan_items')->count());
    }

    public function test_a_goal_plan_does_not_name_a_medication_deleted_since_it_was_read(): void
    {
        $goal = $this->weightGoal();
        $medication = PhrMedication::query()->create(['patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'name' => 'Synthetic Statin', 'status' => 'active']);
        $this->afterFirstRead(PhrMedication::class, $medication->id, static fn () => PhrMedication::query()->whereKey($medication->id)->update(['deleted_at' => now()]));

        $this->actingAs($this->owner)->patchJson($this->goalUrl($goal), ['plan' => [['medication_id' => $medication->id]]])->assertNotFound();
        $this->assertSame(0, DB::table('phr_goal_plan_items')->count());
    }

    public function test_a_goal_plan_does_not_name_a_medication_rejected_since_it_was_read_and_keeps_the_plan_it_had(): void
    {
        $goal = $this->weightGoal();
        $this->actingAs($this->owner)->patchJson($this->goalUrl($goal), ['plan' => [['text' => 'Synthetic walk']]])->assertOk();
        $medication = PhrMedication::query()->create(['patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'name' => 'Synthetic Statin', 'status' => 'active']);
        $this->afterFirstRead(PhrMedication::class, $medication->id, static fn () => PhrMedication::query()->whereKey($medication->id)->update(['review_status' => PhrReviewStatus::REJECTED]));

        $this->actingAs($this->owner)->patchJson($this->goalUrl($goal), ['plan' => [['medication_id' => $medication->id]]])->assertUnprocessable()->assertJsonValidationErrors('plan');
        $this->assertSame(['Synthetic walk'], DB::table('phr_goal_plan_items')->pluck('body')->all());
    }

    private function weightGoal(): PhrGoal
    {
        return PhrGoal::query()->create([
            'patient_id' => $this->patient->id, 'created_by_user_id' => $this->owner->id, 'measure' => PhrGoal::WEIGHT, 'name' => 'Weight', 'unit' => 'lb',
            'direction' => PhrGoal::UNDER, 'target_high' => 160, 'set_on' => now()->subDays(10)->toDateString(), 'status' => PhrGoal::ACTIVE,
        ]);
    }

    private function goalUrl(PhrGoal $goal): string
    {
        return "/api/phr/patients/{$this->patient->id}/goals/{$goal->id}";
    }

    /**
     * Commit `$change`, as another request, right after the request under test first reads
     * the row: what it then writes is decided from a model that is already stale.
     *
     * @param  class-string<Model>  $class
     * @param  (Closure(): bool)|null  $onlyWhen  narrows which read counts as the request's
     */
    private function afterFirstRead(string $class, int $id, Closure $change, ?Closure $onlyWhen = null): void
    {
        $done = false;
        $class::retrieved(static function (Model $model) use (&$done, $id, $change, $onlyWhen): void {
            if ($done || (int) $model->getKey() !== $id || ($onlyWhen !== null && ! $onlyWhen())) {
                return;
            }
            $done = true;
            $change();
        });
    }

    /** Another request's delete of the log, which deletes its entries with it. */
    private function deleteLog(int $logId): Closure
    {
        return static function () use ($logId): void {
            app(PhrHealthLogService::class)->deleteLog(PhrHealthLog::query()->findOrFail($logId));
        };
    }

    /** @param array<string, mixed> $attributes */
    private function document(string $title, array $attributes = []): PhrDocument
    {
        return PhrDocument::query()->create([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'uploaded_by_user_id' => $this->owner->id,
            'title' => $title, 'document_type' => 'other', 'storage_disk' => PhrDocument::STORAGE_DISK, 'byte_size' => 0,
            'source' => 'manual_upload', ...$attributes,
        ]);
    }

    /** A link stored as another request (or an older release) left it, unchecked. */
    private function relate(PhrDocument $document, PhrDocument $target): void
    {
        DB::table('phr_document_relations')->insert([
            'patient_id' => $this->patient->id, 'document_id' => $document->id, 'related_document_id' => $target->id,
            'relation' => 'appends', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function documentUrl(PhrDocument $document): string
    {
        return "/api/phr/patients/{$this->patient->id}/documents/{$document->id}";
    }

    private function healthLog(string $name): int
    {
        return (int) $this->actingAs($this->owner)->postJson("/api/phr/patients/{$this->patient->id}/health-logs", ['name' => $name, 'kind' => 'custom'])
            ->assertCreated()->json('health_log.id');
    }

    private function healthLogEntry(int $logId): PhrHealthLogEntry
    {
        $id = (int) $this->actingAs($this->owner)->postJson("/api/phr/patients/{$this->patient->id}/health-logs/{$logId}/entries", [
            'occurred_at' => '2026-07-13 14:00:00', 'title' => 'Synthetic entry',
        ])->assertCreated()->json('entry.id');

        return PhrHealthLogEntry::query()->findOrFail($id);
    }
}
