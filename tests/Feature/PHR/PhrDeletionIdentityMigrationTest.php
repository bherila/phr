<?php

namespace Tests\Feature\PHR;

use App\Models\PhrPatient;
use App\Services\PHR\NativeBackup\PhrNativeLifecycleCompatibility;
use App\Services\PHR\NativeBackup\PhrNativeRecordCodec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The migration that names deletions and marks medication edits (#476): rows deleted before
 * it keep no deletion_id, and an auto-created medication whose updated_at had moved is kept
 * as edited, the same way a native backup written before the columns is read. Every value is
 * synthetic.
 */
final class PhrDeletionIdentityMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_rows_keep_no_deletion_and_a_moved_fill_medication_counts_as_edited(): void
    {
        $migration = require database_path('migrations/2026_11_30_000000_add_deletion_identity_and_medication_edited_at.php');
        $this->assertInstanceOf(Migration::class, $migration);
        $migration->down();
        $this->assertFalse(Schema::hasColumn('phr_conditions', 'deletion_id'));
        $this->assertFalse(Schema::hasColumn('phr_medications', 'edited_at'));
        $patient = PhrPatient::query()->create(['owner_user_id' => $this->createUser()->id, 'display_name' => 'Synthetic Patient', 'relationship' => 'self']);
        $rows = [
            'untouched fill entry' => ['phr-fill', '2026-11-01 10:00:00'],
            'moved fill entry' => ['phr-fill', '2026-11-02 10:00:00'],
            'moved entered entry' => [null, '2026-11-02 10:00:00'],
        ];
        foreach ($rows as $name => [$source, $updated]) {
            DB::table('phr_medications')->insert([
                'patient_id' => $patient->id, 'user_id' => $patient->owner_user_id, 'name' => $name, 'status' => 'active',
                'import_source' => $source, 'external_id' => $source === null ? null : 'fill:'.md5($name), 'review_status' => 'pending_review',
                'created_at' => '2026-11-01 10:00:00', 'updated_at' => $updated,
            ]);
        }
        DB::table('phr_conditions')->insert([
            'patient_id' => $patient->id, 'user_id' => $patient->owner_user_id, 'name' => 'Synthetic condition', 'review_status' => 'confirmed',
            'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-03 10:00:00', 'deleted_at' => '2026-11-03 10:00:00',
        ]);

        $migration->up();

        $edited = DB::table('phr_medications')->orderBy('id')->pluck('edited_at', 'name')->all();
        $this->assertSame(['untouched fill entry' => null, 'moved fill entry' => '2026-11-02 10:00:00', 'moved entered entry' => null], $edited);
        $this->assertNull(DB::table('phr_conditions')->value('deletion_id'));
        // An archive written before the columns reads the same.
        foreach (DB::table('phr_medications')->orderBy('id')->get() as $row) {
            $attributes = (array) $row;
            unset($attributes['id'], $attributes['edited_at'], $attributes['deletion_id'], $attributes['patient_id'], $attributes['user_id'], $attributes['source_document_id']);
            $record = (new PhrNativeRecordCodec)->record('00000000-0000-4000-8000-00000000000'.$row->id, $attributes, ['patient_id' => null, 'user_id' => null, 'source_document_id' => null]);
            $normalized = PhrNativeLifecycleCompatibility::normalize('phr_medications', $record);
            $this->assertSame($row->edited_at, $normalized['attributes']['edited_at'], (string) $row->name);
            $this->assertNull($normalized['attributes']['deletion_id']);
        }
    }
}
