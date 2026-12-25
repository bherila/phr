<?php

namespace Tests\Support;

use App\GenAiProcessor\Models\GenAiImportJob;
use App\Models\PhrDocument;
use App\Models\PhrPatient;
use App\Models\PhrPatientUserAccess;
use App\Models\User;
use App\Models\UserAiConfiguration;
use Closure;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/** A document import on the built-in AI path, started by someone the patient is shared with. */
trait BuildsApiImports
{
    /** @return array{User, PhrPatient, PhrDocument, GenAiImportJob} the uploader, a manager who does not own the patient, first */
    protected function sharedApiImport(): array
    {
        $owner = User::factory()->create(['user_role' => 'user']);
        $uploader = User::factory()->create([
            'user_role' => 'user',
            'genai_execution_mode' => GenAiImportJob::EXECUTION_API, 'genai_execution_mode_chosen_at' => now(),
        ]);
        UserAiConfiguration::query()->create([
            'user_id' => $uploader->id, 'name' => 'Synthetic provider', 'provider' => 'anthropic',
            'api_key' => 'synthetic-key', 'model' => 'synthetic-model', 'is_active' => true,
        ]);
        $patient = PhrPatient::query()->create([
            'owner_user_id' => $owner->id, 'display_name' => 'Synthetic Shared Patient', 'relationship' => 'self',
        ]);
        PhrPatientUserAccess::query()->create([
            'patient_id' => $patient->id, 'user_id' => $uploader->id, 'access_level' => PhrPatientUserAccess::LEVEL_MANAGER,
            'granted_by_user_id' => $owner->id, 'granted_at' => now(),
        ]);
        $bytes = "%PDF-1.4\nSynthetic shared document\n%%EOF\n";
        $path = 'genai-import/'.$uploader->id.'/shared.pdf';
        Storage::disk('s3')->put($path, $bytes);
        $document = PhrDocument::query()->create([
            'patient_id' => $patient->id, 'user_id' => $owner->id, 'uploaded_by_user_id' => $uploader->id,
            'title' => 'Synthetic shared document', 'document_type' => 'lab_report', 'original_filename' => 'synthetic.pdf',
            'storage_disk' => PhrDocument::STORAGE_DISK, 'storage_path' => 'patients/'.$patient->id.'/documents/shared.pdf',
            'mime_type' => 'application/pdf', 'byte_size' => strlen($bytes), 'file_hash' => hash('sha256', $bytes), 'source' => 'manual_upload',
        ]);
        $job = GenAiImportJob::query()->create([
            'user_id' => $uploader->id, 'job_type' => 'phr_document', 'file_hash' => hash('sha256', $bytes),
            'original_filename' => 'synthetic.pdf', 's3_path' => $path, 'mime_type' => 'application/pdf', 'file_size_bytes' => strlen($bytes),
            'context_json' => json_encode(['patient_id' => $patient->id, 'document_id' => $document->id], JSON_THROW_ON_ERROR),
            'status' => 'pending', 'execution_mode' => GenAiImportJob::EXECUTION_API,
        ]);
        $document->update(['genai_job_id' => $job->id]);

        return [$uploader, $patient, $document, $job];
    }

    /** The provider answers with $answer, a valid import by default, after running $during. */
    protected function fakeImportProvider(?Closure $during = null, ?string $answer = null): void
    {
        $answer ??= json_encode($this->importAnswer(), JSON_THROW_ON_ERROR);
        Http::fake([
            'api.anthropic.com/v1/files*' => Http::response(['id' => 'file_synthetic']),
            'api.anthropic.com/v1/messages' => function () use ($during, $answer) {
                if ($during !== null) {
                    $during();
                }

                return Http::response([
                    'content' => [['type' => 'text', 'text' => $answer]],
                    'usage' => ['input_tokens' => 11, 'output_tokens' => 22],
                ]);
            },
        ]);
    }

    /** @return array<string, mixed> */
    protected function importAnswer(): array
    {
        return [
            'schema_version' => 'phr_pdf_bundle.v1',
            'source_document' => ['record_key' => 'synthetic-document', 'title' => 'Synthetic document', 'document_type' => 'lab_report', 'summary' => 'Synthetic summary'],
            'records' => ['lab_results' => [['record_key' => 'synthetic-analyte', 'analyte' => 'Synthetic analyte', 'value' => '1.0']]],
        ];
    }
}
