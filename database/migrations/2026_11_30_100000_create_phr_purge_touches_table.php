<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which standing rows phr:deleted-records:purge changed when it removed a record (#480),
 * and how: an EOB whose source document it purged, a fill whose document evidence it
 * purged. Each such row only moves its updated_at (an EOB's cleared source is its foreign
 * key's doing), so a row names its table and id and the updated_at it had before and after,
 * never a value the record holds. A native restore discounts exactly that change, and only
 * while the row still has the updated_at the purge left: any later write moves it again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phr_purge_touches', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->string('record_table', 64);
            $table->unsignedBigInteger('record_id');
            // What the purge removed, by the type and id phr_purged_records names it with.
            $table->string('purged_resource_type', 40);
            $table->unsignedBigInteger('purged_record_id');
            $table->timestamp('updated_at_before')->nullable();
            $table->timestamp('updated_at_after');

            $table->index(['patient_id', 'record_table', 'record_id'], 'phr_purge_touches_record_idx');
            $table->foreign('patient_id', 'phr_purge_touches_patient_fk')
                ->references('id')->on('phr_patients')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phr_purge_touches');
    }
};
