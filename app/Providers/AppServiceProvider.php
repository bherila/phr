<?php

namespace App\Providers;

use App\GenAiProcessor\External\PhrMcpAttachmentResolver;
use App\GenAiProcessor\External\PhrMcpCompletionDelivery;
use App\GenAiProcessor\External\PhrMcpMailboxAccessResolver;
use App\GenAiProcessor\Support\PhrExternalImportStatusMap;
use App\Http\Controllers\OAuth\ConsentAwareAuthorizationController;
use App\Http\Controllers\OAuth\ConsentRecordingApproveAuthorizationController;
use App\Models\PassportClient;
use App\Services\Accounts\PhrApplicationAccessAdapter;
use App\Services\AgentApi\AgentRecordChangeRecorder;
use App\Support\AgentApi\AccountAwareAccessTokenRepository;
use App\Support\AgentApi\AccountAwareAuthCodeRepository;
use App\Support\AgentApi\AccountAwareRefreshTokenRepository;
use App\Support\AgentApi\AccountCredentialOwnerPolicy;
use App\Support\AgentApi\AgentApiPrincipalResolver;
use App\Support\AgentApi\AgentApiScopes;
use App\Support\AgentApi\AgentApiTokenPolicy;
use App\Support\AgentApi\AgentOperationRoutes;
use App\Support\AgentApi\AgentOperations;
use App\Support\AgentApi\OAuthPatientConsents;
use Bherila\GenAiLaravel\Contracts\AttachmentResolver;
use Bherila\GenAiLaravel\Contracts\CompletionDelivery;
use Bherila\GenAiLaravel\Contracts\MailboxAccessResolver;
use Bherila\GenAiLaravel\Mcp\Events\McpRequestClaimed;
use Bherila\GenAiLaravel\Mcp\Events\McpRequestFailed;
use Bherila\McpLaravelBridge\Capabilities\Availability;
use Bherila\McpLaravelBridge\Capabilities\ConfigDeploymentFlags;
use Bherila\McpLaravelBridge\Capabilities\OperationRegistry;
use Bherila\McpLaravelBridge\Capabilities\PrincipalResolver;
use Bherila\McpLaravelBridge\Http\AgentApiTransport;
use Bherila\McpLaravelBridge\Http\InternalAgentApiTransport;
use Bherila\McpLaravelBridge\Http\McpHttpPolicy;
use BWH\Auth\OAuth\Credentials\CredentialOwnerPolicy;
use BWH\Auth\OAuth\DelegatedAccess\ApplicationAccessAdapter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Bridge\AccessTokenRepository;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Passport;
use Spatie\LaravelTypeScriptTransformer\TypeScriptTransformerApplicationServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The TypeScript generator is a dev dependency (typescript:transform).
        if (class_exists(TypeScriptTransformerApplicationServiceProvider::class)) {
            $this->app->register(TypeScriptTransformerServiceProvider::class);
        }

        // Registration runs before package providers boot, so this prevents the
        // unused device-code routes and grant from being registered at all.
        Passport::$deviceCodeGrantEnabled = false;
        // Before the auth package boots: it installs its own client model only
        // while Passport's base model is still in place, so PHR's subclass of
        // that model (durable-consent skip for first-party clients) wins.
        Passport::useClientModel(PassportClient::class);
        // The authorization endpoints, held to durable consent: a silent
        // approval needs an unrevoked consent, and approving records one.
        $this->app->bind(AuthorizationController::class, ConsentAwareAuthorizationController::class);
        $this->app->when(ConsentAwareAuthorizationController::class)
            ->needs(StatefulGuard::class)
            ->give(static fn (): StatefulGuard => Auth::guard(config('passport.guard', null)));
        $this->app->bind(ApproveAuthorizationController::class, ConsentRecordingApproveAuthorizationController::class);
        $this->app->bind(AgentApiTransport::class, InternalAgentApiTransport::class);
        // One per request: it remembers which records this request already recorded (#468).
        $this->app->scoped(AgentRecordChangeRecorder::class);
        // These stay transient: registry MCP handlers resolve a transport that
        // carries the current request, including on nested MCP-to-REST calls.
        $this->app->bind(OperationRegistry::class, fn (): OperationRegistry => $this->app->make(AgentOperations::class)->restRegistry());
        $this->app->bind(Availability::class, fn (): Availability => new Availability($this->app->make(OperationRegistry::class), new ConfigDeploymentFlags([])));
        $this->app->bind(PrincipalResolver::class, AgentApiPrincipalResolver::class);
        AgentOperationRoutes::macro();
        $this->app->bind(AccessTokenRepository::class, AccountAwareAccessTokenRepository::class);
        $this->app->bind(AuthCodeRepository::class, AccountAwareAuthCodeRepository::class);
        $this->app->bind(RefreshTokenRepository::class, AccountAwareRefreshTokenRepository::class);
        // Who may hold OAuth credentials at all; the auth package checks it at
        // every issue, exchange, refresh and use, as PHR's repositories do.
        $this->app->singleton(CredentialOwnerPolicy::class, AccountCredentialOwnerPolicy::class);
        $this->app->bind(MailboxAccessResolver::class, PhrMcpMailboxAccessResolver::class);
        $this->app->bind(AttachmentResolver::class, PhrMcpAttachmentResolver::class);
        $this->app->bind(CompletionDelivery::class, PhrMcpCompletionDelivery::class);
        // Binding the adapter registers the package's delegated access route. It answers 404 until
        // bherila-auth.delegated_access.enabled, and refuses writes until writes_enabled.
        $this->app->bind(ApplicationAccessAdapter::class, PhrApplicationAccessAdapter::class);
        $this->app->singleton(McpHttpPolicy::class, static fn (): McpHttpPolicy => new McpHttpPolicy(
            allowedOrigins: static function (): array {
                $origins = config('agent_api.mcp_allowed_origins', []);

                return is_array($origins)
                    ? array_values(array_filter($origins, static fn (mixed $origin): bool => is_string($origin) && $origin !== ''))
                    : [];
            },
            allowedHosts: static function (): array {
                $configured = config('agent_api.mcp_allowed_hosts', []);
                if (is_array($configured) && $configured !== []) {
                    return array_values(array_filter($configured, static fn (mixed $host): bool => is_string($host) && $host !== ''));
                }

                $hosts = [];
                foreach ([config('app.url'), config('bherila-auth.oauth_server.resource')] as $url) {
                    if (! is_string($url)) {
                        continue;
                    }
                    $hosts[] = McpHttpPolicy::hostFromUrl($url);
                }

                return array_values(array_unique($hosts));
            },
            maxRequestBodyBytes: (int) config('agent_api.mcp_max_body_bytes', 262_144),
            maxResponseBodyBytes: (int) config('agent_api.mcp_max_response_body_bytes', 1_048_576),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // A note's markdown is stored byte for byte (phr#409): trailing newlines and
        // indentation are part of it, and its hash is what an exact retry matches.
        TrimStrings::skipWhen(static fn (Request $request): bool => $request->isMethod('POST')
            && preg_match('#^api/v1/patients/\d+/documents/text$#', $request->path()) === 1);
        Passport::loadKeysFrom(storage_path('app/private/oauth'));
        // What connected apps change, record by record (#468). A queued job is not the app's
        // own change, even when the sync queue runs it inside the app's request.
        AgentRecordChangeRecorder::observe($this->app);
        Event::listen(JobProcessing::class, fn () => $this->app->make(AgentRecordChangeRecorder::class)->suspend());
        Event::listen(JobProcessed::class, fn () => $this->app->make(AgentRecordChangeRecorder::class)->resume());
        Event::listen(JobExceptionOccurred::class, fn () => $this->app->make(AgentRecordChangeRecorder::class)->resume());
        Passport::tokensCan(AgentApiScopes::descriptions());
        Passport::tokensExpireIn(now()->addMinutes(AgentApiTokenPolicy::ACCESS_TOKEN_LIFETIME_MINUTES));
        Passport::refreshTokensExpireIn(now()->addDays(AgentApiTokenPolicy::REFRESH_TOKEN_LIFETIME_DAYS));
        Passport::personalAccessTokensExpireIn(now()->addMinutes(AgentApiTokenPolicy::ACCESS_TOKEN_LIFETIME_MINUTES));
        Passport::authorizationView(static function (array $parameters): Response {
            $selection = $parameters['request']->session()->get(OAuthPatientConsents::SELECTION_SESSION_KEY);
            $selecting = is_string($selection) && $selection === $parameters['authToken'];

            return response()->view($selecting ? 'oauth.patient-selection' : 'bherila-auth::oauth.authorize', [
                ...$parameters,
                'patients' => $selecting ? app(OAuthPatientConsents::class)->options((int) $parameters['user']->getAuthIdentifier()) : [],
            ]);
        });
        HandleCors::skipWhen(fn (Request $request): bool => $request->is('api/v1/mcp') || $request->is('api/v1/genai/*'));
        // The durable package request row is authoritative for external import
        // status; these listeners only ask PhrExternalImportStatusMap what that
        // row now means. A terminal package failure maps to no opinion here
        // because PhrMcpCompletionDelivery owns that write and its retry count.
        Event::listen(McpRequestClaimed::class, static function (McpRequestClaimed $event): void {
            PhrExternalImportStatusMap::reconcileRequestId($event->requestId);
        });
        Event::listen(McpRequestFailed::class, static function (McpRequestFailed $event): void {
            PhrExternalImportStatusMap::reconcileRequestId($event->requestId);
        });

        // Authorization Code + PKCE is the supported interactive grant. Passport
        // rotates refresh tokens by default; unused grant types stay disabled.
        RateLimiter::for('agent-api', function (Request $request): Limit {
            $user = $request->user('api');
            $key = $user === null
                ? 'unauthenticated:'.hash('sha256', (string) $request->ip())
                : 'user:'.$user->getAuthIdentifier();

            return Limit::perMinute(120)->by($key);
        });

        // The browser's NDC autofill and drug search, which spend the shared openFDA allowance.
        RateLimiter::for('phr-ndc', function (Request $request): Limit {
            $user = $request->user();
            $key = $user === null
                ? 'unauthenticated:'.hash('sha256', (string) $request->ip())
                : 'user:'.$user->getAuthIdentifier();

            return Limit::perMinute((int) config('services.openfda.web_requests_per_minute', 30))->by($key);
        });

        RateLimiter::for('agent-api-authentication', function (Request $request): Limit {
            // This global limiter runs before routing, so normalize numeric path
            // parameters ourselves. Otherwise an attacker can reset the budget
            // merely by changing a patient or record id in the URL.
            $normalizedPath = preg_replace('#(?<=/)\d+(?=/|$)#', '{id}', $request->path());
            $endpoint = $request->method().':'.($normalizedPath ?? $request->path());
            $key = hash('sha256', (string) $request->ip()).':'.$endpoint;

            return Limit::perMinute((int) config('agent_api.authentication_attempts_per_minute', 300))->by($key);
        });

        RateLimiter::for('agent-api-token-exchange', function (Request $request): Limit {
            return Limit::perMinute((int) config('agent_api.token_exchange_attempts_per_minute', 60))
                ->by(hash('sha256', (string) $request->ip()));
        });

        RateLimiter::for('agent-api-authorization', function (Request $request): Limit {
            return Limit::perMinute((int) config('agent_api.authorization_attempts_per_minute', 30))
                ->by(hash('sha256', (string) $request->ip()));
        });

        RateLimiter::for('agent-api-client-registration', function (Request $request): Limit {
            return Limit::perHour((int) config('agent_api.client_registrations_per_hour', 10))
                ->by(hash('sha256', (string) $request->ip()));
        });
    }
}
