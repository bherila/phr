<?php

namespace Tests\Feature;

use App\Models\PhrPatient;
use App\Models\User;
use BWH\Auth\OAuth\AuthenticationRequirement;
use BWH\Auth\OAuth\ProviderApplications;
use BWH\Auth\OAuth\Session\AuthenticationContext;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;
use Tests\TestCase;

class OAuthLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('bherila-auth.oauth_client', [
            'provider' => 'bherila',
            'base_url' => 'https://identity.example.test',
            'client_id' => 'phr-client',
            'client_secret' => 'phr-secret',
            'redirect_uri' => 'http://localhost/oauth/callback',
            'scope' => 'identity:read',
            'authorize_path' => '/oauth/authorize',
            'token_path' => '/oauth/token',
            'identity_path' => '/api/oauth/user',
            'end_session_path' => '/oauth/end-session',
            'application_launcher_path' => '/applications',
        ]);
    }

    public function test_sign_in_click_starts_authorization_code_flow_with_pkce(): void
    {
        $response = $this->get('/oauth/redirect');

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertIsString($location);
        $this->assertStringStartsWith('https://identity.example.test/oauth/authorize?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->assertSame('code', $query['response_type'] ?? null);
        $this->assertSame('S256', $query['code_challenge_method'] ?? null);
        $this->assertSame('identity:read', $query['scope'] ?? null);
        $this->assertArrayNotHasKey('prompt', $query);
        $this->assertSame(session('oauth.login.state'), $query['state'] ?? null);
        $this->assertNotSame('', session('oauth.login.code_verifier'));
    }

    public function test_being_sent_to_sign_in_forwards_straight_to_the_identity_provider(): void
    {
        // A page that needs a session, as Passport's authorization endpoint does
        // for a person not yet signed in here.
        $this->get('/phr/patients')->assertRedirect('/login');

        $this->get('/login')->assertRedirect(route('oauth.redirect'));
        $this->assertStringStartsWith(
            'https://identity.example.test/oauth/authorize?',
            (string) $this->get('/oauth/redirect')->headers->get('Location'),
        );

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        $this->assertTrue(openssl_pkey_export($key, $privateKey));
        Config::set(['passport.private_key' => $privateKey, 'passport.public_key' => openssl_pkey_get_details($key)['key']]);
        $client = Client::query()->create([
            'name' => 'Synthetic Silent Client',
            'secret' => null,
            'provider' => 'users',
            'redirect_uris' => ['https://client.example.test/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
        $this->get('/oauth/authorize?'.http_build_query([
            'client_id' => $client->id,
            'redirect_uri' => 'https://client.example.test/callback',
            'response_type' => 'code',
            'scope' => 'identity:read',
            'state' => 'synthetic-state',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 64), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]))->assertRedirect('/login');
        $this->get('/login')->assertRedirect(route('oauth.redirect'));
    }

    public function test_a_bare_visit_to_sign_in_still_renders_the_page(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee(route('oauth.redirect'), false);
    }

    public function test_sign_in_keeps_its_page_when_the_provider_is_not_the_only_method(): void
    {
        $this->get('/phr/patients')->assertRedirect('/login');
        Config::set('bherila-auth.routes.enabled', true);
        $this->get('/login')->assertOk()->assertSee(route('oauth.redirect'), false);

        Config::set('bherila-auth.routes.enabled', false);
        Config::set('bherila-auth.oauth_client.client_id', null);
        $this->get('/login')->assertOk();
    }

    public function test_callback_resolves_by_subject_and_refreshes_provider_profile(): void
    {
        $user = User::factory()->create([
            'name' => 'Old Name',
            'email' => 'old-address@example.test',
        ]);
        $user->forceFill([
            'oauth_provider' => 'bherila',
            'oauth_subject' => 'provider-subject-42',
        ])->save();

        $this->fakeProvider('provider-subject-42', 'Updated Name', 'updated-address@example.test');

        $this->withSession($this->oauthSession())
            ->get('/oauth/callback?state=expected-state&code=authorization-code')
            ->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('users', [
            'id' => $user->getKey(),
            'oauth_provider' => 'bherila',
            'oauth_subject' => 'provider-subject-42',
            'name' => 'Updated Name',
            'email' => 'updated-address@example.test',
        ]);
    }

    public function test_first_login_creates_an_empty_account_without_patient_access(): void
    {
        $owner = User::factory()->create();
        PhrPatient::query()->create([
            'owner_user_id' => $owner->getKey(),
            'display_name' => 'Existing patient',
        ]);
        $this->fakeProvider('new-provider-subject', 'New Account', 'new-account@example.test');

        $this->withSession($this->oauthSession())
            ->get('/oauth/callback?state=expected-state&code=authorization-code')
            ->assertRedirect('/');

        $newUser = User::query()
            ->where('oauth_provider', 'bherila')
            ->where('oauth_subject', 'new-provider-subject')
            ->sole();

        $this->assertAuthenticatedAs($newUser);
        $this->assertSame(0, PhrPatient::query()->accessibleBy((int) $newUser->getKey())->count());
    }

    public function test_auto_provisioned_account_gets_no_data_from_clinical_endpoints(): void
    {
        $owner = User::factory()->create();
        $patient = PhrPatient::query()->create([
            'owner_user_id' => $owner->getKey(),
            'display_name' => 'Existing patient',
        ]);
        $this->fakeProvider('new-provider-subject', 'New Account', 'new-account@example.test');

        $this->withSession($this->oauthSession())
            ->get('/oauth/callback?state=expected-state&code=authorization-code')
            ->assertRedirect('/');

        $this->getJson('/api/phr/patients')
            ->assertOk()
            ->assertExactJson(['patients' => []]);
        $this->getJson("/api/phr/patients/{$patient->id}")->assertNotFound();
        $this->getJson("/api/phr/patients/{$patient->id}/documents")->assertNotFound();
        $this->getJson("/api/phr/patients/{$patient->id}/dicom/studies")->assertNotFound();
        $this->get("/phr/patient/{$patient->id}")->assertNotFound();
    }

    public function test_disabled_account_cannot_sign_in_through_the_provider(): void
    {
        User::factory()->create();
        $disabledUser = User::factory()->create(['user_role' => '']);
        $disabledUser->forceFill([
            'oauth_provider' => 'bherila',
            'oauth_subject' => 'disabled-provider-subject',
        ])->save();
        $this->assertFalse($disabledUser->canLogin());

        $this->fakeProvider('disabled-provider-subject', 'Disabled Account', 'disabled-account@example.test');

        $this->withSession($this->oauthSession())
            ->getJson('/oauth/callback?state=expected-state&code=authorization-code')
            ->assertForbidden();

        $this->assertGuest();
        $this->assertDatabaseHas('auth_audit_log', [
            'event' => 'login_failed',
            'auth_method' => 'oauth',
            'user_id' => $disabledUser->getKey(),
            'reason' => 'Account disabled',
        ]);
    }

    public function test_oauth_sign_in_is_audited(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'oauth_provider' => 'bherila',
            'oauth_subject' => 'audited-provider-subject',
        ])->save();
        $this->fakeProvider('audited-provider-subject', 'Audited Name', 'audited-address@example.test');

        $this->withSession($this->oauthSession())
            ->get('/oauth/callback?state=expected-state&code=authorization-code')
            ->assertRedirect('/');

        $this->assertDatabaseHas('auth_audit_log', [
            'event' => 'login_succeeded',
            'auth_method' => 'oauth',
            'user_id' => $user->getKey(),
        ]);

        $this->assertProviderHandoff(
            $this->post('/logout'),
            'https://identity.example.test/oauth/end-session?client_id=phr-client&post_logout_redirect_uri=http%3A%2F%2Flocalhost',
        );
        $this->assertDatabaseHas('auth_audit_log', [
            'event' => 'logged_out',
            'user_id' => $user->getKey(),
        ]);
    }

    public function test_matching_email_never_rebinds_a_different_account(): void
    {
        $existingUser = User::factory()->create(['email' => 'reused-address@example.test']);
        $this->fakeProvider('different-provider-subject', 'Different Account', 'reused-address@example.test');

        $this->withSession($this->oauthSession())
            ->get('/oauth/callback?state=expected-state&code=authorization-code')
            ->assertConflict();

        $this->assertGuest();
        $this->assertNull($existingUser->fresh()?->oauth_subject);
        $this->assertDatabaseMissing('users', [
            'oauth_provider' => 'bherila',
            'oauth_subject' => 'different-provider-subject',
        ]);
    }

    public function test_bound_account_is_not_logged_in_with_a_stale_profile_when_email_refresh_conflicts(): void
    {
        $boundUser = User::factory()->create(['email' => 'old-bound-address@example.test']);
        $boundUser->forceFill([
            'oauth_provider' => 'bherila',
            'oauth_subject' => 'bound-provider-subject',
        ])->save();
        User::factory()->create(['email' => 'claimed-address@example.test']);
        $this->fakeProvider('bound-provider-subject', 'Updated Name', 'claimed-address@example.test');

        $this->withSession($this->oauthSession())
            ->get('/oauth/callback?state=expected-state&code=authorization-code')
            ->assertConflict();

        $this->assertGuest();
        $this->assertSame('old-bound-address@example.test', $boundUser->fresh()?->email);
    }

    public function test_state_mismatch_is_rejected_before_contacting_the_provider(): void
    {
        Http::fake();

        $this->withSession($this->oauthSession())
            ->get('/oauth/callback?state=wrong-state&code=authorization-code')
            ->assertForbidden();

        $this->assertGuest();
        Http::assertNothingSent();
    }

    public function test_rejected_authorization_code_does_not_create_or_authenticate_an_account(): void
    {
        Http::fake([
            'https://identity.example.test/oauth/token' => Http::response([
                'error' => 'invalid_grant',
            ], 400),
        ]);

        $this->withSession($this->oauthSession())
            ->get('/oauth/callback?state=expected-state&code=rejected-code')
            ->assertStatus(502);

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
        Http::assertSentCount(1);
    }

    /**
     * @return array<string, string>
     */
    public function test_signing_out_ends_the_session_at_the_provider(): void
    {
        $user = $this->boundUser('signed-out-subject');
        $this->fakeProvider('signed-out-subject', 'Signed Out', 'signed-out@example.test');

        $this->withSession($this->oauthSession())
            ->get('/oauth/callback?state=expected-state&code=authorization-code');

        $response = $this->post('/logout');

        // Signing out only here would leave the provider still recognising this person, so
        // the next protected page would hand them back without a prompt.
        $this->assertProviderHandoff(
            $response,
            'https://identity.example.test/oauth/end-session?client_id=phr-client&post_logout_redirect_uri=http%3A%2F%2Flocalhost',
        );
        $this->assertGuest();
    }

    public function test_signing_out_stays_local_when_no_provider_is_configured(): void
    {
        Config::set('bherila-auth.oauth_client.client_id', '');

        $user = User::factory()->create();

        // Handing off to a provider that was never configured aborts 503, which would make
        // signing out fail outright — worse than signing out only locally.
        $this->actingAs($user)->post('/logout')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_sign_in_caches_the_provider_application_list_for_the_session(): void
    {
        $this->boundUser('app-list-subject');
        $this->fakeProvider('app-list-subject', 'App List', 'app-list@example.test', [
            ['key' => 'games', 'name' => 'Games', 'url' => 'https://games.example.test'],
        ]);

        $this->withSession($this->oauthSession())
            ->get('/oauth/callback?state=expected-state&code=authorization-code')
            ->assertRedirect('/');

        $this->assertSame(
            [['key' => 'games', 'name' => 'Games', 'url' => 'https://games.example.test']],
            session(ProviderApplications::SESSION_KEY),
        );
    }

    public function test_the_application_list_reaches_the_page_but_never_an_anonymous_one(): void
    {
        $this->boundUser('rendered-subject');
        $this->fakeProvider('rendered-subject', 'Rendered', 'rendered@example.test', [
            ['key' => 'games', 'name' => 'Games', 'url' => 'https://games.example.test'],
        ]);

        $this->withSession($this->oauthSession())
            ->get('/oauth/callback?state=expected-state&code=authorization-code');

        $this->get('/phr/patients')->assertSee('https://games.example.test');

        // The list is chrome for someone who is signed in. The sign-in page is rendered from
        // the same layout, so an ungated injection would publish which applications exist to
        // anyone who merely loads it.
        Auth::logout();
        $this->get('/login')->assertOk()->assertDontSee('https://games.example.test');
    }

    public function test_an_app_launch_completes_its_own_flow_and_opens_the_signed_in_home(): void
    {
        $user = $this->boundUser('synthetic-launch-subject');
        $this->get('/oauth/redirect')->assertRedirect();
        $state = session('oauth.login.state');
        $verifier = session('oauth.login.code_verifier');
        $this->assertIsString($state);
        $this->assertNotSame('', $state);
        $this->assertIsString($verifier);
        $this->fakeProvider('synthetic-launch-subject', 'Synthetic User', 'synthetic-launch@example.test', verifier: $verifier);

        $this->get('/oauth/callback?'.http_build_query(['state' => $state, 'code' => 'authorization-code']))
            ->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $this->get('/')->assertRedirect('/phr');
        $this->assertNull(session('oauth.login.state'));
        Http::assertSentCount(2);
    }

    public function test_an_already_signed_in_app_launch_opens_home_without_starting_another_flow(): void
    {
        Http::fake();

        $this->actingAs($this->boundUser('synthetic-existing-subject'))
            ->get('/oauth/redirect')->assertRedirect('/');

        $this->get('/')->assertRedirect('/phr');
        $this->assertNull(session('oauth.login.state'));
        $this->assertNull(session('oauth.login.code_verifier'));
        Http::assertNothingSent();
    }

    public function test_an_explicit_reauthentication_still_starts_a_provider_flow(): void
    {
        $requirement = new AuthenticationRequirement(forceLogin: true, maxAge: 0);
        $response = $this->actingAs($this->boundUser('synthetic-reauth-subject'))
            ->withSession([AuthenticationContext::PENDING_KEY => $requirement->toArray()])
            ->get('/oauth/redirect')->assertRedirect();
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->assertSame('login', $query['prompt'] ?? null);
        $this->assertSame('0', $query['max_age'] ?? null);
        $this->assertSame('S256', $query['code_challenge_method'] ?? null);
        $this->assertNotSame('', session('oauth.login.state'));
        $this->assertNull(session(AuthenticationContext::PENDING_KEY));
    }

    public function test_a_signed_in_launch_keeps_only_a_same_site_intended_page(): void
    {
        $this->actingAs($this->boundUser('synthetic-intended-subject'))
            ->get('/oauth/redirect?redirect=/phr/patients')->assertRedirect('/phr/patients');

        $this->get('/oauth/redirect?redirect=https://untrusted.example.test/')->assertRedirect('/');
        $this->assertNull(session('oauth.login.state'));
    }

    public function test_a_disabled_account_cannot_use_the_signed_in_shortcut(): void
    {
        User::factory()->create();
        $user = $this->boundUser('synthetic-disabled-launch');
        $user->forceFill(['user_role' => ''])->save();
        $this->assertFalse($user->canLogin());

        $this->actingAs($user)->get('/oauth/redirect')
            ->assertRedirectContains('https://identity.example.test/oauth/authorize?');

        $this->assertNotSame('', session('oauth.login.state'));
    }

    public function test_a_callback_missing_state_is_rejected_without_contacting_the_provider(): void
    {
        Http::fake();

        $this->withSession($this->oauthSession())->get('/oauth/callback?code=authorization-code')
            ->assertForbidden();

        $this->assertGuest();
        Http::assertNothingSent();
    }

    public function test_an_unsolicited_callback_is_rejected_without_contacting_the_provider(): void
    {
        Http::fake();

        $this->get('/oauth/callback?state=unsolicited&code=authorization-code')->assertForbidden();

        $this->assertGuest();
        Http::assertNothingSent();
    }

    public function test_an_expired_session_still_signs_out_at_the_provider(): void
    {
        $this->assertProviderHandoff(
            $this->post('/logout'),
            'https://identity.example.test/oauth/end-session?client_id=phr-client&post_logout_redirect_uri='.urlencode(url('/')),
        );

        $this->assertGuest();
    }

    public function test_expired_session_logout_keeps_request_forgery_protection(): void
    {
        $this->app->bind(PreventRequestForgery::class, static function (Application $app): PreventRequestForgery {
            return new class($app, $app->make(Encrypter::class)) extends PreventRequestForgery
            {
                protected function runningUnitTests(): bool
                {
                    return false;
                }
            };
        });

        $this->assertProviderHandoff(
            $this->withHeaders(['Sec-Fetch-Site' => 'same-origin'])->post('/logout'),
            'https://identity.example.test/oauth/end-session?client_id=phr-client&post_logout_redirect_uri='.urlencode(url('/')),
        );
        $this->withHeaders(['Sec-Fetch-Site' => 'cross-site'])->post('/logout')->assertStatus(419);
    }

    public function test_expired_session_logout_stays_local_without_a_configured_provider(): void
    {
        Config::set('bherila-auth.oauth_client.client_id', '');

        $this->post('/logout')->assertRedirect('/');

        $this->assertGuest();
    }

    public function test_the_public_logout_handoff_is_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->post('/logout')->assertOk()->assertSee('0;url=https://identity.example.test/oauth/end-session?');
        }

        $this->post('/logout')->assertTooManyRequests();
        $this->get('/oauth/redirect')->assertRedirectContains('https://identity.example.test/oauth/authorize?');
    }

    public function test_a_browser_admission_denial_returns_to_the_provider_and_clears_cached_applications(): void
    {
        User::factory()->create();
        $user = $this->boundUser('synthetic-denied-subject');
        $user->forceFill(['user_role' => ''])->save();
        $this->assertFalse($user->canLogin());
        $this->fakeProvider('synthetic-denied-subject', 'Synthetic User', 'synthetic-denied@example.test');

        $this->withSession($this->oauthSession() + [ProviderApplications::SESSION_KEY => [
            ['key' => 'synthetic-app', 'name' => 'Synthetic Application', 'url' => 'https://app.example.test/oauth/redirect'],
        ]])->get('/oauth/callback?state=expected-state&code=authorization-code')
            ->assertRedirect('https://identity.example.test/applications?access_denied=1')
            ->assertSessionMissing(ProviderApplications::SESSION_KEY);

        $this->assertGuest();
    }

    public function test_a_json_admission_denial_keeps_its_forbidden_response(): void
    {
        User::factory()->create();
        $user = $this->boundUser('synthetic-json-denied');
        $user->forceFill(['user_role' => ''])->save();
        $this->assertFalse($user->canLogin());
        $this->fakeProvider('synthetic-json-denied', 'Synthetic User', 'synthetic-json-denied@example.test');

        $this->withSession($this->oauthSession())
            ->getJson('/oauth/callback?state=expected-state&code=authorization-code')->assertForbidden();

        $this->assertGuest();
    }

    private function assertProviderHandoff(TestResponse $response, string $destination): void
    {
        $response->assertOk()
            ->assertSee('<meta http-equiv="refresh" content="0;url='.e($destination).'">', false)
            ->assertSee('href="'.e($destination).'"', false);

        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    private function boundUser(string $subject): User
    {
        $user = User::factory()->create();
        $user->forceFill([
            'oauth_provider' => 'bherila',
            'oauth_subject' => $subject,
        ])->save();

        return $user;
    }

    private function oauthSession(): array
    {
        return [
            'oauth.login.state' => 'expected-state',
            'oauth.login.code_verifier' => str_repeat('v', 64),
        ];
    }

    /**
     * @param  list<array<string, string>>  $apps
     */
    private function fakeProvider(string $subject, string $name, string $email, array $apps = [], ?string $verifier = null): void
    {
        Http::fake(function (Request $request) use ($subject, $name, $email, $apps, $verifier) {
            if ($request->url() === 'https://identity.example.test/oauth/token') {
                $this->assertSame('authorization_code', $request['grant_type']);
                $this->assertSame('authorization-code', $request['code']);
                $this->assertSame($verifier ?? str_repeat('v', 64), $request['code_verifier']);

                return Http::response(['access_token' => 'test-access-token'], 200);
            }

            if ($request->url() === 'https://identity.example.test/api/oauth/user') {
                $this->assertSame('Bearer test-access-token', $request->header('Authorization')[0] ?? null);

                return Http::response(['sub' => $subject, 'name' => $name, 'email' => $email, 'apps' => $apps], 200);
            }

            return Http::response([], 404);
        });
    }
}
