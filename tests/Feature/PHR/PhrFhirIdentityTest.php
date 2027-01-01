<?php

namespace Tests\Feature\PHR;

use App\Models\PhrDocument;
use App\Models\PhrLabResult;
use App\Models\PhrMedication;
use App\Models\PhrOfficeVisit;
use App\Models\PhrPatient;
use App\Services\PHR\Import\Ehi\Mapping\EhiSourceIdBridge;
use App\Services\PHR\Import\PhrFhirImporter;
use App\Services\PHR\Import\PhrImportResult;
use App\Support\PHR\PhrReviewStatus;
use App\Support\PHR\PhrSourceWithdrawal;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PhrFhirIdentityTest extends TestCase
{
    private PhrPatient $patient;

    private const array LAB = [
        'resourceType' => 'Observation', 'id' => '123', 'status' => 'final',
        'category' => [['coding' => [['code' => 'laboratory']]]],
        'code' => ['text' => 'Synthetic sodium'], 'effectiveDateTime' => '2026-01-01T08:00:00Z', 'valueInteger' => 140,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->patient = PhrPatient::query()->create(['owner_user_id' => $this->createUser()->id, 'display_name' => 'Synthetic Patient', 'relationship' => 'self']);
    }

    /** @param list<array<string,mixed>> $resources */
    private function read(array $resources, ?int $day = null, string $server = 'first'): PhrImportResult
    {
        $entries = [];
        foreach ($resources as $resource) {
            if ($day !== null) {
                $resource['meta']['lastUpdated'] = "2026-01-0{$day}T08:00:00Z";
            }
            $entries[] = ['fullUrl' => "https://{$server}.example/{$resource['resourceType']}/{$resource['id']}", 'resource' => $resource];
        }

        return app(PhrFhirImporter::class)->importBundle(['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => $entries], $this->patient, $this->patient->owner_user_id);
    }

    public function test_a_shared_local_id_keeps_distinct_tests_and_each_can_move_or_be_corrected(): void
    {
        $other = [...self::LAB, 'code' => ['text' => 'Synthetic glucose'], 'valueInteger' => 92];
        $next = [...self::LAB, 'effectiveDateTime' => '2026-01-02T08:00:00Z'];
        $this->read([self::LAB]);
        $first = PhrLabResult::query()->sole();
        $first->update(['review_status' => PhrReviewStatus::CONFIRMED]);
        $this->assertSame(1, $this->read([$other], server: 'second')->created);
        $this->assertSame(1, $this->read([$next], server: 'third')->created);
        foreach ([self::LAB, $other, $next] as $resource) {
            $this->assertSame(1, $this->read([$resource], server: 'moved')->unchanged);
        }
        $this->assertSame(1, $this->read([[...$other, 'valueInteger' => 93]], server: 'second')->updated);
        $glucose = PhrLabResult::query()->where('analyte', 'Synthetic glucose')->sole();
        $this->assertSame('93', $glucose->value);
        $this->assertSame(1, $this->read([['resourceType' => 'Observation', 'id' => '123', 'status' => 'cancelled']])->skipped);
        $this->assertSame(1, $this->read([[...$other, 'status' => 'cancelled']])->updated);
        $this->assertSame('cancelled', $glucose->refresh()->result_status);
        $this->assertSame(['Observation/123', PhrReviewStatus::CONFIRMED, null], [$first->refresh()->external_id, $first->review_status, $first->notes]);
        $this->assertSame(3, PhrLabResult::query()->count());
    }

    public function test_a_legacy_row_is_reused_only_for_the_same_test_and_time(): void
    {
        $this->read([self::LAB]);
        $legacy = PhrLabResult::query()->sole();
        PhrLabResult::query()->whereKey($legacy->id)->update(['fhir_identity' => null]);
        $this->assertSame(1, $this->read([[...self::LAB, 'code' => ['text' => 'Synthetic chloride']]], server: 'other')->created);
        $this->assertSame(1, $this->read([self::LAB], server: 'moved')->unchanged);
        $this->assertNotNull($legacy->refresh()->getAttribute('fhir_identity'));
        $this->assertSame(1, $this->read([[...self::LAB, 'effectiveDateTime' => '2026-01-01T18:00:00Z']], server: 'other')->created);
        $this->assertSame(3, PhrLabResult::query()->count());
    }

    public function test_an_addendum_is_linked_to_the_correct_sibling_document(): void
    {
        $note = ['resourceType' => 'DocumentReference', 'id' => 'note', 'type' => ['text' => 'Progress Note'], 'status' => 'current', 'description' => 'Synthetic first note', 'content' => [['attachment' => ['title' => 'note.txt']]]];
        $this->read([$note]);
        $addendum = [...$note, 'id' => 'addendum', 'description' => 'Synthetic addendum', 'relatesTo' => [['code' => 'appends', 'target' => ['reference' => 'DocumentReference/note']]]];
        $this->read([$addendum, [...$note, 'description' => 'Synthetic second note']], server: 'second');
        $target = PhrDocument::query()->where('title', 'Synthetic second note')->sole();
        $addendum = PhrDocument::query()->where('title', 'Synthetic addendum')->sole();
        $this->assertSame($target->id, $addendum->relatesTo?->related_document_id);
        $this->assertSame(3, PhrDocument::query()->count());
    }

    public function test_a_source_identifier_disambiguates_two_otherwise_identical_records(): void
    {
        foreach (['first', 'second', 'first'] as $identifier) {
            $this->read([[...self::LAB, 'identifier' => [['system' => 'https://synthetic.example', 'value' => $identifier]]]]);
        }
        $this->assertSame(2, PhrLabResult::query()->count());
    }

    /** @return array<string, array{array<string,mixed>,string}> */
    public static function reasons(): array
    {
        return [
            'mistake' => [['status' => 'entered-in-error'], PhrSourceWithdrawal::REQUEST_ERROR],
            'prohibition' => [['doNotPerform' => true], PhrSourceWithdrawal::REQUEST_PROHIBITED],
        ];
    }

    /** @param array<string,mixed> $change */
    #[DataProvider('reasons')]
    public function test_withdrawing_a_paired_request_flags_only_its_contribution(array $change, string $reason): void
    {
        $statement = ['resourceType' => 'MedicationStatement', 'id' => 'ms', 'status' => 'active', 'basedOn' => [['reference' => 'MedicationRequest/mr']], 'medicationCodeableConcept' => ['text' => 'Synthetic home medication']];
        $request = ['resourceType' => 'MedicationRequest', 'id' => 'mr', 'status' => 'active', 'intent' => 'order', 'requester' => ['display' => 'Synthetic prescriber'], 'medicationCodeableConcept' => ['text' => 'Synthetic product']];
        $this->read([$statement, $request]);
        $medication = PhrMedication::query()->sole();
        $medication->update(['review_status' => PhrReviewStatus::CONFIRMED]);
        $this->assertSame(1, $this->read([[...$request, ...$change, 'category' => [['coding' => [['code' => 'inpatient']]]]]])->skipped);
        $this->assertSame(1, $this->read([[...$request, ...$change]], 3)->updated);
        $this->assertSame([PhrReviewStatus::PENDING, 'Synthetic prescriber', 'active'], [$medication->refresh()->review_status, $medication->prescriber_name, $medication->status]);
        $this->assertSame([$reason], array_column($medication->review_flags ?? [], 'code'));
        $medication->update(['review_status' => PhrReviewStatus::CONFIRMED]);
        $this->assertSame(1, $this->read([[...$request, ...$change]], 5)->unchanged);
        $this->assertSame(1, $this->read([$statement], 6)->unchanged);
        $this->assertSame(1, $this->read([$statement, $request], 4)->unchanged);
        $this->assertSame(PhrReviewStatus::CONFIRMED, $medication->refresh()->review_status);
        $this->assertStringContainsString('paired medication request', $medication->review_flags[0]['message']);
        $this->assertStringContainsString('2026-01-05', $medication->review_flags[0]['message']);
        $this->assertSame(1, $this->read([$statement, $request], 6)->updated);
        $this->assertNull($medication->refresh()->review_flags);
    }

    public function test_a_request_with_only_its_shared_id_does_not_withdraw_both_pairs(): void
    {
        $request = ['resourceType' => 'MedicationRequest', 'id' => 'shared', 'status' => 'active', 'intent' => 'order'];
        $statement = ['resourceType' => 'MedicationStatement', 'status' => 'active', 'basedOn' => [['reference' => 'MedicationRequest/shared']]];
        foreach (['first', 'second'] as $id) {
            $concept = ['text' => 'Synthetic '.$id];
            $this->read([[...$statement, 'id' => $id, 'medicationCodeableConcept' => $concept], [...$request, 'medicationCodeableConcept' => $concept]], server: $id);
        }
        $withdrawal = [...$request, 'status' => 'entered-in-error'];
        $this->assertSame(1, $this->read([$withdrawal])->skipped);
        $this->assertSame(1, $this->read([[...$withdrawal, 'medicationCodeableConcept' => ['text' => 'Synthetic second']]])->updated);
        $this->assertSame('MedicationStatement/second', PhrMedication::query()->whereNotNull('review_flags')->sole()->external_id);
    }

    public function test_a_visit_withdrawn_after_the_initial_read_stays_withdrawn(): void
    {
        $visit = ['resourceType' => 'Encounter', 'id' => 'visit', 'status' => 'finished', 'period' => ['start' => '2026-01-01T08:00:00Z']];
        $this->read([$visit]);
        $changed = false;
        PhrOfficeVisit::retrieved(static function (PhrOfficeVisit $visit) use (&$changed): void {
            if (! $changed) {
                $changed = true;
                PhrOfficeVisit::query()->whereKey($visit->id)->update(['encounter_state' => 'entered-in-error', 'fhir_withdrawn_at' => '2026-01-05 08:00:00']);
            }
        });

        $this->assertSame(1, $this->read([$visit], 4)->unchanged);
        $this->assertSame('entered-in-error', PhrOfficeVisit::query()->sole()->encounter_state);
    }

    public function test_an_older_file_cannot_replace_newer_facts_or_withdraw_a_newer_correction(): void
    {
        $lab = [...self::LAB, 'valueInteger' => 145];
        $visit = ['resourceType' => 'Encounter', 'id' => 'stay', 'status' => 'finished', 'period' => ['start' => '2026-01-01T08:00:00Z']];
        $note = ['resourceType' => 'DocumentReference', 'id' => 'note', 'status' => 'current', 'docStatus' => 'final', 'description' => 'Synthetic summary', 'content' => [['attachment' => ['title' => 'summary.txt']]]];
        $this->read([self::LAB, $visit, $note], 1);
        $this->read([[...self::LAB, 'status' => 'cancelled']], 3);
        $this->read([$lab, $visit, $note], 5);
        foreach ([PhrLabResult::class, PhrDocument::class, PhrOfficeVisit::class] as $model) {
            $model::query()->update(['review_status' => PhrReviewStatus::CONFIRMED]);
        }
        $result = $this->read([self::LAB, [...$visit, 'status' => 'planned'], [...$note, 'docStatus' => 'preliminary']], 4);
        $this->assertSame([0, 3], [$result->updated, $result->unchanged]);
        $this->assertSame('145', PhrLabResult::query()->sole()->value);

        $stale = $this->read(array_map(static fn (array $resource): array => [...$resource, 'status' => 'entered-in-error'], [$lab, $visit, $note]), 4);
        $this->assertSame([0, 3], [$stale->updated, $stale->unchanged]);
        $this->assertSame('finished', PhrOfficeVisit::query()->sole()->encounter_state);
        $this->assertSame('final', PhrDocument::query()->sole()->doc_status);
        $this->assertNull(PhrLabResult::query()->sole()->notes);
        foreach ([PhrLabResult::class, PhrDocument::class, PhrOfficeVisit::class] as $model) {
            $this->assertSame(PhrReviewStatus::CONFIRMED, $model::query()->sole()->review_status);
        }
        $this->assertSame(1, $this->read([[...$lab, 'status' => 'cancelled']], 6)->updated);
    }

    public function test_a_paired_request_uses_its_own_source_time_for_withdrawals(): void
    {
        $statement = ['resourceType' => 'MedicationStatement', 'id' => 'ms', 'status' => 'active', 'basedOn' => [['reference' => 'MedicationRequest/mr']], 'medicationCodeableConcept' => ['text' => 'Synthetic drug'], 'meta' => ['lastUpdated' => '2026-01-09T08:00:00Z']];
        $request = ['resourceType' => 'MedicationRequest', 'id' => 'mr', 'status' => 'active', 'intent' => 'order', 'medicationCodeableConcept' => ['text' => 'Synthetic drug'], 'meta' => ['lastUpdated' => '2026-01-05T08:00:00Z']];
        $this->read([$statement, $request]);
        $older = [...$request, 'meta' => ['lastUpdated' => '2026-01-04T08:00:00Z'], 'requester' => ['display' => 'Synthetic old prescriber']];
        $this->assertSame(1, $this->read([$statement, $older])->unchanged);
        $this->assertNull(PhrMedication::query()->sole()->prescriber_name);
        $withdrawal = [...$request, 'doNotPerform' => true];
        $this->assertSame(1, $this->read([$withdrawal], 4)->unchanged);
        $this->assertNull(PhrMedication::query()->sole()->review_flags);
        $this->assertSame(1, $this->read([$withdrawal], 6)->updated);
        $this->assertSame(PhrSourceWithdrawal::REQUEST_PROHIBITED, PhrMedication::query()->sole()->review_flags[0]['code']);
    }

    public function test_a_newer_assessment_can_arrive_with_an_older_encounter(): void
    {
        $visit = ['resourceType' => 'Encounter', 'id' => 'visit', 'identifier' => [['value' => 'synthetic-visit']], 'status' => 'finished', 'period' => ['start' => '2026-01-01T08:00:00Z']];
        $impression = ['resourceType' => 'ClinicalImpression', 'id' => 'assessment', 'status' => 'completed', 'encounter' => ['reference' => 'Encounter/visit'], 'summary' => 'Synthetic original'];
        $this->read([$visit, $impression], 5);
        $stored = PhrOfficeVisit::query()->sole();
        $stored->update(['review_status' => PhrReviewStatus::CONFIRMED]);
        $old = [...$visit, 'meta' => ['lastUpdated' => '2026-01-04T08:00:00Z'], 'status' => 'planned'];
        $correction = [...$impression, 'meta' => ['lastUpdated' => '2026-01-06T08:00:00Z'], 'summary' => 'Synthetic corrected'];

        $this->assertSame(1, $this->read([$old, $correction])->updated);
        $this->assertSame(['finished', 'Synthetic corrected', PhrReviewStatus::PENDING], [$stored->refresh()->encounter_state, $stored->assessment, $stored->review_status]);
        $this->assertSame(['synthetic-visit'], EhiSourceIdBridge::fhirEncounterIdentifiers('fhir', $stored->raw_text));
        $stored->update(['review_status' => PhrReviewStatus::CONFIRMED]);
        $this->assertSame(1, $this->read([$old, $correction])->unchanged);
        $this->assertSame(1, $this->read([$visit, $impression], 5)->unchanged);
        $this->assertSame(['Synthetic corrected', PhrReviewStatus::CONFIRMED], [$stored->refresh()->assessment, $stored->review_status]);
    }

    public function test_a_stale_sibling_remains_the_target_of_a_new_addendum_without_replaying_its_own_links(): void
    {
        $note = ['resourceType' => 'DocumentReference', 'id' => 'note', 'status' => 'current', 'docStatus' => 'final', 'description' => 'Synthetic first', 'content' => [['attachment' => ['title' => 'note.txt']]]];
        $other = [...$note, 'description' => 'Synthetic second'];
        $this->read([$note], 1);
        $this->read([$other], 5, 'second');
        $second = PhrDocument::query()->where('title', 'Synthetic second')->sole();
        $second->update(['review_status' => PhrReviewStatus::CONFIRMED]);
        $addendum = [...$note, 'id' => 'addendum', 'description' => 'Synthetic addendum', 'relatesTo' => [['code' => 'appends', 'target' => ['reference' => 'DocumentReference/note']]]];
        $stale = [...$other, 'docStatus' => 'preliminary', 'relatesTo' => [['code' => 'appends', 'target' => ['reference' => 'DocumentReference/absent']]]];
        $this->read([$addendum, $stale], 4, 'second');

        $linked = PhrDocument::query()->where('title', 'Synthetic addendum')->sole();
        $this->assertSame($second->id, $linked->relatesTo?->related_document_id);
        $this->assertSame(['final', PhrReviewStatus::CONFIRMED, null], [$second->refresh()->doc_status, $second->review_status, $second->relatesTo]);
        $this->assertSame(1, $this->read([[...$other, 'status' => 'entered-in-error']], 4, 'second')->unchanged);
    }

    public function test_a_withdrawn_folded_assessment_disappears_without_withdrawing_the_visit_or_another_assessment(): void
    {
        $visit = ['resourceType' => 'Encounter', 'id' => 'visit', 'status' => 'finished', 'period' => ['start' => '2026-01-01T08:00:00Z']];
        $impression = ['resourceType' => 'ClinicalImpression', 'id' => 'assessment', 'status' => 'completed', 'encounter' => ['reference' => 'Encounter/visit'], 'summary' => 'Synthetic incorrect'];
        $other = [...$impression, 'id' => 'other', 'summary' => 'Synthetic valid'];
        $this->read([$visit, $impression, $other], 3);
        $stored = PhrOfficeVisit::query()->sole();
        $stored->update(['review_status' => PhrReviewStatus::CONFIRMED]);

        $this->read([$visit, [...$impression, 'status' => 'entered-in-error']], 5);
        $this->assertSame(['finished', 'Synthetic valid', PhrReviewStatus::PENDING], [$stored->refresh()->encounter_state, $stored->assessment, $stored->review_status]);
        $this->read([$visit, $impression, $other], 4);
        $this->assertSame('Synthetic valid', $stored->refresh()->assessment);
        $this->read([$visit, [...$impression, 'summary' => 'Synthetic corrected']], 6);
        $this->assertSame("Synthetic corrected\n\nSynthetic valid", $stored->refresh()->assessment);
    }

    public function test_a_withdrawal_arriving_without_its_encounter_still_removes_the_matching_folded_assessment(): void
    {
        $visit = ['resourceType' => 'Encounter', 'id' => 'visit', 'status' => 'finished', 'period' => ['start' => '2026-01-01T08:00:00Z']];
        $impression = ['resourceType' => 'ClinicalImpression', 'id' => 'assessment', 'status' => 'completed', 'encounter' => ['reference' => 'Encounter/visit'], 'summary' => 'Synthetic incorrect', 'description' => 'Synthetic complaint'];
        $this->read([$visit, $impression], 3);
        $stored = PhrOfficeVisit::query()->sole();
        $this->read([[...$impression, 'status' => 'entered-in-error']], 5);
        $this->assertSame(['finished', null, null], [$stored->refresh()->encounter_state, $stored->assessment, $stored->chief_complaint]);
        $this->read([$impression], 4);
        $this->assertNull($stored->refresh()->assessment);
        $this->read([[...$impression, 'summary' => 'Synthetic corrected']], 6);
        $this->assertSame('Synthetic corrected', PhrOfficeVisit::query()->sole()->assessment);
    }

    public function test_an_older_visit_still_receives_the_new_records_that_reference_it(): void
    {
        $visit = ['resourceType' => 'Encounter', 'id' => 'visit', 'status' => 'finished', 'period' => ['start' => '2026-01-01T08:00:00Z']];
        $this->read([$visit], 5);
        $this->read([[...$visit, 'status' => 'planned'], [...self::LAB, 'encounter' => ['reference' => 'Encounter/visit']]], 4);
        $stored = PhrOfficeVisit::query()->sole();
        $this->assertSame('finished', $stored->encounter_state);
        $this->assertDatabaseHas('phr_office_visit_lab_results', ['office_visit_id' => $stored->id, 'lab_result_id' => PhrLabResult::query()->sole()->id]);
    }

    public function test_a_folded_assessment_without_an_id_keeps_its_full_url_identity(): void
    {
        $visit = ['resourceType' => 'Encounter', 'id' => 'visit', 'status' => 'finished', 'period' => ['start' => '2026-01-01T08:00:00Z']];
        foreach ([3 => 'Synthetic earlier', 5 => 'Synthetic corrected'] as $day => $summary) {
            $impression = ['resourceType' => 'ClinicalImpression', 'status' => 'completed', 'encounter' => ['reference' => 'Encounter/visit'], 'summary' => $summary, 'meta' => ['lastUpdated' => "2026-01-0{$day}T08:00:00Z"]];
            app(PhrFhirImporter::class)->importBundle(['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => [
                ['resource' => $visit], ['fullUrl' => 'urn:uuid:synthetic-impression', 'resource' => $impression],
            ]], $this->patient, $this->patient->owner_user_id);
        }

        $this->assertSame('Synthetic corrected', PhrOfficeVisit::query()->sole()->assessment);
    }

    public function test_latest_known_withdrawal_survives_an_older_or_undated_file_without_another_review(): void
    {
        $resources = [
            self::LAB,
            ['resourceType' => 'MedicationRequest', 'id' => 'rx', 'status' => 'active', 'intent' => 'order', 'medicationCodeableConcept' => ['text' => 'Synthetic drug']],
            ['resourceType' => 'DocumentReference', 'id' => 'note', 'status' => 'current', 'docStatus' => 'final', 'description' => 'Synthetic note', 'content' => [['attachment' => ['title' => 'Synthetic note']]]],
            ['resourceType' => 'ClinicalImpression', 'id' => 'assessment', 'status' => 'completed', 'date' => '2026-01-01', 'summary' => 'Synthetic assessment'],
            ['resourceType' => 'Encounter', 'id' => 'visit', 'status' => 'finished', 'period' => ['start' => '2026-01-01T08:00:00Z']],
        ];
        $withdrawals = array_map(static fn (array $resource): array => [...$resource, 'status' => 'entered-in-error'], $resources);
        $this->read($resources);
        $this->read($withdrawals);
        foreach ([PhrLabResult::class, PhrMedication::class, PhrOfficeVisit::class, PhrDocument::class] as $model) {
            $model::query()->update(['review_status' => PhrReviewStatus::CONFIRMED]);
        }
        foreach ([3, 5, 4, null] as $day) {
            $this->assertSame(0, $this->read($withdrawals, $day)->updated);
        }
        foreach ([4, 5, null] as $day) {
            $this->assertSame(0, $this->read($resources, $day)->updated);
        }
        $document = PhrDocument::query()->sole();
        $this->assertSame(['entered-in-error', PhrReviewStatus::CONFIRMED, '2026-01-05 08:00:00'], [$document->doc_status, $document->review_status, $document->getAttribute('fhir_withdrawn_at')]);
        $this->assertSame(2, PhrOfficeVisit::query()->where(['encounter_state' => 'entered-in-error', 'review_status' => PhrReviewStatus::CONFIRMED, 'fhir_withdrawn_at' => '2026-01-05 08:00:00'])->count());
        $lab = PhrLabResult::query()->sole();
        $drug = PhrMedication::query()->sole();
        $this->assertSame([PhrReviewStatus::CONFIRMED, PhrReviewStatus::CONFIRMED], [$lab->review_status, $drug->review_status]);
        $this->assertStringContainsString('2026-01-05', (string) $lab->notes);
        $this->assertStringContainsString('2026-01-05', $drug->review_flags[0]['message']);
        $this->read($resources, 6);
        $this->assertSame('final', $document->refresh()->doc_status);
        $this->assertNull($document->getAttribute('fhir_withdrawn_at'));
        $this->assertSame(0, PhrOfficeVisit::query()->where('encounter_state', 'entered-in-error')->orWhereNotNull('fhir_withdrawn_at')->count());
        $this->assertNull($lab->refresh()->notes);
        $this->assertNull($drug->refresh()->review_flags);
    }
}
