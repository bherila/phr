<?php

namespace App\GenAiProcessor\Services;

use App\GenAiProcessor\Models\GenAiImportJob;
use App\Models\PhrDocument;
use App\Models\PhrPatient;
use App\Models\PhrPatientUserAccess;
use App\Models\User;
use App\Services\PHR\Access\PhrPatientAccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Throwable;

/**
 * Whether an import may still act for the person who started it.
 *
 * An import can wait in a queue, or until the next day once the quota is spent, and what
 * allowed it can end meanwhile: the account can no longer sign in, the document was
 * deleted, or the patient write grant was revoked. Both execution modes ask here before
 * the document leaves PHR ({@see self::assertCurrent()}) and again before results are
 * written ({@see self::lockCurrent()}).
 *
 * Only a permanent loss is reported as PhrImportAuthorizationLost. A database failure
 * raised while checking propagates unchanged.
 */
final readonly class PhrImportSourceAuthorization
{
    public function __construct(private PhrPatientAccessService $patientAccess) {}

    /** @throws PhrImportAuthorizationLost */
    public function assertCurrent(GenAiImportJob $job): User
    {
        $user = $job->user;
        if (! $user instanceof User || ! $user->canLogin()) {
            throw self::ownerUnavailable();
        }
        $document = $job->sourceDocument()->whereNull('deleted_at')->first();
        if (! $document instanceof PhrDocument) {
            throw self::documentUnavailable();
        }
        try {
            $this->patientAccess->writablePatient((int) $document->patient_id, (int) $user->id);
        } catch (AuthorizationException|ModelNotFoundException $exception) {
            // The grant was downgraded, revoked, or the patient itself is gone.
            throw self::grantUnavailable($exception);
        }

        return $user;
    }

    /**
     * The same question inside the transaction that writes the results, whose locks on the
     * user and the job the caller already holds. The patient is locked first, as revoking a
     * grant and deleting a patient do, so neither can pass between this check and the commit.
     *
     * Every row decided on is read with a lock. An ordinary read returns the transaction's
     * REPEATABLE READ snapshot, which can predate a revocation this call waited for.
     *
     * @throws PhrImportAuthorizationLost
     */
    public function lockCurrent(GenAiImportJob $job, User $lockedUser): void
    {
        if (! $lockedUser->canLogin()) {
            throw self::ownerUnavailable();
        }
        // Only names the patient to lock; the locked document read below decides.
        $patientId = $job->sourceDocument()->whereNull('deleted_at')->value('patient_id');
        if ($patientId === null) {
            throw self::documentUnavailable();
        }
        $patient = PhrPatient::query()->whereKey($patientId)->lockForUpdate()->first();
        if (! $patient instanceof PhrPatient) {
            throw self::grantUnavailable();
        }
        $document = $job->sourceDocument()
            ->where('patient_id', $patient->id)
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->first();
        if (! $document instanceof PhrDocument) {
            throw self::documentUnavailable();
        }
        if ((int) $patient->owner_user_id === (int) $lockedUser->id) {
            return;
        }
        $grant = PhrPatientUserAccess::query()
            ->where('patient_id', $patient->id)
            ->where('user_id', $lockedUser->id)
            ->whereIn('access_level', [PhrPatientUserAccess::LEVEL_OWNER, PhrPatientUserAccess::LEVEL_MANAGER])
            ->lockForUpdate()
            ->first();
        if (! $grant instanceof PhrPatientUserAccess) {
            throw self::grantUnavailable();
        }
    }

    private static function ownerUnavailable(): PhrImportAuthorizationLost
    {
        return new PhrImportAuthorizationLost(PhrImportAuthorizationLost::OWNER_UNAVAILABLE, 'The import owner can no longer sign in.');
    }

    private static function documentUnavailable(): PhrImportAuthorizationLost
    {
        return new PhrImportAuthorizationLost(PhrImportAuthorizationLost::SOURCE_DOCUMENT_UNAVAILABLE, 'The source document is no longer available.');
    }

    private static function grantUnavailable(?Throwable $previous = null): PhrImportAuthorizationLost
    {
        return new PhrImportAuthorizationLost(
            PhrImportAuthorizationLost::PATIENT_GRANT_UNAVAILABLE,
            'The patient write grant for the source document is no longer available.',
            previous: $previous,
        );
    }
}
