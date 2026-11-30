<?php

namespace App\Http\Middleware;

use App\Models\PhrPatientAccessEvent;
use App\Services\PHR\Access\PhrPatientAccessRecorder;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records a person viewing a patient's records in the browser (#492). It runs on every route
 * of the `web` group and acts only on the patient-scoped reads named in ROUTES, once the
 * controller has authorized and answered the request (a 2xx). Files, exports and backups are
 * recorded where they are served (PhrDocumentController, PhrExportController,
 * PhrNativeBackupController), so they are not listed here.
 *
 * The connected-app API (/api/v1) is not in the `web` group, and a request carrying a bearer
 * token (a paired device on the respiratory-event routes) is not a person in the browser:
 * neither is recorded here.
 */
final class RecordPhrPatientAccess
{
    /**
     * Route name => [kind, resource type, the route parameter holding the resource id or null
     * for a list]. Every route takes the patient as {patient}. The review summary is left out:
     * it is the sidebar's count of what waits for review, read on every page, and shows no record.
     *
     * @var array<string, array{0: string, 1: string, 2: string|null}>
     */
    public const array ROUTES = [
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
        'phr.patients.immunizations.index' => [PhrPatientAccessEvent::VIEWED, 'immunizations', null],
        'phr.patients.immunizations.show' => [PhrPatientAccessEvent::VIEWED, 'immunizations', 'immunization'],
        'phr.patients.lab-results.index' => [PhrPatientAccessEvent::VIEWED, 'lab-results', null],
        'phr.patients.lab-results.show' => [PhrPatientAccessEvent::VIEWED, 'lab-results', 'labResult'],
        'phr.patients.labs.show' => [PhrPatientAccessEvent::VIEWED, 'lab-results', 'labResult'],
        'phr.patients.medication-fills.index' => [PhrPatientAccessEvent::VIEWED, 'medication-fills', null],
        'phr.patients.medication-fills.show' => [PhrPatientAccessEvent::VIEWED, 'medication-fills', 'fill'],
        'phr.patients.medication-transitions.index' => [PhrPatientAccessEvent::VIEWED, 'medication-transitions', null],
        'phr.patients.medication-transitions.show' => [PhrPatientAccessEvent::VIEWED, 'medication-transitions', 'transition'],
        'phr.patients.medications.index' => [PhrPatientAccessEvent::VIEWED, 'medications', null],
        'phr.patients.medications.show' => [PhrPatientAccessEvent::VIEWED, 'medications', 'medication'],
        'phr.patients.medications.fills' => [PhrPatientAccessEvent::VIEWED, 'medications', 'medication'],
        'phr.patients.office-visits.index' => [PhrPatientAccessEvent::VIEWED, 'office-visits', null],
        'phr.patients.office-visits.show' => [PhrPatientAccessEvent::VIEWED, 'office-visits', 'visit'],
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

    public function __construct(private PhrPatientAccessRecorder $recorder) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $route = $request->route();
        $name = $route instanceof Route ? $route->getName() : null;
        if ($name === null || ! isset(self::ROUTES[$name]) || ! $response->isSuccessful() || $request->bearerToken() !== null) {
            return $response;
        }
        $patient = self::id($route->parameter('patient'));
        $user = $request->user();
        if ($patient === null || $user === null) {
            return $response;
        }

        [$kind, $type, $parameter] = self::ROUTES[$name];
        $this->recorder->record((int) $user->getAuthIdentifier(), $patient, $kind, $type, $parameter === null ? null : self::id($route->parameter($parameter)));

        return $response;
    }

    private static function id(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }
}
