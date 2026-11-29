<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which soft-deleted records phr:deleted-records:purge removed for good (#469), by type and
 * id, so a later restore of one is refused with a reason rather than a bare 404. It names
 * the record, never its values: the record and its health data are gone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phr_purged_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->string('resource_type', 40);
            $table->unsignedBigInteger('record_id');
            $table->timestamp('deleted_at')->nullable();
            $table->timestamp('purged_at');

            $table->unique(['patient_id', 'resource_type', 'record_id'], 'phr_purged_records_record_uq');
            $table->foreign('patient_id', 'phr_purged_records_patient_fk')
                ->references('id')->on('phr_patients')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phr_purged_records');
    }
};
