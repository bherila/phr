<?php

namespace App\Http\Middleware;

use App\Services\PHR\Access\PhrPatientAccessRecorder;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records a person viewing a patient's records in the browser (#492). It runs on every route
 * of the `web` group and acts only on the patient-scoped reads named in
 * PhrPatientAccessRecorder::READ_ROUTES, once the controller has authorized and answered the
 * request (a 2xx). A page's first load inlines some of those reads without route middleware;
 * PhrPreloadBuilder records them through the same PhrPatientAccessRecorder::recordRead().
 * Files, exports and backups are recorded where they are served (PhrDocumentController,
 * PhrExportController, PhrNativeBackupController).
 *
 * The connected-app API (/api/v1) is not in the `web` group, and a request a paired device
 * authenticated with its token (AuthenticateWebOrMcpRequest) is not a person in the browser:
 * neither is recorded here.
 */
final class RecordPhrPatientAccess
{
    public function __construct(private PhrPatientAccessRecorder $recorder) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $this->recorder->recordRead($request, $response);

        return $response;
    }
}
