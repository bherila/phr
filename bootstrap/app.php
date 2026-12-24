<?php

use App\Http\Middleware\AuditAgentApiRequest;
use App\Http\Middleware\AuthenticateBrowserSession;
use App\Http\Middleware\EnsureOAuthAuthorizationUserCanLogin;
use App\Http\Middleware\ExpectAnyOAuthResource;
use App\Http\Middleware\GenAiRestHttpSecurityMiddleware;
use App\Http\Middleware\RecordPhrPatientAccess;
use App\Http\Middleware\RestrictDynamicClientRegistrationScopes;
use App\Http\Middleware\ThrottleAgentApiAuthentication;
use Bherila\McpLaravelBridge\Http\McpHttpSecurityMiddleware;
use BWH\Auth\Http\Middleware\ExpectOAuthResource;
use BWH\Auth\Http\Middleware\RequireActiveProviderSession;
use BWH\Auth\OAuth\Server\OAuthProtectedResource;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

$cronMemoryLimit = getenv('PHR_CRON_MEMORY_LIMIT');
if (PHP_SAPI === 'cli'
    && is_string($cronMemoryLimit)
    && preg_match('/^[1-9][0-9]*[MG]$/i', $cronMemoryLimit) === 1
) {
    ini_set('memory_limit', strtoupper($cronMemoryLimit));
}

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Ends a browser session whose identity ended at the identity provider.
        // A no-op until BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED or a recorded
        // provider identity cutover turns enforcement on; bearer requests
        // carry no session user and are checked by the token repositories.
        $middleware->web(append: [AuthenticateBrowserSession::class, RequireActiveProviderSession::class]);
        // Who viewed a shared patient's records in the browser (#492): a no-op on every route
        // but the patient-scoped reads it names, and never on the connected-app API.
        $middleware->web(append: [RecordPhrPatientAccess::class]);

        // Agent API audits must wrap throttling so rejected 429 attempts retain the
        // same metadata-only evidence as successful authenticated requests.
        $middleware->prependToPriorityList(ThrottleRequests::class, AuditAgentApiRequest::class);
        $middleware->append(ThrottleAgentApiAuthentication::class);
        // Resource-bound bearer tokens are rejected unless the route establishes
        // its expected audience before Passport authenticates the request.
        $middleware->prependToPriorityList(AuthenticatesRequests::class, ExpectOAuthResource::class);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, ExpectAnyOAuthResource::class);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, McpHttpSecurityMiddleware::class);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, GenAiRestHttpSecurityMiddleware::class);
        // Passport's authorization routes declare their package middleware
        // outside the route-level web/auth middleware. Force the account-state
        // check after session authentication but before the consent controller.
        $middleware->appendToPriorityList(AuthenticatesRequests::class, EnsureOAuthAuthorizationUserCanLogin::class);
        // Public self-registration: its own pre-authentication limit, and a
        // catalog without the scopes only an application-registered client
        // may hold (routes/web.php names this group as the registration
        // middleware).
        $middleware->group('oauth-dynamic-registration', [
            'throttle:agent-api-client-registration',
            RestrictDynamicClientRegistrationScopes::class,
        ]);

        // PHR respiratory-events / Sinus Sentinel device ingest authenticates via bearer
        // token (AuthenticateWebOrMcpRequest) and carries no session/CSRF token. These
        // routes still sit in the `web` group for session support, so exempt the write
        // paths from CSRF. Each exempted path's FormRequest must reject non-JSON bodies
        // with 415 — that pairing is what closes the CSRF gap (a cross-site form post
        // cannot send application/json past CORS preflight).
        $middleware->validateCsrfTokens(except: [
            'api/phr/patients/*/respiratory-events/batch',
            'api/phr/patients/*/respiratory-events/flag-batch',
            'api/phr/patients/*/sinus-settings',
            'api/phr/patients/*/sinus-enrollments/batch',
            'api/phr/patients/*/sinus-event-feedback/batch',
            // Device-pairing exchange (DevicePairingExchangeController): the Mac
            // app has no session/cookie jar, so it cannot carry a CSRF token.
            // DevicePairingExchangeRequest's 415 guard on non-JSON bodies is what
            // closes the CSRF gap this exemption would otherwise open.
            'api/device-pairing/exchange',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request): Response {
            if ($request->is('api/v1/*') && ! $request->is('api/v1/capabilities')) {
                $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
                $response->headers->set('Pragma', 'no-cache');
                $response->headers->set('X-Content-Type-Options', 'nosniff');
            }

            return $response;
        });

        // PostgreSQL refuses a malformed value for a typed column such as a uuid, where
        // MariaDB simply finds no row. Such an id names nothing, so answer the same way.
        $exceptions->render(function (QueryException $exception) {
            return $exception->getCode() === '22P02' ? response()->json(['message' => 'Not found.'], 404) : null;
        });

        // Each agent route's challenge names the metadata of its own protected
        // resource (MCP at /api/v1/mcp, REST at /api/v1), from configuration
        // rather than the request host, so a strict RFC 9728 client finds a
        // document whose `resource` is exactly the URL it called.
        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if (! $request->is('api/v1/*')) {
                return null;
            }

            $response = OAuthProtectedResource::unauthenticated($request)
                ?? OAuthProtectedResource::unauthorizedResponse('invalid_token', 'Authentication is required.');
            $response->setData(['message' => 'Unauthenticated.', ...(array) $response->getData(true)]);

            return $response;
        });

        // Unauthenticated /api/* requests must render 401 JSON regardless of the
        // Accept header — never a redirect to /login, and never a 500 from resolving
        // a `login` route that may not exist. API clients treat 401 as "authentication
        // required" and degrade; anything else hits a generic error path. Contract is
        // locked by tests/Feature/ApiUnauthenticatedResponseTest.php.
        // Elsewhere a request that asks for JSON (the session credential routes)
        // gets JSON too: a validation redirect would be followed by fetch() and
        // read as a successful HTML page.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
