<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A person's health goals: a measurement (a lab test, weight, blood pressure or anything else
 * logged as a vital) and the target they want for it, with what they are doing about it.
 *
 * No reading and no progress is stored: both are read from the lab results and vitals each
 * time, so a goal can never disagree with the record.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phr_goals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->string('measure', 16);
            // The lab catalog's key, for a lab test only.
            $table->string('analyte', 64)->nullable();
            // What the goal is called; for anything else logged as a vital, the vital's name.
            $table->string('name', 120);
            $table->string('unit', 50)->nullable();
            $table->string('direction', 8);
            $table->decimal('target_low', 18, 6)->nullable();
            $table->decimal('target_high', 18, 6)->nullable();
            // Blood pressure's second number.
            $table->decimal('target_secondary', 18, 6)->nullable();
            // Whom the target was set with; null for a person's own goal.
            $table->string('clinician_name', 255)->nullable();
            $table->date('set_on');
            $table->date('target_date')->nullable();
            $table->string('recheck_every', 16)->nullable();
            $table->string('status', 16)->default('active');
            $table->date('finished_on')->nullable();
            $table->text('visit_note')->nullable();
            $table->timestamps();

            $table->foreign('patient_id', 'phr_goals_patient_fk')->references('id')->on('phr_patients')->cascadeOnDelete();
            $table->foreign('created_by_user_id', 'phr_goals_creator_fk')->references('id')->on('users')->nullOnDelete();
            $table->index(['patient_id', 'status'], 'phr_goals_patient_status_ix');
        });

        Schema::create('phr_goal_plan_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->unsignedBigInteger('goal_id');
            $table->unsignedSmallInteger('position');
            // A medication of the patient's, or the person's own words.
            $table->unsignedBigInteger('medication_id')->nullable();
            $table->string('body', 500)->nullable();
            $table->timestamps();

            $table->foreign('patient_id', 'phr_goal_plan_patient_fk')->references('id')->on('phr_patients')->cascadeOnDelete();
            $table->foreign('goal_id', 'phr_goal_plan_goal_fk')->references('id')->on('phr_goals')->cascadeOnDelete();
            $table->foreign('medication_id', 'phr_goal_plan_med_fk')->references('id')->on('phr_medications')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phr_goal_plan_items');
        Schema::dropIfExists('phr_goals');
    }
};
