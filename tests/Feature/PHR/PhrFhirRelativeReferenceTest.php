<?php

namespace Tests\Feature\PHR;

use App\Models\PhrDocument;
use App\Models\PhrMedication;
use App\Models\PhrPatient;
use App\Services\PHR\Import\PhrFhirImporter;
use Tests\TestCase;

final class PhrFhirRelativeReferenceTest extends TestCase
{
    /** @param list<array{string,array<string,mixed>}> $resources */
    private function read(array $resources, ?PhrPatient $patient = null): PhrPatient
    {
        $patient ??= PhrPatient::query()->create(['owner_user_id' => $this->createUser()->id, 'display_name' => 'Synthetic Patient', 'relationship' => 'self']);
        $entries = [];
        foreach ($resources as [$server, $resource]) {
            $entries[] = ['fullUrl' => "https://{$server}.example/{$resource['resourceType']}/{$resource['id']}", 'resource' => $resource];
        }
        app(PhrFhirImporter::class)->importBundle(['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => $entries], $patient, $patient->owner_user_id);

        return $patient;
    }

    public function test_relative_references_resolve_the_drug_and_order_from_the_statements_server(): void
    {
        $drug = ['resourceType' => 'Medication', 'id' => 'shared'];
        $request = ['resourceType' => 'MedicationRequest', 'id' => 'order', 'status' => 'active', 'intent' => 'order', 'medicationReference' => ['reference' => 'Medication/shared']];
        $statement = ['resourceType' => 'MedicationStatement', 'id' => 'current', 'status' => 'active', 'medicationReference' => ['reference' => 'Medication/shared'], 'basedOn' => [['reference' => 'MedicationRequest/order']]];
        $this->read([
            ['a', [...$drug, 'code' => ['text' => 'Synthetic alpha']]],
            ['b', [...$drug, 'code' => ['text' => 'Synthetic beta']]],
            ['a', [...$request, 'requester' => ['display' => 'Synthetic author A']]],
            ['b', [...$request, 'requester' => ['display' => 'Synthetic author B']]],
            ['b', $statement],
        ]);

        $current = PhrMedication::query()->where('external_id', 'MedicationStatement/current')->sole();
        $this->assertSame(['Synthetic beta', 'Synthetic author B'], [$current->name, $current->prescriber_name]);
        $other = PhrMedication::query()->whereKeyNot($current->id)->sole();
        $this->assertSame(['Synthetic alpha', 'Synthetic author A'], [$other->name, $other->prescriber_name]);
        $this->assertSame('Medication/shared', json_decode((string) $current->raw_text, true)[0]['medicationReference']['reference']);
    }

    public function test_distinct_requests_with_the_same_relative_drug_reference_do_not_overwrite_one_another(): void
    {
        $drug = ['resourceType' => 'Medication', 'id' => 'shared'];
        $request = ['resourceType' => 'MedicationRequest', 'id' => 'order', 'status' => 'active', 'intent' => 'order', 'medicationReference' => ['reference' => 'Medication/shared']];
        $this->read([
            ['a', [...$drug, 'code' => ['text' => 'Synthetic alpha']]],
            ['b', [...$drug, 'code' => ['text' => 'Synthetic beta']]],
            ['a', $request],
            ['b', $request],
        ]);

        $this->assertSame(['Synthetic alpha', 'Synthetic beta'], PhrMedication::query()->orderBy('id')->pluck('name')->all());
    }

    public function test_a_single_request_on_another_server_is_not_the_referenced_order(): void
    {
        $request = ['resourceType' => 'MedicationRequest', 'id' => 'order', 'status' => 'active', 'intent' => 'order', 'medicationCodeableConcept' => ['text' => 'Synthetic other'], 'requester' => ['display' => 'Synthetic unrelated prescriber']];
        $statement = ['resourceType' => 'MedicationStatement', 'id' => 'current', 'status' => 'active', 'medicationCodeableConcept' => ['text' => 'Synthetic current'], 'basedOn' => [['reference' => 'MedicationRequest/order']]];
        // Even a matching RxNorm code does not make B's order the one A named.
        $coding = [['system' => 'http://www.nlm.nih.gov/research/umls/rxnorm', 'code' => '9990001']];
        $request['medicationCodeableConcept']['coding'] = $coding;
        $statement['medicationCodeableConcept']['coding'] = $coding;
        $this->read([['a', $statement], ['b', $request]]);

        $this->assertSame(2, PhrMedication::query()->count());
        $this->assertNull(PhrMedication::query()->where('external_id', 'MedicationStatement/current')->sole()->prescriber_name);
    }

    public function test_a_pending_relative_reference_waits_for_the_same_server_across_imports(): void
    {
        $note = ['resourceType' => 'DocumentReference', 'id' => 'note', 'status' => 'current', 'content' => [['attachment' => ['title' => 'note.txt']]]];
        $addendum = [...$note, 'id' => 'addendum', 'description' => 'Synthetic addendum', 'relatesTo' => [['code' => 'appends', 'target' => ['reference' => 'DocumentReference/note']]]];
        $patient = $this->read([['a', $addendum]]);
        $this->read([['b', [...$note, 'description' => 'Synthetic other']]], $patient);
        $stored = PhrDocument::query()->where('title', 'Synthetic addendum')->sole();
        $this->assertNull($stored->relatesTo?->related_document_id);

        $this->read([['a', [...$note, 'description' => 'Synthetic correct']]], $patient);
        $target = PhrDocument::query()->where('title', 'Synthetic correct')->sole();
        $this->assertSame($target->id, $stored->refresh()->relatesTo?->related_document_id);
        $this->assertSame('DocumentReference/note', $stored->relatesTo?->related_reference);
    }

    public function test_a_relative_target_on_another_server_in_the_same_bundle_is_not_used(): void
    {
        $note = ['resourceType' => 'DocumentReference', 'id' => 'note', 'status' => 'current', 'description' => 'Synthetic other', 'content' => [['attachment' => ['title' => 'note.txt']]]];
        $addendum = [...$note, 'id' => 'addendum', 'description' => 'Synthetic addendum', 'relatesTo' => [['code' => 'appends', 'target' => ['reference' => 'DocumentReference/note']]]];
        $this->read([['a', $addendum], ['b', $note]]);
        $stored = PhrDocument::query()->where('title', 'Synthetic addendum')->sole();
        $this->assertNull($stored->relatesTo?->related_document_id);
    }

    public function test_an_addendum_can_reference_a_previously_imported_sibling_on_its_server(): void
    {
        $note = ['resourceType' => 'DocumentReference', 'id' => 'note', 'status' => 'current', 'content' => [['attachment' => ['title' => 'note.txt']]]];
        $patient = $this->read([['b', [...$note, 'description' => 'Synthetic other']], ['a', [...$note, 'description' => 'Synthetic correct']]]);
        $addendum = [...$note, 'id' => 'addendum', 'description' => 'Synthetic addendum', 'relatesTo' => [['code' => 'appends', 'target' => ['reference' => 'DocumentReference/note']]]];
        $this->read([['a', $addendum]], $patient);
        $target = PhrDocument::query()->where('title', 'Synthetic correct')->sole();
        $this->assertSame($target->id, PhrDocument::query()->where('title', 'Synthetic addendum')->sole()->relatesTo?->related_document_id);
    }

    public function test_an_ambiguous_relative_reference_stays_unresolved(): void
    {
        $note = ['resourceType' => 'DocumentReference', 'id' => 'note', 'status' => 'current', 'content' => [['attachment' => ['title' => 'note.txt']]]];
        $addendum = [...$note, 'id' => 'addendum', 'description' => 'Synthetic addendum', 'relatesTo' => [['code' => 'appends', 'target' => ['reference' => 'DocumentReference/note']]]];
        $this->read([
            ['c', $addendum],
            ['a', [...$note, 'description' => 'Synthetic first note']],
            ['b', [...$note, 'description' => 'Synthetic second note']],
        ]);

        $relation = PhrDocument::query()->where('title', 'Synthetic addendum')->sole()->relatesTo;
        $this->assertSame('DocumentReference/note', $relation?->related_reference);
        $this->assertNull($relation->related_document_id);
    }

    public function test_same_bundle_addenda_resolve_the_note_and_author_from_their_own_server(): void
    {
        $practitioner = ['resourceType' => 'Practitioner', 'id' => 'author'];
        $note = ['resourceType' => 'DocumentReference', 'id' => 'note', 'status' => 'current', 'author' => [['reference' => 'Practitioner/author']], 'content' => [['attachment' => ['title' => 'note.txt']]]];
        $addendum = [...$note, 'id' => 'addendum', 'description' => 'Synthetic addendum', 'relatesTo' => [['code' => 'appends', 'target' => ['reference' => 'DocumentReference/note']]]];
        $this->read([
            ['a', $addendum],
            ['a', [...$practitioner, 'name' => [['text' => 'Synthetic author A']]]],
            ['b', [...$practitioner, 'name' => [['text' => 'Synthetic author B']]]],
            ['a', [...$note, 'description' => 'Synthetic first note']],
            ['b', [...$note, 'description' => 'Synthetic second note']],
        ]);

        $target = PhrDocument::query()->where('title', 'Synthetic first note')->sole();
        $addendum = PhrDocument::query()->where('title', 'Synthetic addendum')->sole();
        $this->assertSame($target->id, $addendum->relatesTo?->related_document_id);
        $this->assertSame('Synthetic author A', $addendum->author_name);
        $this->assertSame('DocumentReference/note', $addendum->relatesTo?->related_reference);
    }
}
