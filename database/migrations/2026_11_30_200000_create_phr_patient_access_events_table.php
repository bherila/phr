<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who opened a shared patient's records in PHR (#492): which person, what they did (viewed
 * a list or a record, opened or downloaded a file, exported, backed up), the type and id of
 * what they opened where there is one, and when. Nothing of the request: no content, no
 * address, no user agent. Connected apps have their own audit and are not recorded here.
 *
 * One row stands for repeats within a short window: dedup_key names the person, patient,
 * kind, resource and window, so concurrent requests for the same thing write one row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phr_patient_access_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            // Null once the person's account is deleted: the access still happened.
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('kind', 16);
            $table->string('resource_type', 40)->nullable();
            $table->unsignedBigInteger('resource_id')->nullable();
            $table->timestamp('occurred_at');
            $table->char('dedup_key', 64);

            $table->unique(['dedup_key'], 'phr_access_events_dedup_uq');
            $table->index(['patient_id', 'occurred_at'], 'phr_access_events_patient_time_idx');
            $table->index(['patient_id', 'user_id', 'kind', 'occurred_at'], 'phr_access_events_person_idx');
            $table->index(['occurred_at'], 'phr_access_events_time_idx');
            $table->foreign('patient_id', 'phr_access_events_patient_fk')
                ->references('id')->on('phr_patients')->cascadeOnDelete();
            $table->foreign('user_id', 'phr_access_events_user_fk')
                ->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phr_patient_access_events');
    }
};
