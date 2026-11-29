<?php

namespace Tests\Feature\PHR;

use App\Models\PhrDocument;
use App\Models\PhrPatient;
use App\Models\User;
use App\Services\PHR\Documents\PhrDocumentRelations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Tests\TestCase;

/**
 * The loop check of a document's addendum or amendment link walks the target's chain to
 * its end (#473): a loop already stored ends the walk instead of repeating, and a chain of
 * any length is walked whole, so no length lets a link close a loop.
 */
final class PhrDocumentRelationWalkTest extends TestCase
{
    private User $owner;

    private PhrPatient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->createUser();
        $this->patient = PhrPatient::query()->create([
            'owner_user_id' => $this->owner->id, 'display_name' => 'Synthetic Patient', 'relationship' => 'self',
        ]);
    }

    /**
     * The walk and the writes read relation rows with a lock (#481 review). On MariaDB/MySQL a
     * plain read in a transaction returns its REPEATABLE READ snapshot, which a read before the
     * patient's lock may have fixed, so the loop check could miss another request's committed
     * link. A locking read always sees the latest committed row. SQLite has no such snapshot
     * and ignores FOR UPDATE, so this checks the reads are built as locking reads.
     */
    public function test_the_relation_graph_is_read_with_locking_reads(): void
    {
        $this->assertTrue(PhrDocumentRelations::currentRelationQuery(1)->getQuery()->lock);

        $source = (string) file_get_contents(app_path('Services/PHR/Documents/PhrDocumentRelations.php'));
        $this->assertStringNotContainsString("PhrDocumentRelation::query()->where('document_id', \$next)->value(", $source);
        $this->assertStringNotContainsString("PhrDocumentRelation::query()->where('document_id', \$document->id)->first()", $source);
        $this->assertStringContainsString('PhrPatient::query()->whereKey($patientId)->lockForUpdate()->first()', $source, 'resolvePending takes the patient lock as its first read.');
    }

    public function test_a_loop_already_stored_ends_the_walk_and_refuses_the_link(): void
    {
        [$source, $second, $third] = [$this->document('Synthetic A'), $this->document('Synthetic B'), $this->document('Synthetic C')];
        // B -> C -> B, stored as no checked write would leave it.
        $this->relate($second, $third);
        $this->relate($third, $second);

        $this->assertRefused($source, $second);
        $this->assertSame(0, DB::table('phr_document_relations')->where('document_id', $source->id)->count());

        // A chain that does not reach the loop is still linkable.
        $fourth = $this->document('Synthetic D');
        $this->assertTrue(app(PhrDocumentRelations::class)->set($source, ['document_id' => (int) $fourth->id, 'relation' => 'appends']));
    }

    public function test_a_link_back_to_the_head_of_a_long_chain_is_refused(): void
    {
        // A chain longer than the walk's former 100-step cap: D0 -> D1 -> ... -> D101.
        $chain = [];
        for ($i = 0; $i <= 101; $i++) {
            $chain[] = $this->document("Synthetic chain {$i}");
        }
        for ($i = 0; $i < 101; $i++) {
            $this->relate($chain[$i], $chain[$i + 1]);
        }

        $this->assertRefused($chain[101], $chain[0]);
    }

    public function test_an_import_link_into_a_stored_loop_is_kept_as_a_reference_only(): void
    {
        [$source, $second, $third] = [$this->document('Synthetic import A'), $this->document('Synthetic import B'), $this->document('Synthetic import C')];
        $this->relate($second, $third);
        $this->relate($third, $second);

        $this->assertTrue(app(PhrDocumentRelations::class)->setFromSource($source, 'appends', 'urn:synthetic:b', (int) $second->id));
        $this->assertDatabaseHas('phr_document_relations', ['document_id' => $source->id, 'related_document_id' => null, 'related_reference' => 'urn:synthetic:b']);
    }

    private function assertRefused(PhrDocument $document, PhrDocument $target): void
    {
        try {
            app(PhrDocumentRelations::class)->set($document, ['document_id' => (int) $target->id, 'relation' => 'appends']);
            $this->fail('A link into a loop, or closing one, must be refused.');
        } catch (UnprocessableEntityHttpException) {
            $this->addToAssertionCount(1);
        }
    }

    private function relate(PhrDocument $document, PhrDocument $target): void
    {
        DB::table('phr_document_relations')->insert([
            'patient_id' => $this->patient->id, 'document_id' => $document->id, 'related_document_id' => $target->id,
            'relation' => 'appends', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function document(string $title): PhrDocument
    {
        return PhrDocument::query()->create([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'uploaded_by_user_id' => $this->owner->id,
            'title' => $title, 'document_type' => 'other', 'storage_disk' => PhrDocument::STORAGE_DISK, 'byte_size' => 0,
            'source' => 'manual_upload',
        ]);
    }
}
