<?php

namespace Tests\Feature\PHR;

use App\Models\PhrDocument;
use App\Models\PhrEpisode;
use App\Models\PhrLabResult;
use App\Models\PhrMedication;
use App\Models\PhrMedicationTransition;
use App\Models\PhrOfficeVisit;
use App\Models\PhrPatient;
use App\Models\PhrPatientUserAccess;
use App\Models\PhrPatientVital;
use App\Models\PhrProcedure;
use App\Models\User;
use App\Services\Mcp\AgentMcpToolsets;
use App\Services\PHR\Encounters\PhrEncounterLinks;
use App\Services\PHR\Encounters\PhrEpisodeLinks;
use App\Support\AgentApi\AgentApiResponseSchemaCatalog;
use App\Support\AgentApi\AgentApiScopes;
use App\Support\PHR\PhrReviewStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use Smalot\PdfParser\Parser;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\ConfiguresPassportKeys;
use Tests\TestCase;

/**
 * A stay's summary for a primary care doctor (#493): one build read by the visit page, its PDF
 * and the agent's office_visits.summary. Every value is a synthetic stay of Pat Example at
 * Example General Hospital; no real data.
 */
final class PhrStaySummaryTest extends TestCase
{
    use ConfiguresPassportKeys;
    use RefreshDatabase;

    private User $owner;

    private PhrPatient $patient;

    private string $session;

