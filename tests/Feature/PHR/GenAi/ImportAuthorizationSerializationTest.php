<?php

namespace Tests\Feature\PHR\GenAi;

use App\GenAiProcessor\Services\PhrImportAuthorizationLost;
use App\GenAiProcessor\Services\PhrImportProposalApplicationService;
use App\Models\PhrPatientUserAccess;
use App\Services\PHR\DataHub\PhrPatientArtifactWriteGuard;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsApiImports;
use Tests\Support\Database\UsesSecondConnection;
use Tests\TestCase;

/**
 * Revoking a grant and keeping an import's results take turns. These need real row locks, so
 * they run on MariaDB and PostgreSQL only; ImportAuthorizationRecheckTest covers the check
 * itself on every driver.
 */
final class ImportAuthorizationSerializationTest extends TestCase
{
    use BuildsApiImports;
    use UsesSecondConnection;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
    }

    public function test_a_revocation_waits_while_the_results_are_written(): void
    {
        [$uploader, $patient, , $job] = $this->sharedApiImport();
        $job->update(['status' => 'processing']);

        $revoke = null;
        $pause = $this->pauseAfter(
            static fn (string $sql): bool => preg_match('/^select .* from "phr_patient_user_access" where .* for update$/', $sql) === 1,
            function () use ($uploader, $patient, &$revoke): void {
                $revoke = $this->runOnSecondConnection(fn () => $this->revoke((int) $patient->id, (int) $uploader->id));
            },
        );

        $created = app(PhrImportProposalApplicationService::class)->applyApiResult($job->id, $this->importAnswer());

        $this->assertPaused($pause);
        $this->assertNotNull($revoke);
        $this->assertWaitedForLock($revoke, 'The grant cannot be revoked while the results it allows are written.');
        $this->assertSame(1, $created);
        $this->assertSame('parsed', $job->refresh()->status);
    }

    /**
     * The revocation commits after the write's transaction has read something without a lock,
     * so an ordinary read of the grant would still return the row it removed.
     */
    public function test_a_revocation_committed_during_the_write_is_seen_by_it(): void
    {
        [$uploader, $patient, , $job] = $this->sharedApiImport();
        $job->update(['status' => 'processing']);

        $revoke = null;
        $pause = $this->pauseAfter(
            static fn (string $sql): bool => str_contains($sql, 'from "phr_documents"') && ! str_ends_with($sql, 'for update'),
            function () use ($uploader, $patient, &$revoke): void {
                $revoke = $this->runOnSecondConnection(fn () => $this->revoke((int) $patient->id, (int) $uploader->id));
            },
        );

        try {
            app(PhrImportProposalApplicationService::class)->applyApiResult($job->id, $this->importAnswer());
            $this->fail('Results were written on a grant already revoked.');
        } catch (PhrImportAuthorizationLost $lost) {
            $this->assertSame(PhrImportAuthorizationLost::PATIENT_GRANT_UNAVAILABLE, $lost->reasonCode);
        }

        $this->assertPaused($pause);
        $this->assertNull($revoke?->error);
        $this->assertSame(0, $job->results()->count());
        $this->assertSame('processing', $job->refresh()->status);
    }

    /** What PatientAccessController::destroy() does. */
    private function revoke(int $patientId, int $userId): void
    {
        app(PhrPatientArtifactWriteGuard::class)->run($patientId, static fn () => PhrPatientUserAccess::query()
            ->where('patient_id', $patientId)->where('user_id', $userId)->sole()->delete());
    }
}
