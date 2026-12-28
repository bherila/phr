<?php

namespace App\Services\PHR\Access;

use App\Http\Middleware\AuthenticateWebOrMcpRequest;
use App\Models\PhrPatient;
use App\Models\PhrPatientAccessEvent;
use App\Support\Logging\SafeLog;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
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
    /**
     * Route name => [kind, resource type, the route parameter holding the resource id or null
     * for a list]. Every route takes the patient as {patient}, and is a browser read, recorded by
     * RecordPhrPatientAccess, or by PhrPreloadBuilder when a page's first load inlines it. The
     * review summary is left out: it is the sidebar's count of what waits for review, read on
     * every page, and shows no record.
     *
     * @var array<string, array{0: string, 1: string, 2: string|null}>
     */
    public const array READ_ROUTES = [
        'phr.patients.show' => [PhrPatientAccessEvent::VIEWED, 'patient', null],
        'phr.patients.search' => [PhrPatientAccessEvent::VIEWED, 'search', null],
        'phr.patients.review.index' => [PhrPatientAccessEvent::VIEWED, 'review', null],
        'phr.patients.review.rejected' => [PhrPatientAccessEvent::VIEWED, 'review', null],
        'phr.patients.allergies.index' => [PhrPatientAccessEvent::VIEWED, 'allergies', null],
        'phr.patients.allergies.show' => [PhrPatientAccessEvent::VIEWED, 'allergies', 'allergy'],
        'phr.patients.conditions.index' => [PhrPatientAccessEvent::VIEWED, 'conditions', null],
        'phr.patients.conditions.show' => [PhrPatientAccessEvent::VIEWED, 'conditions', 'condition'],
        'phr.patients.documents.index' => [PhrPatientAccessEvent::VIEWED, 'documents', null],
        'phr.patients.documents.show' => [PhrPatientAccessEvent::VIEWED, 'documents', 'document'],
        'phr.patients.eobs.index' => [PhrPatientAccessEvent::VIEWED, 'eobs', null],
        'phr.eobs.show' => [PhrPatientAccessEvent::VIEWED, 'eobs', 'eob'],
        'phr.patients.episodes.index' => [PhrPatientAccessEvent::VIEWED, 'episodes', null],
        'phr.patients.episodes.show' => [PhrPatientAccessEvent::VIEWED, 'episodes', 'episode'],
        'phr.patients.health-logs.index' => [PhrPatientAccessEvent::VIEWED, 'health-logs', null],
        'phr.patients.health-logs.show' => [PhrPatientAccessEvent::VIEWED, 'health-logs', 'healthLog'],
        'phr.patients.health-logs.entries.index' => [PhrPatientAccessEvent::VIEWED, 'health-logs', 'healthLog'],
        'phr.patients.health-logs.entries.show' => [PhrPatientAccessEvent::VIEWED, 'health-log-entries', 'entry'],
        // A goal shows the readings it follows, and the choices for one what the record measures.
        'phr.patients.goals.index' => [PhrPatientAccessEvent::VIEWED, 'goals', null],
        'phr.patients.goals.choices' => [PhrPatientAccessEvent::VIEWED, 'goals', null],
        'phr.patients.goals.show' => [PhrPatientAccessEvent::VIEWED, 'goals', 'goal'],
        'phr.patients.immunizations.index' => [PhrPatientAccessEvent::VIEWED, 'immunizations', null],
        'phr.patients.immunizations.show' => [PhrPatientAccessEvent::VIEWED, 'immunizations', 'immunization'],
        'phr.patients.lab-results.index' => [PhrPatientAccessEvent::VIEWED, 'lab-results', null],
        'phr.patients.lab-results.show' => [PhrPatientAccessEvent::VIEWED, 'lab-results', 'labResult'],
        'phr.patients.labs.show' => [PhrPatientAccessEvent::VIEWED, 'lab-results', 'labResult'],
        // One test over time, and a panel across dates: every result of the patient's is read for them.
        'phr.patients.lab-trends.index' => [PhrPatientAccessEvent::VIEWED, 'lab-results', null],
        'phr.patients.lab-trends.show' => [PhrPatientAccessEvent::VIEWED, 'lab-results', null],
        'phr.patients.lab-panels.show' => [PhrPatientAccessEvent::VIEWED, 'lab-results', null],
        'phr.patients.medication-fills.index' => [PhrPatientAccessEvent::VIEWED, 'medication-fills', null],
        'phr.patients.medication-fills.show' => [PhrPatientAccessEvent::VIEWED, 'medication-fills', 'fill'],
        'phr.patients.medication-transitions.index' => [PhrPatientAccessEvent::VIEWED, 'medication-transitions', null],
        'phr.patients.medication-transitions.show' => [PhrPatientAccessEvent::VIEWED, 'medication-transitions', 'transition'],
        'phr.patients.medications.index' => [PhrPatientAccessEvent::VIEWED, 'medications', null],
        'phr.patients.medications.show' => [PhrPatientAccessEvent::VIEWED, 'medications', 'medication'],
        'phr.patients.medications.fills' => [PhrPatientAccessEvent::VIEWED, 'medications', 'medication'],
        'phr.patients.office-visits.index' => [PhrPatientAccessEvent::VIEWED, 'office-visits', null],
        'phr.patients.office-visits.show' => [PhrPatientAccessEvent::VIEWED, 'office-visits', 'visit'],
        // The Upcoming panel (#491): refills computed from the patient's fills and medications.
        'phr.patients.reminders.index' => [PhrPatientAccessEvent::VIEWED, 'reminders', null],
        'phr.patients.procedures.index' => [PhrPatientAccessEvent::VIEWED, 'procedures', null],
        'phr.patients.procedures.show' => [PhrPatientAccessEvent::VIEWED, 'procedures', 'procedure'],
        'phr.patients.vitals.index' => [PhrPatientAccessEvent::VIEWED, 'vitals', null],
        'phr.patients.vitals.trend' => [PhrPatientAccessEvent::VIEWED, 'vitals', null],
        'phr.patients.vitals.show' => [PhrPatientAccessEvent::VIEWED, 'vitals', 'vital'],
        'phr.respiratory-events.index' => [PhrPatientAccessEvent::VIEWED, 'respiratory-events', null],
        'phr.respiratory-events.summary' => [PhrPatientAccessEvent::VIEWED, 'respiratory-events', null],
        // Imaging: opening a study in the viewer or the 3D explorer reads the study; its
        // instance files are fetched one by one by the viewer and are not listed.
        'phr.patients.dicom.studies.index' => [PhrPatientAccessEvent::VIEWED, 'dicom-studies', null],
        'phr.patients.dicom.studies.show' => [PhrPatientAccessEvent::VIEWED, 'dicom-studies', 'study'],
        'phr.patients.dicom.studies.viewer-json' => [PhrPatientAccessEvent::VIEWED, 'dicom-studies', 'study'],
        'phr.patients.dicom.series.volume-manifest' => [PhrPatientAccessEvent::VIEWED, 'dicom-series', 'series'],
        'phr.patients.dicom.studies.download' => [PhrPatientAccessEvent::DOWNLOADED, 'dicom-studies', 'study'],
    ];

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

    /**
     * A browser read of a route in READ_ROUTES, answered with a 2xx: the one place that maps a
     * request to the access it records, for the middleware and for a page's preloaded reads.
     * A request a device or MCP token authenticated (AuthenticateWebOrMcpRequest) is not a
     * person in the browser and records nothing; a bearer header alone changes nothing.
     */
    public function recordRead(Request $request, Response $response): void
    {
        try {
            $route = $request->route();
            $name = $route instanceof Route ? $route->getName() : null;
            if ($name === null || ! isset(self::READ_ROUTES[$name]) || ! $response->isSuccessful()
                || $request->attributes->get(AuthenticateWebOrMcpRequest::AUTHENTICATED_BY_TOKEN) === true) {
                return;
            }
            $patient = self::routeId($route->parameter('patient'));
            $user = $request->user();
            if ($patient === null || $user === null) {
                return;
            }
            [$kind, $type, $parameter] = self::READ_ROUTES[$name];
            $this->record((int) $user->getAuthIdentifier(), $patient, $kind, $type, $parameter === null ? null : self::routeId($route->parameter($parameter)));
        } catch (Throwable $exception) {
            $this->failed($exception);
        }
    }

    private static function routeId(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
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
