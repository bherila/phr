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
    private function read(array $resources): void
    {
        $patient = PhrPatient::query()->create(['owner_user_id' => $this->createUser()->id, 'display_name' => 'Synthetic Patient', 'relationship' => 'self']);
        $entries = [];
        foreach ($resources as [$server, $resource]) {
            $entries[] = ['fullUrl' => "https://{$server}.example/{$resource['resourceType']}/{$resource['id']}", 'resource' => $resource];
        }
        app(PhrFhirImporter::class)->importBundle(['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => $entries], $patient, $patient->owner_user_id);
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
