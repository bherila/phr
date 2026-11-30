<?php

namespace App\Services\PHR\Access;

use App\Models\PhrPatient;
use App\Models\PhrPatientAccessEvent;
use App\Support\Logging\SafeLog;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Records a person opening a patient's records in PHR (#492), for the patient's History page.
 * Called after the request was authorized and answered, from the browser routes only:
 * connected apps are audited on their own (AgentApiAudit, the change log), so their requests
 * never reach here.
 *
 * - The owner's own access is recorded only once the patient is shared with someone else,
 *   so a patient nobody else can open has no access history.
 * - Repeats of the same access (person, patient, kind, resource) within the window are one
 *   row. A sliding check skips sequential repeats; a unique key per window keeps concurrent
 *   requests from writing two.
 * - It never fails the request: a failure is logged without its message and dropped.
 */
class PhrPatientAccessRecorder
{
    public static function retentionDays(): int
    {
        return max(1, (int) config('phr.access_event_retention_days', 365));
    }

    public static function windowMinutes(): int
    {
        return max(1, (int) config('phr.access_event_dedup_minutes', 10));
    }

    public function record(?int $userId, PhrPatient|int $patient, string $kind, ?string $resourceType = null, ?int $resourceId = null): void
    {
        try {
            if ($userId === null || $userId <= 0 || ! in_array($kind, PhrPatientAccessEvent::KINDS, true)) {
                return;
            }
            // After the caller's transaction commits, so a rolled-back request records nothing and
            // a failure here can never abort the caller's transaction.
            DB::afterCommit(function () use ($userId, $patient, $kind, $resourceType, $resourceId): void {
                try {
                    // A savepoint inside any surrounding transaction: on PostgreSQL a failed
                    // statement would otherwise abort it.
                    DB::transaction(fn () => $this->write($userId, $patient, $kind, $resourceType, $resourceId));
                } catch (Throwable $exception) {
                    $this->failed($exception);
                }
            });
        } catch (Throwable $exception) {
            $this->failed($exception);
        }
    }

    private function write(int $userId, PhrPatient|int $patient, string $kind, ?string $resourceType, ?int $resourceId): void
    {
        $patientId = $patient instanceof PhrPatient ? (int) $patient->id : $patient;
        if ($patientId <= 0) {
            return;
        }
        // Someone other than this person can open the patient: its owner, or anyone it is
        // shared with. Otherwise this is an owner nobody shares with, and nothing is recorded.
        // One read, and none at all when the caller resolved the patient and is not its owner.
        $shared = $patient instanceof PhrPatient && (int) $patient->owner_user_id !== $userId
            || DB::table('phr_patients')->where('id', $patientId)
                ->where(static fn (Builder $query) => $query->where('owner_user_id', '<>', $userId)
                    ->orWhereExists(static fn (Builder $grants) => $grants->selectRaw('1')->from('phr_patient_user_access')
                        ->whereColumn('phr_patient_user_access.patient_id', 'phr_patients.id')
                        ->where('phr_patient_user_access.user_id', '<>', $userId)))
                ->exists();
        if (! $shared) {
            return;
        }

        $now = now();
        $recent = PhrPatientAccessEvent::query()
            ->where('patient_id', $patientId)
            ->where('user_id', $userId)
            ->where('kind', $kind)
            ->where('occurred_at', '>=', $now->copy()->subMinutes(self::windowMinutes()));
        $resourceType === null ? $recent->whereNull('resource_type') : $recent->where('resource_type', $resourceType);
        $resourceId === null ? $recent->whereNull('resource_id') : $recent->where('resource_id', $resourceId);
        if ($recent->exists()) {
            return;
        }

        DB::table('phr_patient_access_events')->insertOrIgnore([
            'patient_id' => $patientId,
            'user_id' => $userId,
            'kind' => $kind,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'occurred_at' => $now,
            'dedup_key' => self::dedupKey($userId, $patientId, $kind, $resourceType, $resourceId, $now),
        ]);
    }

    /** One access in the window that holds this instant: another write of it is ignored. */
    public static function dedupKey(int $userId, int $patientId, string $kind, ?string $resourceType, ?int $resourceId, CarbonInterface $at): string
    {
        $bucket = intdiv($at->getTimestamp(), self::windowMinutes() * 60);

        return hash('sha256', implode('|', [$userId, $patientId, $kind, $resourceType ?? '', $resourceId ?? '', $bucket]));
    }

    private function failed(Throwable $exception): void
    {
        SafeLog::warning('phr.access_event.record_failed', ['exception' => $exception::class]);
    }
}
