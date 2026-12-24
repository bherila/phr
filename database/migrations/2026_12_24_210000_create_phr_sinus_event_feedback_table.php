<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sinus Sentinel's canonical feedback on a respiratory event (bherila/sinus-sentinel#21):
 * one document per event, saying whether the person confirmed it, corrected it, called it
 * a false detection, or took their answer back, with the event's retained embedding.
 *
 * The event itself is the key: (patient, client_event_uuid) is already unique on
 * phr_respiratory_events, so the document names the event row rather than repeating the
 * uuid, cannot exist without it, and goes when it goes.
 *
 * `feedback_updated_at` is text, not a date-time: exactly `YYYY-MM-DDTHH:MM:SS.ffffffZ`.
 * Devices and server decide last-write-wins by comparing it byte for byte, so it must come
 * back exactly as it was sent. A date-time column keeps microseconds on some engines and
 * not on others, and Eloquent writes whole seconds to all of them.
 *
 * `embedding` holds the device's little-endian f32 bytes, as in phr_sinus_enrollments.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phr_sinus_event_feedback', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('phr_patient_id');
            $table->unsignedBigInteger('respiratory_event_id');
            $table->string('state', 16);
            $table->string('target_class', 32)->nullable();
            $table->binary('embedding', length: 16384)->nullable();
            $table->unsignedSmallInteger('embedding_dim')->nullable();
            $table->string('model_version', 64)->nullable();
            $table->float('peak_dbfs')->nullable();
            $table->float('mean_dbfs')->nullable();
            $table->float('noise_floor_dbfs')->nullable();
            $table->string('capture_device_id', 64)->nullable();
            $table->string('actor_device_id', 64);
            $table->string('feedback_updated_at', 27);
            $table->unsignedInteger('server_revision');
            $table->timestamps();

            $table->foreign('phr_patient_id', 'phr_sinus_fb_patient_fk')
                ->references('id')->on('phr_patients')->cascadeOnDelete();
            $table->foreign('respiratory_event_id', 'phr_sinus_fb_event_fk')
                ->references('id')->on('phr_respiratory_events')->cascadeOnDelete();

            $table->unique('respiratory_event_id', 'phr_sinus_fb_event_uq');
            $table->index('phr_patient_id', 'phr_sinus_fb_patient_ix');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phr_sinus_event_feedback');
    }
};
