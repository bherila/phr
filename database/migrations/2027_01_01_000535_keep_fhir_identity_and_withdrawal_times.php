<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['phr_documents', 'phr_lab_results', 'phr_patient_vitals'] as $name) {
            Schema::table($name, static function (Blueprint $table): void {
                $table->text('fhir_identity')->nullable();
            });
        }
        // Documents and visits have no notes column to date an entered-in-error status.
        foreach (['phr_documents', 'phr_office_visits'] as $name) {
            Schema::table($name, static function (Blueprint $table): void {
                $table->dateTime('fhir_withdrawn_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['phr_documents', 'phr_lab_results', 'phr_patient_vitals'] as $name) {
            Schema::table($name, static function (Blueprint $table): void {
                $table->dropColumn('fhir_identity');
            });
        }
        foreach (['phr_documents', 'phr_office_visits'] as $name) {
            Schema::table($name, static function (Blueprint $table): void {
                $table->dropColumn('fhir_withdrawn_at');
            });
        }
    }
};
