<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a person did with an upcoming item (#491): snoozed it until a date, or dismissed it.
 * The items themselves are computed from the record each time they are read and never
 * stored; a row names one by its stable key (for a refill, the fill it follows from) and
 * holds no clinical value, so dismissing an item never changes the record it came from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phr_reminder_states', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->string('item_key', 64);
            $table->string('status', 16);
            $table->date('snoozed_until')->nullable();
            $table->timestamps();

            $table->unique(['patient_id', 'item_key'], 'phr_reminder_states_item_uq');
            $table->foreign('patient_id', 'phr_reminder_states_patient_fk')
                ->references('id')->on('phr_patients')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phr_reminder_states');
    }
};