    private int $nextId = 10;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePassportKeys();
        $this->travelTo('2026-03-20 12:00:00');
        [$this->owner, $this->patient] = $this->patientWithOwner('Pat Example');
    }

    public function test_a_stay_with_every_section_is_summarized_with_its_pending_records_labelled(): void
    {
        $fixture = $this->fullStay();
        $this->actingAs($this->owner);

        $summary = $this->getJson($this->url($fixture['stay']))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->json('summary');

        $this->assertSame('Hospital stay summary', $summary['title']);
        $this->assertSame(['id' => $this->patient->id, 'name' => 'Pat Q. Example', 'birth_date' => '2000-01-01'], $summary['patient']);
        $this->assertSame(['from' => '2026-03-02', 'to' => '2026-03-06', 'open' => false], $summary['window']);
        $stay = $summary['stay'];
        $this->assertSame('2026-03-02 08:00:00', $stay['started_at']);
        $this->assertSame('2026-03-06 11:00:00', $stay['ended_at']);
        $this->assertSame('Example General Hospital', $stay['facility_name']);
        $this->assertSame('IMP', $stay['encounter_class']);
        $this->assertSame('Inpatient encounter', $stay['encounter_class_label']);
        $this->assertSame('From accident/emergency department', $stay['admitted_from']);
        $this->assertSame('Home', $stay['discharged_to']);
        $this->assertSame([
            ['code' => 'J18.9', 'name' => 'Synthetic pneumonia', 'primary' => true],
            ['code' => 'E11.9', 'name' => 'Synthetic type 2 diabetes', 'primary' => false],
        ], $stay['diagnoses']);

        $this->assertSame(['Alex Attending, MD', 'Sam Nurse, RN'], array_column($summary['care_team']['items'], 'name'));
        $this->assertSame(['Attending', 'Charge nurse'], array_column($summary['care_team']['items'], 'role'));

        // The episode's encounters, earliest first, this stay among them; a rejected one is left out.
        $this->assertSame([$fixture['ed']->id, $fixture['stay']->id, $fixture['follow_up']->id], array_column($summary['encounters']['items'], 'id'));
        $this->assertSame([false, true, false], array_column($summary['encounters']['items'], 'is_this_visit'));
        $this->assertSame(PhrReviewStatus::PENDING, $summary['encounters']['items'][2]['review_status']);
        $this->assertSame(['Synthetic pneumonia admission'], array_column($summary['episodes']['items'], 'title'));

        // Each home medication with its admission and discharge steps, then the new order.
        $changes = $summary['medication_changes']['items'];
        $this->assertSame(['home', 'home', 'new'], array_column($changes, 'kind'));
        $this->assertSame(['lisinopril 10 mg oral tablet', 'metformin 500 mg oral tablet', 'ceftriaxone 1 g IV every 24 hours'], array_map(static fn (array $change): string => $change['medication']['name'], $changes));
        $steps = static fn (array $change): array => array_map(static fn (array $step): string => $step['phase'].':'.$step['action'], $change['steps']);
        $this->assertSame(['admission:held', 'discharge:continued'], $steps($changes[0]));
        $this->assertSame(['admission:changed'], $steps($changes[1]));
        $this->assertSame('insulin lispro sliding scale', $changes[1]['steps'][0]['order_medication']['name']);
        $this->assertSame('Held for acute kidney injury', $changes[0]['steps'][0]['note']);
        $this->assertSame('10 mg · oral · once daily', $changes[0]['medication']['regimen']);
        $this->assertSame(PhrReviewStatus::PENDING, $changes[2]['steps'][0]['review_status']);

        // Labs: the attached one and the one dated inside the stay that no visit holds, by date.
        $labs = $summary['lab_results'];
        $this->assertSame(2, $labs['total']);
        $this->assertSame([$fixture['lab_dated']->id, $fixture['lab_attached']->id], array_column($labs['items'], 'id'));
        $this->assertSame([false, true], array_column($labs['items'], 'attached'));
        $this->assertSame([PhrReviewStatus::PENDING, PhrReviewStatus::CONFIRMED], array_column($labs['items'], 'review_status'));
        $this->assertSame(['Creatinine', 'Synthetic basic metabolic panel', '1.8', 'mg/dL', 'H', '0.6 - 1.2 mg/dL'], [
            $labs['items'][1]['name'], $labs['items'][1]['panel'], $labs['items'][1]['value'], $labs['items'][1]['unit'], $labs['items'][1]['abnormal_flag'], $labs['items'][1]['reference_range'],
        ]);
        $this->assertSame([$fixture['vital']->id], array_column($summary['vitals']['items'], 'id'));
        $this->assertSame([$fixture['procedure']->id], array_column($summary['procedures']['items'], 'id'));
        $this->assertFalse($summary['procedures']['items'][0]['attached']);

        $this->assertSame([['Synthetic discharge summary', 'Discharge summary', PhrReviewStatus::CONFIRMED]], array_map(
            static fn (array $note): array => [$note['title'], $note['document_type_label'], $note['review_status']],
            $summary['clinical_notes']['items'],
        ));
        $this->assertSame([['Synthetic chest x-ray report', PhrReviewStatus::PENDING]], array_map(
            static fn (array $document): array => [$document['title'], $document['review_status']],
            $summary['documents']['items'],
        ));

        // The follow-up visit, the new order's transition, the dated lab and the x-ray report.
        $this->assertSame(4, $summary['pending_review_count']);
    }

    public function test_a_visit_with_nothing_attached_has_empty_sections(): void
    {
        $visit = $this->visit([
            'visit_date' => '2026-03-10', 'visit_type' => 'Synthetic clinic visit', 'encounter_class' => 'AMB',
            'review_status' => PhrReviewStatus::CONFIRMED,
        ]);
        // Dated on the visit's day, but another visit holds it: it belongs there.
        $elsewhere = $this->visit(['visit_date' => '2026-03-10', 'visit_type' => 'Synthetic lab visit', 'review_status' => PhrReviewStatus::CONFIRMED]);
        $this->linkTo($elsewhere, 'lab-result', $this->lab('Glucose', '2026-03-10 09:00:00'));
        $this->actingAs($this->owner);

        $summary = $this->getJson($this->url($visit))->assertOk()->json('summary');

        $this->assertSame('Visit summary', $summary['title']);
        foreach (['care_team', 'episodes', 'encounters', 'medication_changes', 'lab_results', 'vitals', 'procedures', 'clinical_notes', 'documents'] as $section) {
            $this->assertSame(['items' => [], 'total' => 0], $summary[$section], $section);
        }
        $this->assertSame(0, $summary['pending_review_count']);
        $this->assertSame([], $summary['stay']['diagnoses']);

        $text = $this->pdfText($this->get($this->url($visit).'/pdf')->assertOk());
        $this->assertStringContainsString('Visit summary', $text);
        $this->assertStringContainsString('No care team recorded.', $text);
        $this->assertStringContainsString('No medication changes recorded.', $text);
        $this->assertStringContainsString('No labs attached or dated during this stay.', $text);
        $this->assertStringContainsString('No clinical notes attached.', $text);
        $this->assertStringNotContainsString('Pending review', $text);
        $this->assertStringNotContainsString('Glucose', $text);
    }

    public function test_the_pdf_is_streamed_with_the_patients_name_and_birth_date_and_labels_pending_records(): void
    {
        $fixture = $this->fullStay();
        $this->actingAs($this->owner);

        $response = $this->get($this->url($fixture['stay']).'/pdf')->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame('attachment; filename=stay-summary-2026-03-02-'.$fixture['stay']->id.'.pdf', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-', $response->streamedContent());

        $text = $this->pdfText($response);
        $this->assertStringContainsString('Hospital stay summary', $text);
        $this->assertStringContainsString('Pat Q. Example', $text);
        $this->assertStringContainsString('Date of birth 2000-01-01', $text); // sensitive-scan-ignore: synthetic fixture for "Pat Q. Example", not a real record
        $this->assertStringContainsString('4 records in this summary have not been reviewed yet', $text);
        $this->assertStringContainsString('Example General Hospital', $text);
        $this->assertStringContainsString('Alex Attending, MD', $text);
        $this->assertStringContainsString('Admission: Held', $text);
        $this->assertStringContainsString('Synthetic discharge summary', $text);
        $this->assertMatchesRegularExpression('/Synthetic chest x-ray report.*\R?.*Pending review/u', $text);
        $this->assertMatchesRegularExpression('/Creatinine.*\R?.*dated during the stay, not attached.*\R?.*Pending review/u', $text);
        // Nothing is stored: the PDF is rendered on request.
        $this->assertDatabaseCount('phr_exports', 0);
    }

    /**
     * Codex review of #499: a two-part blood pressure reads as systolic/diastolic, a medication
     * withdrawn since its transition was recorded is left out with its steps, and the PDF marks
     * a pending medication itself, not only its transition.
     */
    public function test_blood_pressure_keeps_both_readings_withdrawn_medications_are_left_out_and_pending_medications_are_marked(): void
    {
        $stay = $this->visit([
            'visit_date' => '2026-04-01', 'visit_ended_at' => '2026-04-03 10:00:00', 'visit_type' => 'Synthetic admission',
            'encounter_class' => 'IMP', 'review_status' => PhrReviewStatus::CONFIRMED,
        ]);
        $pressure = PhrPatientVital::query()->forceCreate([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'vital_name' => 'Blood pressure',
            'value_numeric' => '120', 'value_numeric_secondary' => '80', 'unit' => 'mmHg',
            'observed_at' => '2026-04-01 09:00:00', 'review_status' => PhrReviewStatus::CONFIRMED,
        ]);
        $this->linkTo($stay, 'vital', $pressure);
        $temperature = PhrPatientVital::query()->forceCreate([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'vital_name' => 'Temperature',
            'value_numeric' => '37.50', 'unit' => 'Cel', 'observed_at' => '2026-04-01 09:05:00', 'review_status' => PhrReviewStatus::CONFIRMED,
        ]);
        $this->linkTo($stay, 'vital', $temperature);

        $retracted = $this->medication('Synthetic retracted home medication', 'community');
        $rejected = $this->medication('Synthetic rejected order', 'inpatient');
        $home = $this->medication('Synthetic standing home medication', 'community');
        $withdrawnSwap = $this->medication('Synthetic withdrawn substitute', 'inpatient');
        $pendingOrder = $this->medication('Synthetic pending order', 'inpatient', ['review_status' => PhrReviewStatus::PENDING]);
        $this->transition($stay, ['home_medication_id' => $retracted->id, 'phase' => 'admission', 'action' => 'held']);
        $this->transition($stay, ['order_medication_id' => $rejected->id, 'phase' => 'admission', 'action' => 'new']);
        $this->transition($stay, ['home_medication_id' => $home->id, 'order_medication_id' => $withdrawnSwap->id, 'phase' => 'admission', 'action' => 'changed']);
        $this->transition($stay, ['order_medication_id' => $pendingOrder->id, 'phase' => 'admission', 'action' => 'new']);
        // Withdrawn after their transitions were recorded.
        PhrMedication::query()->whereKey([$retracted->id, $withdrawnSwap->id])->update(['retracted_at' => '2026-04-02 12:00:00']);
        PhrMedication::query()->whereKey($rejected->id)->update(['review_status' => PhrReviewStatus::REJECTED]);
        $this->actingAs($this->owner);

        $summary = $this->getJson($this->url($stay))->assertOk()->json('summary');

        $values = collect($summary['vitals']['items'])->pluck('value', 'name')->all();
        $this->assertSame(['Blood pressure' => '120/80', 'Temperature' => '37.5'], $values);
        $names = collect($summary['medication_changes']['items'])->pluck('medication.name')->all();
        $this->assertSame(['Synthetic standing home medication', 'Synthetic pending order'], $names);
        $this->assertNull($summary['medication_changes']['items'][0]['steps'][0]['order_medication'], 'A withdrawn substitute is not shown.');

        $text = $this->pdfText($this->get($this->url($stay).'/pdf')->assertOk());
        $this->assertStringContainsString('120/80', $text);
        $this->assertStringNotContainsString('Synthetic retracted home medication', $text);
        $this->assertStringNotContainsString('Synthetic rejected order', $text);
        $this->assertStringNotContainsString('Synthetic withdrawn substitute', $text);
        $this->assertMatchesRegularExpression('/Synthetic pending order.*\R?.*Pending review/u', $text);
    }

    public function test_only_people_who_can_read_the_patient_reach_the_summary(): void
    {
        $fixture = $this->fullStay();
        $url = $this->url($fixture['stay']);

        $stranger = $this->createUser();
        $this->actingAs($stranger)->getJson($url)->assertNotFound();
        $this->actingAs($stranger)->get($url.'/pdf')->assertNotFound();

        $viewer = $this->createUser();
        PhrPatientUserAccess::query()->create([
            'patient_id' => $this->patient->id, 'user_id' => $viewer->id, 'access_level' => PhrPatientUserAccess::LEVEL_VIEWER,
            'granted_by_user_id' => $this->owner->id, 'granted_at' => now(),
        ]);
        $this->actingAs($viewer)->getJson($url)->assertOk()->assertJsonPath('summary.stay.id', $fixture['stay']->id);
        $this->actingAs($viewer)->get($url.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // Another patient's visit, under this patient, and a withdrawn visit are not found.
        [, $other] = $this->patientWithOwner('Other Example');
        $theirs = $this->visit(['patient_id' => $other->id, 'user_id' => $other->owner_user_id, 'visit_date' => '2026-03-01']);
        $this->actingAs($this->owner)->getJson("/api/phr/patients/{$this->patient->id}/office-visits/{$theirs->id}/summary")->assertNotFound();
        $withdrawn = $this->visit(['visit_date' => '2026-03-01', 'retracted_at' => now()]);
        $this->actingAs($this->owner)->getJson($this->url($withdrawn))->assertNotFound();
        $this->actingAs($this->owner)->get($this->url($withdrawn).'/pdf')->assertNotFound();

    }

    public function test_the_agent_reads_the_same_summary_behind_clinical_read_and_documents_only_with_documents_read(): void
    {
        $fixture = $this->fullStay();
        $page = $this->actingAs($this->owner)->getJson($this->url($fixture['stay']))->assertOk()->json('summary');
        $path = "/api/v1/patients/{$this->patient->id}/office-visits/{$fixture['stay']->id}/summary";

        $this->agent([AgentApiScopes::CLINICAL_READ, AgentApiScopes::DOCUMENTS_READ]);
        $response = $this->getJson($path)->assertOk();
        $this->assertSame('office_visit_summary', $response->json('resource_type'));
        $this->assertSame($this->patient->id, $response->json('patient_id'));
        $this->assertSame($page, $response->json('data'), 'the page and the agent read one build');
        $schema = AgentApiResponseSchemaCatalog::forOperation('office_visits.summary');
        $body = json_decode((string) $response->getContent(), false, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([], (new SchemaValidator)->validateAgainstJsonSchema($body, $schema));
        $body->data->lab_results->items[0]->attached = 'yes';
        $this->assertNotSame([], (new SchemaValidator)->validateAgainstJsonSchema($body, $schema), 'the schema is closed and typed');

        // Without documents:read the notes and documents are left out, as in office_visits.get_stay.
        $this->agent([AgentApiScopes::CLINICAL_READ]);
        $withoutDocuments = $this->getJson($path)->assertOk()->json('data');
        $this->assertArrayNotHasKey('clinical_notes', $withoutDocuments);
        $this->assertArrayNotHasKey('documents', $withoutDocuments);
        $this->assertSame(3, $withoutDocuments['pending_review_count']);

        // Without clinical:read it is refused; another patient's is not found.
        $this->agent([AgentApiScopes::DOCUMENTS_READ]);
        $this->getJson($path)->assertForbidden()->assertJsonPath('operation', 'office_visits.summary');
        [, $other] = $this->patientWithOwner('Other Example');
        $this->agent([AgentApiScopes::CLINICAL_READ]);
        $this->getJson("/api/v1/patients/{$other->id}/office-visits/{$fixture['stay']->id}/summary")->assertNotFound();
        $this->getJson("/api/v1/patients/{$this->patient->id}/office-visits/999999/summary")->assertNotFound();
    }

    public function test_the_mcp_tool_returns_the_summary_in_the_encounters_toolset(): void
    {
        $fixture = $this->fullStay();
        $this->assertSame('encounters', AgentMcpToolsets::toolsetFor('office_visits.summary'));
        $this->mcpSession([AgentApiScopes::MCP_USE, AgentApiScopes::CLINICAL_READ]);

        $result = $this->tool('office_visits.summary', ['patient_id' => $this->patient->id, 'visit_id' => $fixture['stay']->id]);

        $this->assertFalse($result['isError'] ?? false, json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertSame('office_visit_summary', $result['structuredContent']['resource_type']);
        $this->assertSame('Pat Q. Example', $result['structuredContent']['data']['patient']['name']);
        $this->assertSame([$fixture['lab_dated']->id, $fixture['lab_attached']->id], array_column($result['structuredContent']['data']['lab_results']['items'], 'id'));
    }

    /**
     * The synthetic stay: an emergency visit that led to it and a follow-up, grouped under one
     * episode with a rejected visit; its care team, diagnoses and medication transitions; an
     * attached and a dated lab, with others that are not the stay's; an attached vital, a dated
     * procedure, and attached notes and documents.
     *
     * @return array{stay: PhrOfficeVisit, ed: PhrOfficeVisit, follow_up: PhrOfficeVisit, lab_attached: PhrLabResult, lab_dated: PhrLabResult, vital: PhrPatientVital, procedure: PhrProcedure}
     */
    private function fullStay(): array
    {
        $stay = $this->visit([
            'visit_date' => '2026-03-02', 'visit_started_at' => '2026-03-02 08:00:00', 'visit_ended_at' => '2026-03-06 11:00:00',
            'visit_type' => 'Synthetic hospital admission', 'encounter_class' => 'IMP', 'encounter_state' => 'finished',
            'facility_name' => 'Example General Hospital', 'admit_source' => 'emd', 'discharge_disposition' => 'home',
            'provider_name' => 'Alex Attending', 'chief_complaint' => 'Synthetic cough and fever',
            'encounter_diagnoses' => [['code' => 'J18.9', 'name' => 'Synthetic pneumonia', 'primary' => true]],
            'icd10_codes' => [['code' => 'J18.9', 'description' => 'Pneumonia'], ['code' => 'E11.9', 'description' => 'Synthetic type 2 diabetes']],
            'review_status' => PhrReviewStatus::CONFIRMED,
        ]);
        $stay->fill(['participants' => [
            ['name' => 'Alex Attending', 'credentials' => 'MD', 'role_code' => 'ATND', 'is_primary' => true],
            ['name' => 'Sam Nurse', 'credentials' => 'RN', 'role_code' => 'PART', 'role_label' => 'Charge nurse'],
        ]])->save();
        $ed = $this->visit(['visit_date' => '2026-03-02', 'visit_started_at' => '2026-03-02 02:00:00', 'visit_type' => 'Synthetic emergency visit', 'encounter_class' => 'EMER', 'review_status' => PhrReviewStatus::CONFIRMED]);
        $followUp = $this->visit(['visit_date' => '2026-03-13', 'visit_type' => 'Synthetic follow-up', 'encounter_class' => 'AMB', 'review_status' => PhrReviewStatus::PENDING]);
        $rejected = $this->visit(['visit_date' => '2026-03-14', 'visit_type' => 'Synthetic mistaken visit', 'review_status' => PhrReviewStatus::PENDING]);
        $episode = tap((new PhrEpisode)->forceFill([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'title' => 'Synthetic pneumonia admission',
            'kind' => 'hospitalization', 'started_at' => '2026-03-02 02:00:00', 'review_status' => PhrReviewStatus::CONFIRMED,
        ]))->save();
        foreach ([$stay, $ed, $followUp, $rejected] as $visit) {
            app(PhrEpisodeLinks::class)->link($this->patient->id, $episode->id, $visit->id);
        }
        // Rejected after it was grouped.
        $rejected->forceFill(['review_status' => PhrReviewStatus::REJECTED])->save();

        $lisinopril = $this->medication('lisinopril 10 mg oral tablet', 'community', ['dose' => '10', 'dose_unit' => 'mg', 'route' => 'oral', 'frequency' => 'once daily']);
        $metformin = $this->medication('metformin 500 mg oral tablet', 'community');
        $insulin = $this->medication('insulin lispro sliding scale', 'inpatient');
        $ceftriaxone = $this->medication('ceftriaxone 1 g IV every 24 hours', 'inpatient');
        $lisinoprilDischarge = $this->medication('lisinopril 10 mg oral tablet (resume)', 'discharge');
        $this->transition($stay, ['home_medication_id' => $lisinopril->id, 'phase' => 'admission', 'action' => 'held', 'note' => 'Held for acute kidney injury']);
        $this->transition($stay, ['home_medication_id' => $lisinopril->id, 'order_medication_id' => $lisinoprilDischarge->id, 'phase' => 'discharge', 'action' => 'continued']);
        $this->transition($stay, ['home_medication_id' => $metformin->id, 'order_medication_id' => $insulin->id, 'phase' => 'admission', 'action' => 'changed']);
        $this->transition($stay, ['order_medication_id' => $ceftriaxone->id, 'phase' => 'admission', 'action' => 'new', 'review_status' => PhrReviewStatus::PENDING]);
        $this->transition($stay, ['home_medication_id' => $metformin->id, 'phase' => 'discharge', 'action' => 'stopped', 'review_status' => PhrReviewStatus::REJECTED]);

        $attached = $this->lab('Creatinine', '2026-03-04 06:00:00', [
            'value' => '1.8', 'abnormal_flag' => 'H', 'range_min' => '0.6', 'range_max' => '1.2', 'range_unit' => 'mg/dL', 'review_status' => PhrReviewStatus::CONFIRMED,
        ]);
        $this->linkTo($stay, 'lab-result', $attached);
        $dated = $this->lab('Creatinine', '2026-03-03 06:00:00', ['value' => '2.1']);
        $this->linkTo($followUp, 'lab-result', $this->lab('Lactate', '2026-03-03 07:00:00'));
        $this->linkTo($stay, 'lab-result', $this->lab('Synthetic rejected lab', '2026-03-03 08:00:00', ['review_status' => PhrReviewStatus::REJECTED]));
        $this->lab('Synthetic lab after the stay', '2026-03-08 06:00:00');
        $vital = PhrPatientVital::query()->forceCreate([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'vital_name' => 'Heart rate', 'vital_value' => '88', 'unit' => 'bpm',
            'observed_at' => '2026-03-02 09:00:00', 'review_status' => PhrReviewStatus::CONFIRMED,
        ]);
        $this->linkTo($stay, 'vital', $vital);
        $procedure = PhrProcedure::query()->forceCreate([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'name' => 'Synthetic chest x-ray', 'status' => 'completed',
            'performed_on' => '2026-03-02', 'review_status' => PhrReviewStatus::CONFIRMED,
        ]);
        $this->linkTo($stay, 'document', $this->document('Synthetic discharge summary', ['document_type' => 'discharge_summary', 'authored_at' => '2026-03-06 10:00:00', 'review_status' => PhrReviewStatus::CONFIRMED]));
        $this->linkTo($stay, 'document', $this->document('Synthetic chest x-ray report', ['document_type' => 'imaging_report', 'review_status' => PhrReviewStatus::PENDING]));
        $this->linkTo($stay, 'document', $this->document('Synthetic rejected note', ['document_type' => 'progress_note', 'review_status' => PhrReviewStatus::REJECTED]));

        return ['stay' => $stay, 'ed' => $ed, 'follow_up' => $followUp, 'lab_attached' => $attached, 'lab_dated' => $dated, 'vital' => $vital, 'procedure' => $procedure];
    }

    private function url(PhrOfficeVisit $visit): string
    {
        return "/api/phr/patients/{$this->patient->id}/office-visits/{$visit->id}/summary";
    }

    /** @param  TestResponse<Response>  $response */
    private function pdfText(TestResponse $response): string
    {
        return (new Parser)->parseContent((string) $response->streamedContent())->getText();
    }

    private function linkTo(PhrOfficeVisit $visit, string $type, Model $record): void
    {
        $this->assertTrue(app(PhrEncounterLinks::class)->linkIfFree($this->patient->id, $visit->id, $type, (int) $record->getKey()));
    }

    /** @param  array<string, mixed>  $fields */
    private function visit(array $fields): PhrOfficeVisit
    {
        return PhrOfficeVisit::query()->forceCreate(['patient_id' => $this->patient->id, 'user_id' => $this->owner->id, ...$fields]);
    }

    /** @param  array<string, mixed>  $fields */
    private function transition(PhrOfficeVisit $visit, array $fields): PhrMedicationTransition
    {
        return PhrMedicationTransition::query()->forceCreate([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'office_visit_id' => $visit->id,
            'review_status' => PhrReviewStatus::CONFIRMED, ...$fields,
        ]);
    }

    /** @param  array<string, mixed>  $fields */
    private function lab(string $analyte, ?string $collected, array $fields = []): PhrLabResult
    {
        return tap((new PhrLabResult)->forceFill([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'test_name' => 'Synthetic basic metabolic panel', 'analyte' => $analyte,
            'value' => '1.0', 'unit' => 'mg/dL', 'collection_datetime' => $collected, 'review_status' => PhrReviewStatus::PENDING, ...$fields,
        ]))->save();
    }

    /** @param  array<string, mixed>  $fields */
    private function medication(string $name, string $category, array $fields = []): PhrMedication
    {
        return tap((new PhrMedication)->forceFill([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'name' => $name, 'category' => $category,
            'status' => 'active', 'review_status' => PhrReviewStatus::CONFIRMED, ...$fields,
        ]))->save();
    }

    /** @param  array<string, mixed>  $fields */
    private function document(string $title, array $fields = []): PhrDocument
    {
        return PhrDocument::query()->forceCreate([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'title' => $title, 'document_type' => 'other',
            'source' => 'manual_upload', 'storage_disk' => PhrDocument::STORAGE_DISK, 'byte_size' => 0, ...$fields,
        ]);
    }

    /** @param  list<string>  $scopes */
    private function agent(array $scopes): void
    {
        $client = Client::query()->create([
            'name' => 'Synthetic Summary Client', 'secret' => null, 'provider' => 'users',
            'redirect_uris' => ['https://client.example.test/callback'], 'grant_types' => ['authorization_code', 'refresh_token'], 'revoked' => false,
        ]);
        Passport::actingAs($this->owner, $scopes, 'api', $client);
    }

    /** @param  list<string>  $scopes */
    private function mcpSession(array $scopes): void
    {
        $this->agent($scopes);
        $init = $this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'Synthetic', 'version' => '1.0.0'],
        ]]);
        $this->session = (string) $init->headers->get('Mcp-Session-Id');
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function tool(string $tool, array $arguments): array
    {
        $response = $this->mcp(['jsonrpc' => '2.0', 'id' => ++$this->nextId, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]]);

        return $response->json('result') ?? $this->fail('No result: '.$response->getContent());
    }

    /**
     * @param  array<string, mixed>  $message
     * @return TestResponse<Response>
     */
    private function mcp(array $message): TestResponse
    {
        $headers = ['Mcp-Protocol-Version' => '2025-06-18'];
        if (isset($this->session) && $message['method'] !== 'initialize') {
            $headers['Mcp-Session-Id'] = $this->session;
        }

        return $this->postJson('/api/v1/mcp', $message, $headers)->assertOk();
    }

    /** @return array{0: User, 1: PhrPatient} */
    private function patientWithOwner(string $name): array
    {
        $owner = $this->createUser();
        $patient = PhrPatient::query()->create([
            'owner_user_id' => $owner->id,
            'display_name' => $name,
            'real_names' => $name === 'Pat Example' ? ['Pat Q. Example'] : null,
            'relationship' => 'self',
            'birth_date' => '2000-01-01',
        ]);
        PhrPatientUserAccess::query()->create([
            'patient_id' => $patient->id, 'user_id' => $owner->id, 'access_level' => PhrPatientUserAccess::LEVEL_OWNER,
            'granted_by_user_id' => $owner->id, 'granted_at' => now(),
        ]);

        return [$owner, $patient];
    }
}
