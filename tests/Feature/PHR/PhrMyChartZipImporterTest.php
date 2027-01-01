<?php

namespace Tests\Feature\PHR;

use App\Models\PhrCondition;
use App\Models\PhrDocument;
use App\Models\PhrImmunization;
use App\Models\PhrPatient;
use App\Models\User;
use App\Services\PHR\Import\PhrMyChartZipImporter;
use App\Services\PHR\Review\PhrReviewQueueService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\PhrCcdaSyntheticDocument;
use Tests\TestCase;
use ZipArchive;

/** A MyChart record ZIP: members are read by what they are, not by their names. */
class PhrMyChartZipImporterTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    public function test_members_are_routed_by_content_and_non_clinical_json_is_ignored(): void
    {
        [$owner, $patient] = $this->ownerAndPatient();
        $zip = $this->zip([
            // A C-CDA document with a .json name, and a FHIR bundle with a .xml name.
            'Records/summary.json' => "\xEF\xBB\xBF".PhrCcdaSyntheticDocument::xml(),
            'Records/bundle.xml' => "\n".(string) json_encode(['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => [
                ['resource' => ['resourceType' => 'Condition', 'id' => 'condition-zip', 'code' => ['text' => 'Synthetic zip condition']]],
            ]]),
            'metadata.json' => '{"exportedAt":"2026-10-01"}',
        ]);

        $importer = app(PhrMyChartZipImporter::class);
        self::assertTrue($importer->recognizes($zip));
        $result = $importer->importFile($zip, $patient, $owner->id);

        self::assertSame(0, $result->skipped, implode(' | ', $result->warnings));
        self::assertSame([], $result->warnings);
        self::assertGreaterThan(0, PhrImmunization::query()->where('patient_id', $patient->id)->count(), 'the C-CDA was imported');
        self::assertSame(1, PhrCondition::query()->where('patient_id', $patient->id)->where('name', 'Synthetic zip condition')->count(), 'the FHIR bundle was imported');
    }

    public function test_a_skipped_member_leaves_no_withdrawal_or_link_but_the_next_member_imports(): void
    {
        [$owner, $patient] = $this->ownerAndPatient();
        $importer = app(PhrMyChartZipImporter::class);
        $first = $this->document($patient, $owner, 'first.zip');
        $later = $this->document($patient, $owner, 'later.zip');
        $importer->importFile($this->zip(['one.json' => $this->bundle('first')]), $patient, $owner->id, $first);
        $row = PhrCondition::query()->sole();
        $row->forceFill(['review_status' => 'confirmed'])->save();
        Event::listen('eloquent.creating: '.PhrCondition::class, static function (PhrCondition $condition): void {
            if ($condition->name === 'Synthetic broken') {
                throw new \RuntimeException('Synthetic member failure');
            }
        });

        $failed = $this->bundle('first', true, 'broken');
        $result = $importer->importFile($this->zip(['problem.json' => $failed, 'next.json' => $this->bundle('next')]), $patient, $owner->id, $later);

        self::assertSame(1, $result->skipped, implode(' | ', $result->warnings));
        self::assertSame(1, $result->created);
        self::assertSame(0, $result->updated);
        self::assertSame('confirmed', $row->refresh()->review_status);
        self::assertNull($row->notes);
        self::assertSame(0, DB::table('phr_withdrawal_documents')->count());
        self::assertTrue(PhrCondition::query()->where('name', 'Synthetic next')->exists());
    }

    public function test_a_failed_member_cannot_link_the_next_members_documents(): void
    {
        [$owner, $patient] = $this->ownerAndPatient();
        $note = ['resourceType' => 'DocumentReference', 'id' => 'note', 'status' => 'current', 'description' => 'Synthetic note', 'content' => [['attachment' => ['title' => 'note.txt']]]];
        $other = [...$note, 'id' => 'other', 'description' => 'Synthetic other'];
        $bundle = static fn (array $resources): string => json_encode(['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => array_map(static fn (array $resource): array => ['resource' => $resource], $resources)], JSON_THROW_ON_ERROR);
        Event::listen('eloquent.creating: '.PhrCondition::class, static function (): void {
            throw new \RuntimeException('Synthetic member failure');
        });
        $zip = $this->zip([
            'failed.json' => $bundle([[...$other, 'relatesTo' => [['code' => 'appends', 'target' => ['reference' => 'DocumentReference/note']]]], ['resourceType' => 'Condition', 'id' => 'broken', 'code' => ['text' => 'Synthetic broken']]]),
            'next.json' => $bundle([$other, $note]),
        ]);

        $result = app(PhrMyChartZipImporter::class)->importFile($zip, $patient, $owner->id);
        self::assertSame(1, $result->skipped);
        self::assertSame(2, PhrDocument::query()->count());
        $this->assertDatabaseCount('phr_document_relations', 0);
    }

    public function test_a_withdrawal_links_the_new_file_once_and_keeps_the_original_source(): void
    {
        [$owner, $patient] = $this->ownerAndPatient();
        $importer = app(PhrMyChartZipImporter::class);
        $first = $this->document($patient, $owner, 'first.zip');
        $later = $this->document($patient, $owner, 'later.zip');
        $importer->importFile($this->zip(['one.json' => $this->bundle('first')]), $patient, $owner->id, $first);
        $withdrawal = $this->zip(['withdrawal.json' => $this->bundle('first', true)]);
        for ($pass = 0; $pass < 2; $pass++) {
            $result = $importer->importFile($withdrawal, $patient, $owner->id, $later);
            self::assertSame([], array_filter($result->warnings, fn (string $warning): bool => str_starts_with($warning, 'Skipped ')));
        }
        $record = PhrCondition::query()->sole();
        self::assertSame($first->id, $record->source_document_id);
        $this->assertDatabaseCount('phr_withdrawal_documents', 1);
        $this->assertDatabaseHas('phr_withdrawal_documents', [
            'patient_id' => $patient->id, 'document_id' => $later->id, 'condition_id' => $record->id,
        ]);
        $evidence = static fn () => collect(app(PhrReviewQueueService::class)->groups($patient))->pluck('items')->flatten(1)->pluck('withdrawal_document_ids')->filter()->values()->all();
        self::assertSame([[$later->id]], $evidence());
        $later->delete();
        self::assertSame([], $evidence());
    }

    public function test_a_source_deleted_after_it_was_read_cannot_withdraw_a_record(): void
    {
        [$owner, $patient] = $this->ownerAndPatient();
        $importer = app(PhrMyChartZipImporter::class);
        $importer->importFile($this->zip(['one.json' => $this->bundle('first')]), $patient, $owner->id);
        $later = $this->document($patient, $owner, 'later.zip');
        PhrDocument::query()->whereKey($later->id)->delete();
        $result = $importer->importFile($this->zip(['two.json' => $this->bundle('first', true)]), $patient, $owner->id, $later);
        self::assertSame(1, $result->skipped);
        self::assertNull(PhrCondition::query()->sole()->notes);
        $this->assertDatabaseCount('phr_withdrawal_documents', 0);
    }

    private function bundle(string $id, bool $withdrawn = false, ?string $second = null): string
    {
        $resource = static fn (string $key): array => ['resourceType' => 'Condition', 'id' => $key, 'code' => ['text' => 'Synthetic '.$key]];
        $entry = $resource($id);
        if ($withdrawn) {
            $entry['verificationStatus'] = ['text' => 'entered-in-error'];
        }
        $entries = [['resource' => $entry]];
        if ($second !== null) {
            $entries[] = ['resource' => $resource($second)];
        }

        return json_encode(['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => $entries], JSON_THROW_ON_ERROR);
    }

    private function document(PhrPatient $patient, User $owner, string $name): PhrDocument
    {
        return PhrDocument::query()->create([
            'patient_id' => $patient->id, 'user_id' => $owner->id, 'uploaded_by_user_id' => $owner->id,
            'title' => 'Synthetic '.$name, 'document_type' => 'other', 'original_filename' => $name,
            'storage_disk' => PhrDocument::STORAGE_DISK, 'storage_path' => 'synthetic/'.$name, 'mime_type' => 'application/zip',
            'byte_size' => 1, 'file_hash' => hash('sha256', $name), 'source' => 'manual_upload',
        ]);
    }

    /** @param  array<string, string>  $members */
    private function zip(array $members): string
    {
        $path = tempnam(sys_get_temp_dir(), 'phr-mychart-').'.zip';
        $this->paths[] = $path;
        $zip = new ZipArchive;
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($members as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();

        return $path;
    }

    /** @return array{0: User, 1: PhrPatient} */
    private function ownerAndPatient(): array
    {
        $owner = $this->createUser();

        return [$owner, PhrPatient::query()->create(['owner_user_id' => $owner->id, 'display_name' => 'Synthetic Patient', 'relationship' => 'self'])];
    }
}
