<?php

use App\Http\Controllers\DevicePairingController;
use App\Http\Controllers\OAuthLoginController;
use App\Http\Controllers\OhifViewerController;
use App\Http\Controllers\PHR\EobPageController;
use App\Http\Controllers\PHR\PageController as PHRPageController;
use App\Http\Controllers\PHR\PhrDocumentController;
use App\Http\Controllers\PHR\PhrExportController;
use App\Http\Controllers\PHR\PhrNativeBackupController;
use App\Http\Controllers\UptimeController;
use BWH\Auth\OAuth\Server\AgentOAuthServer;
use Illuminate\Support\Facades\Route;

// Discovery documents and public self-registration, from the agent OAuth preset:
// one RFC 9728 document per protected resource, each only at the path-inserted
// URL of its own identifier (/.well-known/oauth-protected-resource/api/v1 and
// .../api/v1/mcp), so no other path may describe either resource. Registration
// runs the `oauth-dynamic-registration` group (bootstrap/app.php): its own rate
// limit, and no first-party-only scope in the catalog a client can register for.
AgentOAuthServer::routes(registrationThrottle: 'oauth-dynamic-registration');

Route::get('/login', [OAuthLoginController::class, 'login'])->name('login');

Route::get('/oauth/redirect', [OAuthLoginController::class, 'redirect'])
    ->middleware('throttle:20,1')
    ->name('oauth.redirect');
Route::get('/oauth/callback', [OAuthLoginController::class, 'callback'])
    ->middleware('throttle:20,1')
    ->name('oauth.callback');
Route::post('/logout', [OAuthLoginController::class, 'logout'])
    ->middleware('throttle:20,1,logout')
    ->name('logout');
Route::redirect('/', '/phr');

Route::middleware('auth')->group(function (): void {
    Route::get('/uptime', UptimeController::class)->name('uptime');
    Route::get('/eobs/{public_id}', [EobPageController::class, 'resolve'])->name('phr.eobs.resolve');
    Route::get('/phr/patient/{patient}/eobs/{eob}', [EobPageController::class, 'show'])
        ->whereNumber(['patient', 'eob'])
        ->name('phr.eobs.show');

    /*
     * Browser-approved device pairing for the Sinus Sentinel Mac app (see
     * DevicePairingController). GET renders the approve/deny page; the app
     * never sees this page itself, only the sinussentinel://paired redirect
     * these POSTs produce.
     */
    Route::get('/device-pairing', [DevicePairingController::class, 'show'])->name('device-pairing.show');
    Route::post('/device-pairing/approve', [DevicePairingController::class, 'approve'])->name('device-pairing.approve');
    Route::post('/device-pairing/deny', [DevicePairingController::class, 'deny'])->name('device-pairing.deny');
    Route::get('/phr', [PHRPageController::class, 'index'])->name('phr.index');
    Route::get('/phr/patients', [PHRPageController::class, 'patients'])->name('phr.patients');
    // Adding and editing patients moved onto Patients; old links and bookmarks land there.
    Route::redirect('/phr/patients/manage', '/phr/patients')->name('phr.patients.manage');
    Route::get('/phr/imports', [PHRPageController::class, 'imports'])->name('phr.imports');
    Route::get('/phr/config', [PHRPageController::class, 'config'])->name('phr.config');
    Route::get('/phr/data-hub', [PHRPageController::class, 'dataHub'])->name('phr.data-hub');
    Route::get('/phr/patient/{patient}', [PHRPageController::class, 'patient'])
        ->whereNumber('patient')
        ->name('phr.patient');
    Route::get('/phr/patient/{patient}/imaging/series/{series}/explore-3d', [PHRPageController::class, 'explore3d'])
        ->whereNumber(['patient', 'series'])
        ->name('phr.imaging.explore-3d');
    // Deep links into the patient shell (/phr/patient/{id}/{page}[/…]); the client routes the
    // rest. Registered after the more specific patient routes above so those still win.
    Route::get('/phr/patient/{patient}/{page}/{rest?}', [PHRPageController::class, 'patient'])
        ->whereNumber('patient')
        ->whereIn('page', PHRPageController::PATIENT_PAGES)
        ->where('rest', '.*')
        ->name('phr.patient.page');

    /*
     * Static OHIF Viewer bundle (public/ohif/, uploaded out of band — see
     * OhifViewerController). The imaging UI opens /ohif/viewer/dicomjson?url=…
     * in a new tab, and that manifest URL is an authenticated /api/phr/ route,
     * so the viewer is useless without a session. Keeping the entrypoint behind
     * `auth` means an expired session lands on the identity provider and comes
     * back to the viewer URL via redirect()->intended(), instead of rendering a
     * viewer shell that then fails to load any images.
     */
    Route::get('/ohif', OhifViewerController::class)->name('ohif.index');
    Route::get('/ohif/viewer/{path?}', OhifViewerController::class)
        ->where('path', '.*')
        ->name('ohif.viewer');
});

Route::middleware(['auth', 'signed'])->group(function (): void {
    Route::get('/phr/documents/{document}/download', [PhrDocumentController::class, 'download'])
        ->whereNumber('document')
        ->name('phr.documents.download');
    Route::get('/phr/exports/{export}/download', [PhrExportController::class, 'download'])
        ->whereNumber('export')
        ->name('phr.exports.download');
    Route::get('/phr/native-backups/{backup}/download', [PhrNativeBackupController::class, 'download'])
        ->whereNumber('backup')
        ->name('phr.native-backups.download');
});
