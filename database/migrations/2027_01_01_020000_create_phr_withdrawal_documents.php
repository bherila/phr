<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phr_withdrawal_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('patient_id')->constrained('phr_patients')->cascadeOnDelete();
            $table->foreignId('document_id')->constrained('phr_documents')->cascadeOnDelete();
            // Each link has one typed target. Both ends can be remapped on native restore.
            foreach ([
                'lab_result_id' => 'phr_lab_results',
                'vital_id' => 'phr_patient_vitals',
                'office_visit_id' => 'phr_office_visits',
                'medication_id' => 'phr_medications',
                'condition_id' => 'phr_conditions',
                'procedure_id' => 'phr_procedures',
                'immunization_id' => 'phr_immunizations',
                'allergy_id' => 'phr_allergies',
                'record_document_id' => 'phr_documents',
            ] as $column => $target) {
                $table->foreignId($column)->nullable()->constrained($target)->cascadeOnDelete();
                $table->unique(['document_id', $column], 'phr_withdrawal_'.$column.'_unique');
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phr_withdrawal_documents');
    }
};
