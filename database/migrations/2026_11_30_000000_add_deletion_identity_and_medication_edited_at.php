<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Restore and orphan-cleanup edge cases (#476).
 *
 * `deletion_id` names one deletion: a soft delete sets a new one every time, so a record
 * deleted, restored and deleted again within one second carries a different tombstone
 * version each time. A cascade records its members by giving them the deletion's id: a
 * health log's entries take the log's, and the auto-created medication a fill's delete
 * releases takes the fill's. A restore brings back exactly those. It is null while the
 * record stands.
 *
 * Rows deleted before this migration keep a null `deletion_id`, deliberately: their
 * tombstone version is then what it was (a client holding one is not refused with no
 * change it could see), and their cascades are still read the way they were written, by
 * equal deleted_at, as a fallback that applies only where both sides have no recorded
 * deletion. Every delete from now on records its identity and its members.
 *
 * `phr_medications.edited_at` is when the medication's own content was last changed, and
 * the orphan cleanup of an auto-created medication reads it instead of `updated_at > created_at`,
 * which a restore or a retraction also moves. An existing auto-created medication whose
 * updated_at already moved is given that time: it may hold a person's edit, and cleanup
 * must never discard one. PhrNativeLifecycleCompatibility reads an older archive's rows the
 * same way, so they still match the rows this backfill updated.
 */
return new class extends Migration
{
    /** Every type changes.list follows; each is soft-deleted. */
    private const array TABLES = [
        'phr_office_visits',
        'phr_procedures',
        'phr_immunizations',
        'phr_medications',
        'phr_medication_fills',
        'phr_conditions',
        'phr_allergies',
        'phr_lab_results',
        'phr_patient_vitals',
        'phr_episodes',
        'phr_medication_transitions',
        'phr_health_logs',
        'phr_health_log_entries',
        'phr_eobs',
        'phr_documents',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (! Schema::hasColumn($name, 'deletion_id')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->string('deletion_id', 36)->nullable()->after('deleted_at');
                });
            }
        }
        if (! Schema::hasColumn('phr_medications', 'edited_at')) {
            Schema::table('phr_medications', function (Blueprint $table): void {
                $table->timestamp('edited_at')->nullable();
            });
        }
        DB::table('phr_medications')
            ->where('import_source', 'phr-fill')
            ->whereNull('edited_at')
            ->whereNotNull('updated_at')
            ->whereNotNull('created_at')
            ->whereColumn('updated_at', '>', 'created_at')
            ->update(['edited_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('phr_medications', 'edited_at')) {
            Schema::table('phr_medications', function (Blueprint $table): void {
                $table->dropColumn('edited_at');
            });
        }
        foreach (self::TABLES as $name) {
            if (Schema::hasColumn($name, 'deletion_id')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->dropColumn('deletion_id');
                });
            }
        }
    }
};
