<?php

namespace Tests\Feature;

use App\DataTransferObjects\AgentApi\DocumentUploadData;
use App\GenAiProcessor\Jobs\ParseImportJob;
use App\GenAiProcessor\Models\GenAiImportJob;
use App\GenAiProcessor\Models\GenAiImportResult;
use App\Http\Requests\AgentApi\ResolveClinicalRecordsRequest;
use App\Models\AgentApiAudit;
use App\Models\PhrDicomSeries;
use App\Models\PhrDicomStudy;
use App\Models\PhrDocument;
use App\Models\PhrHealthLog;
use App\Models\PhrImmunization;
use App\Models\PhrOfficeVisit;
use App\Models\PhrPatient;
use App\Models\PhrPatientUserAccess;
use App\Models\PhrRespiratoryEvent;
use App\Models\User;
use App\Services\Mcp\AgentMcpServerFactory;
use App\Support\AgentApi\AgentApiScopes;
use App\Support\AgentApi\AgentClinicalResourceCatalog;
use App\Support\AgentApi\AgentRecordSearchCatalog;
use Bherila\McpLaravelBridge\Http\InternalAgentApiTransport;
use Bherila\McpLaravelBridge\Mcp\CredentialSessionNamespace;
use Bherila\McpLaravelBridge\Testing\McpHttpConformanceAssertions;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\ConfiguresPassportKeys;
use Tests\Support\PhrCcdaSyntheticDocument;
use Tests\TestCase;

final class AgentMcpReadAdapterTest extends TestCase
{
    use ConfiguresPassportKeys;
    use McpHttpConformanceAssertions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configurePassportKeys();
    }

    public function test_discovery_and_openapi_activate_mcp_atomically(): void
    {
        $this->assertContains(AgentApiScopes::MCP_USE, AgentApiScopes::ids());
        $this->assertArrayNotHasKey(AgentApiScopes::MCP_USE, AgentApiScopes::reservedDescriptions());
        $this->assertContains(AgentApiScopes::CLINICAL_WRITE, AgentApiScopes::ids());
        $this->assertArrayNotHasKey(AgentApiScopes::CLINICAL_WRITE, AgentApiScopes::reservedDescriptions());
        $this->assertContains(AgentApiScopes::DOCUMENTS_WRITE, AgentApiScopes::ids());
        $this->assertArrayNotHasKey(AgentApiScopes::DOCUMENTS_WRITE, AgentApiScopes::reservedDescriptions());
        $this->assertContains(AgentApiScopes::IMPORTS_READ, AgentApiScopes::ids());
        $this->assertContains(AgentApiScopes::IMPORTS_WRITE, AgentApiScopes::ids());
        $this->assertArrayNotHasKey(AgentApiScopes::IMPORTS_READ, AgentApiScopes::reservedDescriptions());
        $this->assertArrayNotHasKey(AgentApiScopes::IMPORTS_WRITE, AgentApiScopes::reservedDescriptions());
        $this->assertContains(AgentApiScopes::EXPORTS_READ, AgentApiScopes::ids());
        $this->assertContains(AgentApiScopes::EXPORTS_WRITE, AgentApiScopes::ids());
        $this->assertArrayNotHasKey(AgentApiScopes::EXPORTS_READ, AgentApiScopes::reservedDescriptions());
        $this->assertArrayNotHasKey(AgentApiScopes::EXPORTS_WRITE, AgentApiScopes::reservedDescriptions());
        $this->assertContains(AgentApiScopes::RECONCILIATION_READ, AgentApiScopes::ids());
        $this->assertContains(AgentApiScopes::RECONCILIATION_WRITE, AgentApiScopes::ids());
        $this->assertArrayNotHasKey(AgentApiScopes::RECONCILIATION_READ, AgentApiScopes::reservedDescriptions());
        $this->assertArrayNotHasKey(AgentApiScopes::RECONCILIATION_WRITE, AgentApiScopes::reservedDescriptions());
        $this->assertContains(AgentApiScopes::GENAI_READ, AgentApiScopes::ids());
        $this->assertContains(AgentApiScopes::GENAI_WORK, AgentApiScopes::ids());

        $this->getJson('/.well-known/oauth-protected-resource/api/v1/mcp')
            ->assertOk()
            ->assertJsonPath('resource', url('/api/v1/mcp'))
            ->assertJsonPath('scopes_supported', AgentApiScopes::mcpIds());
        $capabilities = $this->getJson('/api/v1/capabilities')
            ->assertOk()
            ->assertJsonPath('mcp_url', url('/api/v1/mcp'))
            ->assertJsonPath('limits.mcp_max_body_bytes', 262_144)
            ->assertJsonPath('limits.mcp_session_ttl_seconds', 1800)
            ->json();
        $this->assertSame(AgentApiScopes::MCP_USE, $capabilities['operations']['mcp.connect']['scope'] ?? null);

        $contract = json_decode(
            file_get_contents(public_path('openapi/phr-agent-v1.json')) ?: '',
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $this->assertSame(
            'mcp:use',
            $contract['paths']['/mcp']['post']['security'][0]['oauth2'][0] ?? null,
        );
        $this->assertArrayHasKey(
            AgentApiScopes::MCP_USE,
            $contract['components']['securitySchemes']['oauth2']['flows']['authorizationCode']['scopes'] ?? [],
        );
    }

    public function test_mcp_requires_its_own_scope_and_accepts_unauthenticated_preflight(): void
    {
        config(['agent_api.mcp_allowed_origins' => ['http://localhost']]);
        $user = $this->user('mcp-scope@example.test');
        Passport::actingAs($user, [AgentApiScopes::PATIENTS_READ]);

        $this->mcpPost($this->initializeMessage())->assertForbidden();

        $response = $this->options('/api/v1/mcp', [], [
            'Origin' => 'http://localhost',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'authorization, content-type, mcp-protocol-version, mcp-session-id',
        ])->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost')
            ->assertHeader('Access-Control-Allow-Methods', 'POST, DELETE, OPTIONS');

        self::assertAllowedMcpOrigin($response->baseResponse, 'http://localhost');
        self::assertPrivateMcpResponse($response->baseResponse);
    }

    public function test_internal_rest_transport_forwards_bearer_auth_but_never_browser_cookies(): void
    {
        Route::get('/api/v1/_synthetic-mcp-transport-check', static fn (Request $request) => response()->json([
            'authorization' => $request->header('Authorization'),
            'cookies' => $request->cookies->all(),
        ]));
        $outer = Request::create(
            '/api/v1/mcp',
            'POST',
            cookies: ['phr_session' => 'synthetic-cookie-secret'],
            server: ['HTTP_AUTHORIZATION' => 'Bearer synthetic-mcp-token'],
        );
        $outer->headers->set('Authorization', 'Bearer synthetic-mcp-token');
        $transport = new InternalAgentApiTransport(
            app('router'),
            app(ExceptionHandler::class),
            $outer,
            app(),
        );

        $response = $transport->send('GET', '_synthetic-mcp-transport-check');

        $this->assertSame(200, $response->status);
        $this->assertSame([
            'authorization' => 'Bearer synthetic-mcp-token',
            'cookies' => [],
        ], $response->json);
    }

    public function test_mcp_lists_the_fixed_read_tool_catalog_and_reads_through_rest_authorization(): void
    {
        $actor = $this->user('mcp-reader@example.test');
        $other = $this->user('mcp-other@example.test');
        $patient = $this->patient($actor, 'Synthetic MCP Patient');
        $hiddenPatient = $this->patient($other, 'Synthetic Hidden MCP Patient');
        PhrOfficeVisit::query()->create([
            'patient_id' => $patient->id,
            'user_id' => $actor->id,
            'visit_type' => 'synthetic-mcp-visible',
            'import_source' => 'synthetic-source-a',
        ]);
        $dicomStudy = PhrDicomStudy::query()->create([
            'patient_id' => $patient->id,
            'study_instance_uid' => '1.2.840.synthetic.mcp.study',
            'modalities' => 'CT',
        ]);
        PhrDicomSeries::query()->create([
            'patient_id' => $patient->id,
            'study_id' => $dicomStudy->id,
            'series_instance_uid' => '1.2.840.synthetic.mcp.series',
            'modality' => 'CT',
        ]);
        $filteredVisit = PhrOfficeVisit::query()->create([
            'patient_id' => $patient->id,
            'user_id' => $actor->id,
            'visit_type' => 'synthetic-mcp-filtered',
            'import_source' => 'synthetic-source-b',
        ]);
        $hiddenVisit = PhrOfficeVisit::query()->create([
            'patient_id' => $hiddenPatient->id,
            'user_id' => $other->id,
            'visit_type' => 'synthetic-mcp-hidden',
        ]);
        Passport::actingAs($actor, AgentApiScopes::ids());

        $initialized = $this->mcpPost($this->initializeMessage())->assertOk()->json();
        $instructions = $initialized['result']['instructions'] ?? '';
        $firstDecisionWindow = substr($instructions, 0, 512);
        $this->assertStringContainsString('First call identity.get', $firstDecisionWindow);
        $this->assertStringContainsString('never guess one', $firstDecisionWindow);
        $this->assertStringContainsString('deterministic external_id', $firstDecisionWindow);
        $this->assertStringContainsString('pending_review', $firstDecisionWindow);
        $this->assertStringContainsString('Authorization Code plus S256 PKCE', $instructions);
        $this->assertStringContainsString('identity:read', $instructions);
        $this->assertStringContainsString('identity.get, then patients.list', $instructions);
        $this->assertStringContainsString('deterministic external_id', $instructions);

        $session = $this->initializeSession();
        $prompts = $this->mcpPost([
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'prompts/list', 'params' => [],
        ], $session)->assertOk()->json('result.prompts');
        $this->assertSame(
            ['safely-update-clinical-record', 'review-import-proposal'],
            array_column($prompts, 'name'),
        );
        $importGuide = $this->mcpPost([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'prompts/get',
            'params' => ['name' => 'review-import-proposal', 'arguments' => []],
        ], $session)->assertOk()->json('result.messages.0.content.text');
        $this->assertIsString($importGuide);
        $this->assertStringContainsString('without creating duplicate health records', $importGuide);
        $this->assertStringContainsString('wait for explicit user approval', $importGuide);

        // Every page of the list: with every scope there are more tools than one page holds.
        $tools = [];
        $cursor = null;
        $page = 4;
        do {
            $result = $this->mcpPost([
                'jsonrpc' => '2.0', 'id' => $page++, 'method' => 'tools/list', 'params' => $cursor === null ? [] : ['cursor' => $cursor],
            ], $session)->assertOk()->json('result');
            $this->assertIsArray($result['tools'] ?? null);
            $tools = [...$tools, ...$result['tools']];
            $cursor = $result['nextCursor'] ?? null;
        } while ($cursor !== null);
        $toolNames = array_column($tools, 'name');
        foreach (['capabilities.get', 'patients.list', 'patients.create', 'records.search', 'timeline.list',
            'clinical.list', 'clinical.get', 'eobs.list', 'documents.get', 'documents.content.get', 'documents.update', 'documents.upload', 'documents.create_text',
            'dicom_studies.list', 'dicom_studies.get', 'dicom_series.list', 'dicom_uploads.open', 'dicom_uploads.upload_file',
            'dicom_uploads.finalize', 'dicom_uploads.cancel',
            'reconciliations.preview', 'reconciliations.apply',
            'exports.list', 'exports.create', 'exports.download_access.create',
            'native_backups.list', 'native_backups.create', 'native_backups.download_access.create',
            'changes.list',
            'imports.list', 'imports.get', 'imports.create', 'imports.review', 'imports.retry',
            'health_logs.create', 'health_log_entries.list', 'health_log_entries.get',
            'health_log_entries.append', 'respiratory_events.list', 'respiratory_events.ingest',
            'genai_queue_status', 'claim_genai_request', 'renew_genai_lease',
            'complete_genai_request', 'fail_genai_request',
            'immunizations.upsert', 'medications.upsert', 'conditions.upsert', 'allergies.upsert',
            'lab_results.upsert', 'vitals.upsert', 'office_visits.update', 'procedures.update',
            'clinical.resolve', 'clinical.retract', 'clinical.delete', 'documents.delete', 'patients.update',
            'health_logs.update', 'health_logs.delete', 'health_log_entries.update', 'health_log_entries.delete', 'respiratory_events.delete', 'eobs.delete',
            'office_visits.suggest_links', 'office_visits.link_records', 'office_visits.summary', 'records.restore', 'reminders.list'] as $name) {
            $this->assertContains($name, $toolNames);
        }
        $this->assertCount(
            87 + (count(AgentClinicalResourceCatalog::writableIds()) * 2),
            $toolNames,
        );
        $writeTools = [
            'patients.create', 'documents.upload', 'documents.create_text', 'documents.upload_access_create', 'documents.upload_finalize', 'documents.upload_cancel', 'eobs.import', 'medication_fills.resolve_duplicate', 'imports.create', 'imports.review', 'imports.retry',
            'medication_fills.answer_eob_link', 'office_visits.link_record', 'office_visits.link_records', 'office_visits.unlink_record', 'episodes.link_encounter', 'episodes.unlink_encounter', 'health_logs.create', 'health_log_entries.append', 'respiratory_events.ingest',
            'dicom_uploads.open', 'dicom_uploads.upload_file', 'dicom_uploads.finalize', 'dicom_uploads.cancel',
            'reconciliations.apply',
            'exports.create', 'native_backups.create',
            'claim_genai_request', 'renew_genai_lease', 'complete_genai_request', 'fail_genai_request',
            'clinical.delete', 'documents.delete', 'health_logs.delete', 'health_log_entries.delete', 'respiratory_events.delete', 'eobs.delete',
            'records.restore',
        ];
        foreach ($tools as $tool) {
            $this->assertSame(
                ! str_ends_with((string) $tool['name'], '.upsert')
                    && ! str_ends_with((string) $tool['name'], '.update')
                    && ! str_ends_with((string) $tool['name'], '.retract')
                    && ! in_array($tool['name'], $writeTools, true),
                $tool['annotations']['readOnlyHint'] ?? null,
            );
            $this->assertSame(
                str_ends_with((string) $tool['name'], '.upsert')
                    || str_ends_with((string) $tool['name'], '.update')
                    || str_ends_with((string) $tool['name'], '.retract')
                    || str_ends_with((string) $tool['name'], '.delete')
                    || in_array($tool['name'], ['imports.review', 'imports.retry', 'medication_fills.resolve_duplicate', 'office_visits.unlink_record', 'episodes.unlink_encounter', 'documents.upload_cancel', 'dicom_uploads.finalize', 'dicom_uploads.cancel', 'reconciliations.apply'], true),
                $tool['annotations']['destructiveHint'] ?? null,
            );
            // These operations are not safe to replay after an unknown outcome:
            // patients.create can create a second profile, while claim/renew/fail
            // depend on the mailbox lease state at the time of the first call.
            $this->assertSame(
                ! in_array($tool['name'], [
                    'patients.create',
                    'claim_genai_request',
                    'renew_genai_lease',
                    'fail_genai_request',
                ], true),
                $tool['annotations']['idempotentHint'] ?? null,
            );
            $this->assertFalse($tool['inputSchema']['additionalProperties'] ?? true);
            $this->assertSame('object', $tool['outputSchema']['type'] ?? null);
        }
        $toolsByName = collect($tools)->keyBy('name');
        $this->assertSame(
            AgentRecordSearchCatalog::ids(),
            $toolsByName->get('records.search')['inputSchema']['properties']['resource_type']['items']['enum'] ?? null,
        );
        $this->assertSame(
            ['patient_id', 'upload_id', 'filename', 'content_base64'],
            $toolsByName->get('dicom_uploads.upload_file')['inputSchema']['required'] ?? null,
        );
        $this->assertSame(
            PhrDocument::DOCUMENT_TYPES,
            $toolsByName->get('documents.list')['inputSchema']['properties']['document_type']['enum'] ?? null,
        );

        $dicom = $this->callTool($session, 11, 'dicom_studies.list', ['patient_id' => $patient->id]);
        $this->assertSame('1.2.840.synthetic.mcp.study', $dicom['result']['structuredContent']['data'][0]['study_instance_uid'] ?? null);
        $this->assertArrayNotHasKey('metadata_json', $dicom['result']['structuredContent']['data'][0] ?? []);
        $series = $this->callTool($session, 12, 'dicom_series.list', [
            'patient_id' => $patient->id,
            'study_id' => $dicomStudy->id,
        ]);
        $this->assertSame('1.2.840.synthetic.mcp.series', $series['result']['structuredContent']['data'][0]['series_instance_uid'] ?? null);

        $openedDicom = $this->callTool($session, 13, 'dicom_uploads.open', [
            'patient_id' => $patient->id,
            'root_name' => 'SYNTHETIC_CT',
        ]);
        $this->assertSame('pending', $openedDicom['result']['structuredContent']['data']['status'] ?? null);
        $this->assertArrayNotHasKey('uploaded_by_user_id', $openedDicom['result']['structuredContent']['data'] ?? []);
        $this->assertSame(
            PhrDocument::DOCUMENT_TYPES,
            $toolsByName->get('documents.upload')['inputSchema']['properties']['document_type']['enum'] ?? null,
        );
        $this->assertSame(
            DocumentUploadData::MCP_MAX_BASE64_CHARACTERS,
            $toolsByName->get('documents.upload')['inputSchema']['properties']['content_base64']['maxLength'] ?? null,
        );
        $this->assertSame(
            ['patient_id', 'external_id', 'filename', 'content_base64', 'document_type'],
            $toolsByName->get('documents.upload')['inputSchema']['required'] ?? null,
        );
        foreach (['clinical.list', 'clinical.get'] as $name) {
            $this->assertSame(AgentClinicalResourceCatalog::ids(), $toolsByName->get($name)['inputSchema']['properties']['resource_type']['enum'] ?? null);
        }
        foreach (['clinical.resolve', 'clinical.retract'] as $name) {
            $this->assertSame(AgentClinicalResourceCatalog::writableIds(), $toolsByName->get($name)['inputSchema']['properties']['resource_type']['enum'] ?? null);
        }
        $this->assertSame(
            ['name'],
            $toolsByName->get('procedures.upsert')['inputSchema']['properties']['data']['required'] ?? null,
        );
        $this->assertSame(
            ['vaccine_name'],
            $toolsByName->get('immunizations.upsert')['inputSchema']['properties']['data']['required'] ?? null,
        );
        $this->assertSame(
            ['analyte'],
            $toolsByName->get('lab_results.upsert')['inputSchema']['properties']['data']['required'] ?? null,
        );
        $this->assertFalse(
            $toolsByName->get('office_visits.upsert')['inputSchema']['properties']['data']['additionalProperties'] ?? true,
        );
        $this->assertArrayNotHasKey(
            'required',
            $toolsByName->get('procedures.update')['inputSchema']['properties']['data'] ?? [],
        );
        $this->assertSame(
            PhrHealthLog::KINDS,
            $toolsByName->get('health_logs.create')['inputSchema']['properties']['kind']['enum'] ?? null,
        );
        $this->assertSame(
            PhrRespiratoryEvent::EVENT_TYPES,
            $toolsByName->get('respiratory_events.ingest')['inputSchema']['properties']['events']['items']['properties']['event_type']['enum'] ?? null,
        );
        $resolveSchema = $toolsByName->get('clinical.resolve')['inputSchema']['properties']['external_ids'] ?? [];
        $this->assertSame('array', $resolveSchema['type'] ?? null);
        $this->assertSame(1, $resolveSchema['minItems'] ?? null);
        $this->assertSame(
            ResolveClinicalRecordsRequest::MAX_EXTERNAL_IDS,
            $resolveSchema['maxItems'] ?? null,
        );
        $this->assertSame('string', $resolveSchema['items']['type'] ?? null);
        $this->assertSame(255, $resolveSchema['items']['maxLength'] ?? null);

        $visible = $this->callTool($session, 3, 'clinical.list', [
            'resource_type' => 'office-visits',
            'patient_id' => $patient->id,
            'import_source' => 'synthetic-source-b',
        ]);
        $this->assertFalse($visible['result']['isError'] ?? true);
        $this->assertCount(1, $visible['result']['structuredContent']['data'] ?? []);
        $this->assertSame($filteredVisit->id, $visible['result']['structuredContent']['data'][0]['id'] ?? null);

        $hidden = $this->callTool($session, 4, 'clinical.get', [
            'resource_type' => 'office-visits',
            'patient_id' => $patient->id,
            'record_id' => $hiddenVisit->id,
        ]);
        $this->assertTrue($hidden['result']['isError'] ?? false);
        $this->assertSame(
            'The requested PHR resource was not found.',
            $hidden['result']['content'][0]['text'] ?? null,
        );
        $this->assertStringNotContainsString(
            'synthetic-mcp-hidden',
            json_encode($hidden, JSON_THROW_ON_ERROR),
        );

        $routeNames = AgentApiAudit::query()->pluck('route_name')->all();
        $this->assertContains('agent-api.v1.mcp', $routeNames);
        $this->assertContains('agent-api.v1.clinical.index', $routeNames);
        $this->assertContains('agent-api.v1.clinical.show', $routeNames);
    }

    public function test_mcp_discovery_hides_unauthorized_tools_and_prompts(): void
    {
        $actor = $this->user('mcp-least-privilege@example.test');
        $patient = $this->patient($actor, 'Synthetic Scope Marker Never Persist');
        Passport::actingAs($actor, [AgentApiScopes::MCP_USE]);

        $initialization = $this->mcpPost($this->initializeMessage())->assertOk();
        $instructions = $initialization->json('result.instructions');
        $this->assertIsString($instructions);
        $this->assertStringContainsString('missing tools are not authorized', $instructions);
        $this->assertStringNotContainsString('imports.review', $instructions);
        $session = $initialization->headers->get('Mcp-Session-Id');
        $this->assertIsString($session);

        $tools = $this->mcpPost([
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => [],
        ], $session)->assertOk()->json('result.tools');
        $this->assertSame(['capabilities.get'], array_column($tools, 'name'));

        $prompts = $this->mcpPost([
            'jsonrpc' => '2.0', 'id' => 3, 'method' => 'prompts/list', 'params' => [],
        ], $session)->assertOk()->json('result.prompts');
        $this->assertSame([], $prompts);

        $result = $this->callTool($session, 2, 'patients.get', ['patient_id' => $patient->id]);

        $this->assertArrayHasKey('error', $result);
        $this->assertStringNotContainsString(
            'Synthetic Scope Marker Never Persist',
            json_encode($result, JSON_THROW_ON_ERROR),
        );
    }

    public function test_mcp_import_only_guidance_does_not_advertise_clinical_writes(): void
    {
        $actor = $this->user('mcp-import-reviewer@example.test');
        Passport::actingAs($actor, [
            AgentApiScopes::MCP_USE,
            AgentApiScopes::IDENTITY_READ,
            AgentApiScopes::PATIENTS_READ,
            AgentApiScopes::CLINICAL_READ,
            AgentApiScopes::IMPORTS_READ,
            AgentApiScopes::IMPORTS_WRITE,
        ]);

        $initialization = $this->mcpPost($this->initializeMessage())->assertOk();
        $instructions = $initialization->json('result.instructions');
        $this->assertIsString($instructions);
        $this->assertStringContainsString('review-import-proposal', $instructions);
        $this->assertStringContainsString('explicit user approval', $instructions);
        $this->assertStringNotContainsString('clinical upsert', $instructions);
        $this->assertStringNotContainsString('safely-update-clinical-record', $instructions);
        $session = $initialization->headers->get('Mcp-Session-Id');
        $this->assertIsString($session);

        $prompts = $this->mcpPost([
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'prompts/list', 'params' => [],
        ], $session)->assertOk()->json('result.prompts');
        $this->assertSame(['review-import-proposal'], array_column($prompts, 'name'));
    }

    public function test_mcp_clinical_upsert_uses_the_typed_rest_write_boundary(): void
    {
        $actor = $this->user('mcp-writer@example.test');
        $patient = $this->patient($actor, 'Synthetic MCP Write Patient');
        $client = Client::query()->create([
            'name' => 'Synthetic MCP Writer',
            'secret' => null,
            'provider' => 'users',
            'redirect_uris' => ['https://client.example.test/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
        Passport::actingAs($actor, [
            AgentApiScopes::MCP_USE,
            AgentApiScopes::CLINICAL_READ,
            AgentApiScopes::CLINICAL_WRITE,
        ], 'api', $client);

        $session = $this->initializeSession();
        $created = $this->callTool($session, 2, 'procedures.upsert', [
            'patient_id' => $patient->id,
            'external_id' => 'synthetic-mcp-procedure-001',
            'source_document_id' => null,
            'expected_version' => null,
            'data' => [
                'name' => 'Synthetic MCP procedure',
                'performed_on' => '2026-01-18',
                'status' => 'completed',
            ],
        ]);
        $this->assertFalse($created['result']['isError'] ?? true, json_encode($created, JSON_THROW_ON_ERROR));
        $this->assertSame('created', $created['result']['structuredContent']['outcome'] ?? null);
        $this->assertSame(
            'agent-client:'.$client->id,
            $created['result']['structuredContent']['data']['import_source'] ?? null,
        );
        $updated = $this->callTool($session, 3, 'procedures.update', [
            'patient_id' => $patient->id,
            'record_id' => $created['result']['structuredContent']['data']['id'],
            'expected_version' => $created['result']['structuredContent']['version'],
            'data' => ['raw_text' => "## Imported procedure\n\nNormalized Markdown source text."],
        ]);
        $this->assertFalse($updated['result']['isError'] ?? true, json_encode($updated, JSON_THROW_ON_ERROR));
        $this->assertSame('updated', $updated['result']['structuredContent']['outcome'] ?? null);
        // Retrying with the version the update replaced is a conflict, and the
        // client is told how to recover rather than a generic failure.
        $stale = $this->callTool($session, 4, 'procedures.update', [
            'patient_id' => $patient->id,
            'record_id' => $created['result']['structuredContent']['data']['id'],
            'expected_version' => $created['result']['structuredContent']['version'],
            'data' => ['raw_text' => 'Synthetic stale edit.'],
        ]);
        $this->assertTrue($stale['result']['isError'] ?? false, json_encode($stale, JSON_THROW_ON_ERROR));
        $this->assertSame(
            'The clinical record changed; fetch it and retry with its current version.',
            $stale['result']['content'][0]['text'] ?? null,
        );
        $this->assertSame(
            'pending_review',
            $updated['result']['structuredContent']['data']['review_status'] ?? null,
        );
        $this->assertSame(
            "## Imported procedure\n\nNormalized Markdown source text.",
            $updated['result']['structuredContent']['data']['raw_text'] ?? null,
        );
        $this->assertDatabaseCount('phr_procedures', 1);
        $this->assertDatabaseHas('agent_api_audits', [
            'route_name' => 'agent-api.v1.clinical.procedures.upsert',
            'response_status' => 201,
        ]);
        $this->assertDatabaseHas('agent_api_audits', [
            'route_name' => 'agent-api.v1.clinical.update',
            'response_status' => 200,
        ]);

        // The receipt policy holds through MCP because the tools delegate to the
        // same REST routes: write scope alone yields identity, not contents.
        Passport::actingAs($actor, [
            AgentApiScopes::MCP_USE,
            AgentApiScopes::CLINICAL_WRITE,
        ], 'api', $client);
        $writeOnlySession = $this->initializeSession();
        $receipt = $this->callTool($writeOnlySession, 4, 'procedures.upsert', [
            'patient_id' => $patient->id,
            'external_id' => 'synthetic-mcp-receipt',
            'source_document_id' => null,
            'expected_version' => null,
            'data' => ['name' => 'Synthetic receipt procedure'],
        ]);
        $this->assertFalse($receipt['result']['isError'] ?? true, json_encode($receipt, JSON_THROW_ON_ERROR));
        $this->assertTrue($receipt['result']['structuredContent']['receipt_only'] ?? false);
        $this->assertSame(
            ['id', 'patient_id', 'review_status'],
            array_keys($receipt['result']['structuredContent']['data'] ?? []),
        );
        $this->assertStringNotContainsString(
            'Synthetic receipt procedure',
            json_encode($receipt, JSON_THROW_ON_ERROR),
        );

        Passport::actingAs($actor, [AgentApiScopes::MCP_USE], 'api', $client);
        $deniedSession = $this->initializeSession();
        $denied = $this->callTool($deniedSession, 5, 'procedures.upsert', [
            'patient_id' => $patient->id,
            'external_id' => 'synthetic-mcp-denied',
            'source_document_id' => null,
            'expected_version' => null,
            'data' => ['name' => 'Synthetic denied procedure'],
        ]);
        $this->assertArrayHasKey('error', $denied);
        $this->assertStringNotContainsString(
            'Synthetic denied procedure',
            json_encode(AgentApiAudit::query()->get()->toArray(), JSON_THROW_ON_ERROR),
        );
    }

    public function test_mcp_clinical_resolve_uses_the_typed_rest_read_boundary(): void
    {
        $actor = $this->user('mcp-resolver@example.test');
        $patient = $this->patient($actor, 'Synthetic MCP Resolve Patient');
        $client = Client::query()->create([
            'name' => 'Synthetic MCP Resolver',
            'secret' => null,
            'provider' => 'users',
            'redirect_uris' => ['https://client.example.test/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
        Passport::actingAs($actor, [
            AgentApiScopes::MCP_USE,
            AgentApiScopes::CLINICAL_READ,
            AgentApiScopes::CLINICAL_WRITE,
        ], 'api', $client);

        $session = $this->initializeSession();
        $created = $this->callTool($session, 2, 'medications.upsert', [
            'patient_id' => $patient->id,
            'external_id' => 'synthetic-mcp-resolve-medication',
            'source_document_id' => null,
            'expected_version' => null,
            'data' => ['name' => 'Synthetic MCP resolve medication', 'status' => 'active'],
        ]);
        $this->assertFalse($created['result']['isError'] ?? true, json_encode($created, JSON_THROW_ON_ERROR));

        $resolved = $this->callTool($session, 3, 'clinical.resolve', [
            'resource_type' => 'medications',
            'patient_id' => $patient->id,
            'external_ids' => ['synthetic-mcp-resolve-medication', 'synthetic-mcp-resolve-missing'],
        ]);
        $this->assertFalse($resolved['result']['isError'] ?? true, json_encode($resolved, JSON_THROW_ON_ERROR));
        $structured = $resolved['result']['structuredContent'] ?? [];
        $this->assertArrayHasKey('resolved', $structured);
        $this->assertArrayHasKey('unresolved', $structured);
        $this->assertSame(
            $created['result']['structuredContent']['data']['id'] ?? null,
            $structured['resolved']['synthetic-mcp-resolve-medication']['id'] ?? null,
        );
        $this->assertSame(
            $created['result']['structuredContent']['version'] ?? null,
            $structured['resolved']['synthetic-mcp-resolve-medication']['version'] ?? null,
        );
        $this->assertSame(['synthetic-mcp-resolve-missing'], $structured['unresolved'] ?? null);

        $this->assertDatabaseHas('agent_api_audits', [
            'route_name' => 'agent-api.v1.clinical.resolve',
            'response_status' => 200,
        ]);
    }

    /**
     * One clinical tool now serves every type, so it accepts filters that only
     * some types support. Each mismatch must be refused, never applied to the
     * wrong type or silently dropped into an unfiltered page.
     */
    public function test_generic_clinical_tools_refuse_arguments_their_resource_type_does_not_support(): void
    {
        $actor = $this->user('mcp-generic-clinical@example.test');
        $patient = $this->patient($actor, 'Synthetic MCP Generic Clinical Patient');
        Passport::actingAs($actor, [AgentApiScopes::MCP_USE, AgentApiScopes::CLINICAL_READ, AgentApiScopes::CLINICAL_WRITE]);
        $session = $this->initializeSession();

        $refusals = [
            'archived on a provenance type' => ['clinical.list', ['resource_type' => 'office-visits', 'archived' => 'only']],
            'import filter on health logs' => ['clinical.list', ['resource_type' => 'health-logs', 'import_source' => 'synthetic-source']],
            'source filter on health logs' => ['clinical.list', ['resource_type' => 'health-logs', 'source_document_id' => 1]],
            'unknown type' => ['clinical.get', ['resource_type' => 'patients', 'record_id' => 1]],
            'resolve a read-only type' => ['clinical.resolve', ['resource_type' => 'health-logs', 'external_ids' => ['synthetic-id']]],
            'retract a read-only type' => ['clinical.retract', ['resource_type' => 'health-logs', 'record_id' => 1, 'expected_version' => str_repeat('a', 64)]],
            'no type' => ['clinical.list', []],
        ];
        $id = 2;
        foreach ($refusals as $label => [$tool, $arguments]) {
            $response = $this->callTool($session, $id++, $tool, ['patient_id' => $patient->id, ...$arguments]);
            $this->assertTrue(
                isset($response['error']) || ($response['result']['isError'] ?? false) === true,
                "{$label}: ".json_encode($response, JSON_THROW_ON_ERROR),
            );
        }

        // The supported combinations still succeed.
        foreach ([['resource_type' => 'health-logs', 'archived' => 'only'], ['resource_type' => 'office-visits', 'import_source' => 'synthetic-source']] as $arguments) {
            $response = $this->callTool($session, $id++, 'clinical.list', ['patient_id' => $patient->id, ...$arguments]);
            $this->assertFalse($response['result']['isError'] ?? true, json_encode($response, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * The published external_id pattern refuses only C0/C1 controls so that
     * every client's regex engine can compile it; the REST rule behind the
     * tool still refuses the rest of \p{C}, such as a zero-width space.
     */
    public function test_mcp_external_ids_still_refuse_every_control_and_format_character(): void
    {
        $actor = $this->user('mcp-external-id-controls@example.test');
        $patient = $this->patient($actor, 'Synthetic MCP External ID Patient');
        $client = Client::query()->create([
            'name' => 'Synthetic MCP External ID Client',
            'secret' => null,
            'provider' => 'users',
            'redirect_uris' => ['https://client.example.test/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
        Passport::actingAs($actor, [AgentApiScopes::MCP_USE, AgentApiScopes::CLINICAL_WRITE], 'api', $client);
        $session = $this->initializeSession();

        // A C0 control fails the published schema; format and private-use
        // characters pass it and are refused by the REST rule instead.
        $refusals = [
            "tab\tseparated" => 'Invalid parameters',
            "zero\u{200B}width" => 'external id',
            "private\u{E000}use" => 'external id',
        ];
        $id = 2;
        foreach ($refusals as $externalId => $reason) {
            $response = $this->callTool($session, $id++, 'health_logs.create', [
                'patient_id' => $patient->id, 'external_id' => $externalId, 'name' => 'Synthetic log', 'kind' => PhrHealthLog::KINDS[0],
            ]);
            $this->assertStringContainsStringIgnoringCase(
                $reason,
                json_encode($response['error'] ?? $response['result']['content'] ?? null, JSON_THROW_ON_ERROR),
                json_encode([$externalId, $response], JSON_THROW_ON_ERROR),
            );
        }
        $this->assertSame(0, PhrHealthLog::query()->count());

        $response = $this->callTool($session, $id, 'health_logs.create', [
            'patient_id' => $patient->id, 'external_id' => 'synthetic-log-é', 'name' => 'Synthetic log', 'kind' => PhrHealthLog::KINDS[0],
        ]);
        $this->assertFalse($response['result']['isError'] ?? true, json_encode($response, JSON_THROW_ON_ERROR));
    }

    public function test_mcp_clinical_resolve_returns_an_empty_object_when_nothing_is_written_yet(): void
    {
        $actor = $this->user('mcp-resolve-empty@example.test');
        $patient = $this->patient($actor, 'Synthetic MCP Empty Resolve Patient');
        $client = Client::query()->create([
            'name' => 'Synthetic MCP Empty Resolver',
            'secret' => null,
            'provider' => 'users',
            'redirect_uris' => ['https://client.example.test/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
        Passport::actingAs($actor, [AgentApiScopes::MCP_USE, AgentApiScopes::CLINICAL_READ], 'api', $client);

        // A first synchronization pass resolves nothing. The transport keeps an
        // empty JSON object as stdClass so `{}` never becomes `[]` on the wire,
        // and the payload parser has to accept that rather than treat it as
        // response drift.
        $session = $this->initializeSession();
        $response = $this->callToolResponse($session, 2, 'clinical.resolve', [
            'resource_type' => 'medications',
            'patient_id' => $patient->id,
            'external_ids' => ['synthetic-mcp-never-written'],
        ]);
        $resolved = $response->json();

        $this->assertFalse($resolved['result']['isError'] ?? true, json_encode($resolved, JSON_THROW_ON_ERROR));
        $structured = $resolved['result']['structuredContent'] ?? [];
        $this->assertSame([], $structured['resolved'] ?? null);
        $this->assertSame(['synthetic-mcp-never-written'], $structured['unresolved'] ?? null);
        // Asserted on the wire, not on the decoded array: PHP cannot tell an
        // empty object from an empty list once decoded, so only the raw body
        // proves the client receives {} rather than [].
        $this->assertStringContainsString('"resolved":{}', (string) $response->getContent());
    }

    public function test_mcp_clinical_resolve_keeps_a_numeric_external_id_as_an_object_key(): void
    {
        $actor = $this->user('mcp-resolve-numeric@example.test');
        $patient = $this->patient($actor, 'Synthetic MCP Numeric Resolve Patient');
        $client = Client::query()->create([
            'name' => 'Synthetic MCP Numeric Resolver',
            'secret' => null,
            'provider' => 'users',
            'redirect_uris' => ['https://client.example.test/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
        Passport::actingAs($actor, [
            AgentApiScopes::MCP_USE,
            AgentApiScopes::CLINICAL_READ,
            AgentApiScopes::CLINICAL_WRITE,
        ], 'api', $client);

        $session = $this->initializeSession();
        $created = $this->callTool($session, 2, 'medications.upsert', [
            'patient_id' => $patient->id,
            'external_id' => '0',
            'source_document_id' => null,
            'expected_version' => null,
            'data' => ['name' => 'Synthetic numeric external id medication', 'status' => 'active'],
        ]);
        $this->assertFalse($created['result']['isError'] ?? true, json_encode($created, JSON_THROW_ON_ERROR));

        // PHP turns a numeric-string object key back into an integer, so a naive
        // list check would read this valid map as response drift.
        $response = $this->callToolResponse($session, 3, 'clinical.resolve', [
            'resource_type' => 'medications',
            'patient_id' => $patient->id,
            'external_ids' => ['0'],
        ]);
        $resolved = $response->json();

        $this->assertFalse($resolved['result']['isError'] ?? true, json_encode($resolved, JSON_THROW_ON_ERROR));
        $structured = $resolved['result']['structuredContent'] ?? [];
        $this->assertSame([], $structured['unresolved'] ?? null);
        $this->assertSame(
            $created['result']['structuredContent']['version'] ?? null,
            $structured['resolved'][0]['version'] ?? null,
        );
        $this->assertStringContainsString('"resolved":{"0":', (string) $response->getContent());
    }

    public function test_mcp_document_upload_uses_the_typed_multipart_rest_boundary(): void
    {
        Storage::fake(PhrDocument::STORAGE_DISK);
        $actor = $this->user('mcp-document-writer@example.test');
        $patient = $this->patient($actor, 'Synthetic MCP Document Patient');
        $client = Client::query()->create([
            'name' => 'Synthetic MCP Document Writer',
            'secret' => null,
            'provider' => 'users',
            'redirect_uris' => ['https://client.example.test/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
        Passport::actingAs($actor, [
            AgentApiScopes::MCP_USE,
            AgentApiScopes::DOCUMENTS_WRITE,
        ], 'api', $client);

        $session = $this->initializeSession();
        $created = $this->callTool($session, 2, 'documents.upload', [
            'patient_id' => $patient->id,
            'external_id' => 'synthetic-mcp-document-001',
            'filename' => 'synthetic.pdf',
            'content_base64' => base64_encode('%PDF-1.4 synthetic MCP document'),
            'document_type' => 'lab_report',
        ]);

        $this->assertFalse($created['result']['isError'] ?? true);
        $this->assertSame('created', $created['result']['structuredContent']['outcome'] ?? null);
        $this->assertSame(
            ['id', 'patient_id', 'processing_state'],
            array_keys($created['result']['structuredContent']['data'] ?? []),
        );
        $document = PhrDocument::query()->sole();
        $this->assertSame('agent-client:'.$client->id, $document->import_source);
        $this->assertSame([], $document->tags);
        $this->assertIsString($document->storage_path);
        Storage::disk(PhrDocument::STORAGE_DISK)->assertExists($document->storage_path);
        $this->assertDatabaseHas('agent_api_audits', [
            'route_name' => 'agent-api.v1.documents.store',
            'response_status' => 201,
        ]);
        $this->assertStringNotContainsString(
            'synthetic MCP document',
            json_encode(AgentApiAudit::query()->get()->toArray(), JSON_THROW_ON_ERROR),
        );
    }

    public function test_mcp_imports_create_returns_a_structured_import_for_a_ccda_document(): void
    {
        Storage::fake(PhrDocument::STORAGE_DISK);
        Queue::fake();
        $actor = $this->user('mcp-ccda-writer@example.test');
        $patient = $this->patient($actor, 'Synthetic MCP C-CDA Patient');
        $xml = PhrCcdaSyntheticDocument::xml();
        $path = "patients/{$patient->id}/documents/synthetic/summary.xml";
        Storage::disk(PhrDocument::STORAGE_DISK)->put($path, $xml);
        $document = PhrDocument::query()->create([
            'patient_id' => $patient->id, 'user_id' => $actor->id, 'uploaded_by_user_id' => $actor->id,
            'title' => 'Synthetic MCP C-CDA', 'document_type' => 'other', 'original_filename' => 'summary.xml',
            'storage_disk' => PhrDocument::STORAGE_DISK, 'storage_path' => $path, 'mime_type' => 'application/xml',
            'byte_size' => strlen($xml), 'file_hash' => hash('sha256', $xml), 'source' => 'manual_upload',
        ]);
        $client = Client::query()->create([
            'name' => 'Synthetic MCP C-CDA Writer', 'secret' => null, 'provider' => 'users',
            'redirect_uris' => ['https://client.example.test/callback'], 'grant_types' => ['authorization_code', 'refresh_token'], 'revoked' => false,
        ]);
        Passport::actingAs($actor, [AgentApiScopes::MCP_USE, AgentApiScopes::IMPORTS_WRITE], 'api', $client);

        $created = $this->callTool($this->initializeSession(), 2, 'imports.create', ['patient_id' => $patient->id, 'document_id' => $document->id]);

        $this->assertFalse($created['result']['isError'] ?? true, json_encode($created, JSON_THROW_ON_ERROR));
        $this->assertSame('structured_import', $created['result']['structuredContent']['resource_type'] ?? null);
        $this->assertSame('imported', $created['result']['structuredContent']['outcome'] ?? null);
        $this->assertGreaterThan(0, $created['result']['structuredContent']['data']['import']['created'] ?? 0);
        $this->assertGreaterThan(0, PhrImmunization::query()->where('patient_id', $patient->id)->count());
        Queue::assertNotPushed(ParseImportJob::class);
    }

    public function test_mcp_import_tools_use_the_typed_rest_workflow(): void
    {
        Storage::fake(PhrDocument::STORAGE_DISK);
        Storage::fake('s3');
        Queue::fake();
        $actor = $this->user('mcp-import-writer@example.test');
        $patient = $this->patient($actor, 'Synthetic MCP Import Patient');
        $path = "patients/{$patient->id}/documents/synthetic/import.pdf";
        Storage::disk(PhrDocument::STORAGE_DISK)->put($path, '%PDF-1.4 synthetic MCP import');
        $document = PhrDocument::query()->create([
            'patient_id' => $patient->id,
            'user_id' => $actor->id,
            'uploaded_by_user_id' => $actor->id,
            'title' => 'Synthetic MCP import',
            'document_type' => 'lab_report',
            'original_filename' => 'synthetic-import.pdf',
            'storage_disk' => PhrDocument::STORAGE_DISK,
            'storage_path' => $path,
            'mime_type' => 'application/pdf',
            'byte_size' => 29,
            'file_hash' => hash('sha256', '%PDF-1.4 synthetic MCP import'),
            'source' => 'manual_upload',
        ]);
        $client = Client::query()->create([
            'name' => 'Synthetic MCP Import Writer',
            'secret' => null,
            'provider' => 'users',
            'redirect_uris' => ['https://client.example.test/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
        Passport::actingAs($actor, [
            AgentApiScopes::MCP_USE,
            AgentApiScopes::IMPORTS_READ,
            AgentApiScopes::IMPORTS_WRITE,
        ], 'api', $client);

        $session = $this->initializeSession();
        $created = $this->callTool($session, 2, 'imports.create', [
            'patient_id' => $patient->id,
            'document_id' => $document->id,
        ]);
        $this->assertFalse($created['result']['isError'] ?? true);
        // A connected client extracts for itself: nothing is queued.
        $this->assertSame('client_extraction_required', $created['result']['structuredContent']['outcome'] ?? null);
        Queue::assertNothingPushed();
        $job = GenAiImportJob::query()->create([
            'user_id' => $actor->id, 'job_type' => 'phr_document', 'file_hash' => $document->file_hash,
            'original_filename' => 'synthetic.pdf', 's3_path' => 'genai-import/synthetic', 'mime_type' => 'application/pdf',
            'file_size_bytes' => 1, 'context_json' => json_encode(['patient_id' => $patient->id, 'document_id' => $document->id], JSON_THROW_ON_ERROR),
            'status' => 'pending',
        ]);
        $document->update(['genai_job_id' => $job->id]);

        $job->update(['status' => 'parsed', 'parsed_at' => now()]);
        $proposal = GenAiImportResult::query()->create([
            'job_id' => $job->id,
            'result_index' => 0,
            'result_json' => json_encode(['analyte' => 'Synthetic MCP proposal'], JSON_THROW_ON_ERROR),
            'status' => 'pending_review',
            'produced_by' => 'synthetic',
        ]);
        $shown = $this->callTool($session, 3, 'imports.get', [
            'patient_id' => $patient->id,
            'import_id' => $job->id,
        ]);
        $this->assertSame(
            'Synthetic MCP proposal',
            $shown['result']['structuredContent']['data']['results'][0]['data']['analyte'] ?? null,
        );

        $reviewed = $this->callTool($session, 4, 'imports.review', [
            'patient_id' => $patient->id,
            'import_id' => $job->id,
            'result_id' => $proposal->id,
            'action' => 'reject',
        ]);
        $this->assertFalse($reviewed['result']['isError'] ?? true, json_encode($reviewed, JSON_THROW_ON_ERROR));
        $this->assertSame('rejected', $reviewed['result']['structuredContent']['outcome'] ?? null);
        $this->assertSame(
            'Synthetic MCP proposal',
            $reviewed['result']['structuredContent']['data']['data']['analyte'] ?? null,
        );
        $this->assertSame('skipped', $proposal->refresh()->status);
        $this->assertDatabaseHas('agent_api_audits', [
            'route_name' => 'agent-api.v1.imports.results.review',
            'response_status' => 200,
        ]);
        $this->assertStringNotContainsString(
            'Synthetic MCP proposal',
            json_encode(AgentApiAudit::query()->get()->toArray(), JSON_THROW_ON_ERROR),
        );
    }

    public function test_mcp_health_and_device_tools_use_the_typed_rest_workflow(): void
    {
        $actor = $this->user('mcp-health-device@example.test');
        $patient = $this->patient($actor, 'Synthetic MCP Health Device Patient');
        $client = Client::query()->create([
            'name' => 'Synthetic MCP Health Device Client',
            'secret' => null,
            'provider' => 'users',
            'redirect_uris' => ['https://client.example.test/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
        Passport::actingAs($actor, [
            AgentApiScopes::MCP_USE,
            AgentApiScopes::CLINICAL_READ,
            AgentApiScopes::CLINICAL_WRITE,
        ], 'api', $client);

        $session = $this->initializeSession();
        $log = $this->callTool($session, 2, 'health_logs.create', [
            'patient_id' => $patient->id,
            'external_id' => 'synthetic-mcp-log',
            'name' => 'Synthetic MCP journal',
            'kind' => 'symptom',
        ]);
        $this->assertFalse($log['result']['isError'] ?? true, json_encode($log, JSON_THROW_ON_ERROR));
        $logId = (int) ($log['result']['structuredContent']['data']['id'] ?? 0);
        $entryResponse = $this->callToolResponse($session, 3, 'health_log_entries.append', [
            'patient_id' => $patient->id,
            'health_log_id' => $logId,
            'external_id' => 'synthetic-mcp-entry',
            'occurred_at' => '2026-08-16T13:00:00Z',
            'title' => 'Synthetic MCP observation',
            'tags' => ['synthetic'],
            'details' => ['metadata' => (object) []],
        ]);
        $entry = $entryResponse->json();
        $this->assertFalse($entry['result']['isError'] ?? true, json_encode($entry, JSON_THROW_ON_ERROR));
        $entryWirePayload = json_decode($entryResponse->getContent(), false, flags: JSON_THROW_ON_ERROR);
        $this->assertIsObject($entryWirePayload->result->structuredContent->data->details->metadata);
        $invalidDetails = $this->callTool($session, 4, 'health_log_entries.append', [
            'patient_id' => $patient->id,
            'health_log_id' => $logId,
            'external_id' => 'synthetic-mcp-array-details',
            'occurred_at' => '2026-08-16T13:01:00Z',
            'details' => [],
        ]);
        $this->assertStringContainsString(
            'Invalid parameters',
            $invalidDetails['error']['message'] ?? '',
        );
        $listed = $this->callTool($session, 5, 'health_log_entries.list', [
            'patient_id' => $patient->id,
            'health_log_id' => $logId,
        ]);
        $this->assertSame(
            'Synthetic MCP observation',
            $listed['result']['structuredContent']['data'][0]['title'] ?? null,
        );

        $ingested = $this->callTool($session, 6, 'respiratory_events.ingest', [
            'patient_id' => $patient->id,
            'events' => [[
                'client_event_uuid' => 'synthetic-mcp-respiratory',
                'event_type' => 'cough',
                'occurred_at' => '2026-08-16T13:05:00Z',
                'source' => 'desktop-mac',
            ]],
        ]);
        $this->assertFalse($ingested['result']['isError'] ?? true, json_encode($ingested, JSON_THROW_ON_ERROR));
        $this->assertSame('accepted', $ingested['result']['structuredContent']['results'][0]['status'] ?? null);
        $this->assertDatabaseCount('phr_health_log_entries', 1);
        $this->assertDatabaseCount('phr_respiratory_events', 1);
        $this->assertDatabaseHas('agent_api_audits', [
            'route_name' => 'agent-api.v1.respiratory-events.batch',
            'response_status' => 200,
        ]);
    }

    public function test_mcp_patients_create_uses_the_typed_rest_write_boundary(): void
    {
        $actor = $this->user('mcp-patient-creator@example.test');
        $client = Client::query()->create([
            'name' => 'Synthetic MCP Patient Creator',
            'secret' => null,
            'provider' => 'users',
            'redirect_uris' => ['https://client.example.test/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
        Passport::actingAs($actor, [AgentApiScopes::MCP_USE, AgentApiScopes::PATIENTS_WRITE], 'api', $client);

        $session = $this->initializeSession();
        $created = $this->callTool($session, 2, 'patients.create', [
            'display_name' => 'Synthetic MCP Created Patient',
            'relationship' => 'child',
            'birth_date' => '2015-06-01',
            'sex_at_birth' => 'female',
        ]);
        $this->assertFalse($created['result']['isError'] ?? true, json_encode($created, JSON_THROW_ON_ERROR));
        $this->assertSame(
            'Synthetic MCP Created Patient',
            $created['result']['structuredContent']['data']['display_name'] ?? null,
        );
        $this->assertSame(
            PhrPatientUserAccess::LEVEL_OWNER,
            $created['result']['structuredContent']['data']['access']['level'] ?? null,
        );
        $patientId = $created['result']['structuredContent']['data']['id'] ?? null;
        $this->assertDatabaseHas('phr_patients', [
            'id' => $patientId,
            'owner_user_id' => $actor->id,
        ]);
        $this->assertDatabaseHas('phr_patient_user_access', [
            'patient_id' => $patientId,
            'user_id' => $actor->id,
            'access_level' => PhrPatientUserAccess::LEVEL_OWNER,
        ]);

        // The tool has no deduplication key, so an identical second call writes a
        // second profile for the same person. That is why it must not advertise
        // itself as idempotent: a harness retrying an unknown outcome would
        // silently split a patient's longitudinal record.
        $repeated = $this->callTool($session, 3, 'patients.create', [
            'display_name' => 'Synthetic MCP Created Patient',
            'relationship' => 'child',
            'birth_date' => '2015-06-01',
            'sex_at_birth' => 'female',
        ]);
        $this->assertFalse($repeated['result']['isError'] ?? true, json_encode($repeated, JSON_THROW_ON_ERROR));
        $this->assertNotSame($patientId, $repeated['result']['structuredContent']['data']['id'] ?? null);
        $this->assertSame(2, PhrPatient::query()->where('display_name', 'Synthetic MCP Created Patient')->count());

        $advertised = collect($this->mcpPost([
            'jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/list', 'params' => [],
        ], $session)->assertOk()->json('result.tools'))
            ->firstWhere('name', 'patients.create');
        $this->assertIsArray($advertised);
        $this->assertFalse($advertised['annotations']['readOnlyHint'] ?? null);
        $this->assertFalse($advertised['annotations']['idempotentHint'] ?? null);

        Passport::actingAs($actor, [AgentApiScopes::MCP_USE], 'api', $client);
        $deniedSession = $this->initializeSession();
        $tools = $this->mcpPost([
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => [],
        ], $deniedSession)->assertOk()->json('result.tools');
        $this->assertNotContains('patients.create', array_column($tools, 'name'));
    }

    public function test_mcp_sessions_are_isolated_by_oauth_token(): void
    {
        $first = $this->user('mcp-session-first@example.test');
        $second = $this->user('mcp-session-second@example.test');
        Passport::actingAs($first, [AgentApiScopes::MCP_USE]);
        $session = $this->initializeSession();

        Passport::actingAs($second, [AgentApiScopes::MCP_USE]);
        $response = $this->mcpPost([
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => [],
        ], $session)->assertNotFound();

        $this->assertStringNotContainsString($first->email, $response->getContent());
        $this->assertStringNotContainsString($second->email, $response->getContent());
    }

    /**
     * Each protocol session serves only the credential that opened it. The cache
     * namespace per credential is the first wall; the SDK's principal binding
     * (CredentialSessionNamespace::principal(), passed by AgentMcpController) is the
     * second, so a session that reaches another credential's namespace is still refused.
     */
    public function test_a_session_copied_into_another_credentials_namespace_is_still_refused(): void
    {
        $first = $this->user('mcp-session-copy-first@example.test');
        Passport::actingAs($first, [AgentApiScopes::MCP_USE]);
        $session = $this->initializeSession();
        $list = ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => []];
        $this->mcpPost($list, $session)->assertOk()->assertJsonStructure(['result' => ['tools']]);
        $firstPrefix = $this->sessionPrefix($first);
        $stored = Cache::get($firstPrefix.$session);
        $this->assertNotNull($stored, 'The session is stored under its credential\'s prefix.');

        $second = $this->user('mcp-session-copy-second@example.test');
        Passport::actingAs($second, [AgentApiScopes::MCP_USE]);
        $secondPrefix = $this->sessionPrefix($second);
        $this->assertNotSame($firstPrefix, $secondPrefix);
        Cache::put($secondPrefix.$session, $stored, 600);

        $this->mcpPost($list, $session)->assertNotFound()->assertJsonMissingPath('result');
    }

    /**
     * MCP removed batching in 2025-06-18 and mcp/sdk 0.10 refuses it on every revision.
     * The bridge edge answers any JSON array body, a batch of one included, with 400 and
     * -32600 before authentication, so nothing in it runs and no challenge is issued.
     */
    public function test_a_json_rpc_batch_is_refused_at_the_edge_before_authentication(): void
    {
        $this->postJson('/api/v1/mcp', [$this->initializeMessage()], ['Mcp-Protocol-Version' => '2025-06-18'])
            ->assertStatus(400)
            ->assertJsonPath('error.code', -32600)
            ->assertJsonPath('id', null)
            ->assertHeaderMissing('WWW-Authenticate');

        $actor = $this->user('mcp-batch@example.test');
        Passport::actingAs($actor, [AgentApiScopes::MCP_USE]);
        $session = $this->initializeSession();
        $list = ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => []];
        $this->mcpPost([$list, [...$list, 'id' => 3]], $session, ['Mcp-Protocol-Version' => '2025-03-26'])
            ->assertStatus(400)
            ->assertJsonPath('error.code', -32600)
            ->assertJsonMissingPath('result');
        $this->mcpPost($list, $session)->assertOk()->assertJsonStructure(['result' => ['tools']]);
    }

    public function test_transport_rejects_invalid_origins_protocol_versions_and_oversized_bodies(): void
    {
        $actor = $this->user('mcp-transport@example.test');
        Passport::actingAs($actor, [AgentApiScopes::MCP_USE]);

        $this->withHeader('Origin', 'https://untrusted.example.test')
            ->mcpPost($this->initializeMessage())
            ->assertForbidden();
        $this->flushHeaders();
        $this->mcpPost($this->initializeMessage(), headers: ['Mcp-Protocol-Version' => '1900-01-01'])
            ->assertBadRequest();

        config(['agent_api.mcp_max_body_bytes' => 128]);
        $this->mcpPost([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => [],
                'clientInfo' => ['name' => str_repeat('x', 200), 'version' => '1'],
            ],
        ])->assertStatus(413);
    }

    public function test_transport_caps_complete_non_streamed_responses(): void
    {
        config(['agent_api.mcp_max_response_body_bytes' => 1]);
        $actor = $this->user('mcp-response-cap@example.test');
        Passport::actingAs($actor, [AgentApiScopes::MCP_USE]);

        $this->mcpPost($this->initializeMessage())
            ->assertInternalServerError()
            ->assertJsonPath('error.message', 'MCP response exceeds the configured limit.');
    }

    public function test_mcp_requires_an_exact_browser_origin_match(): void
    {
        config([
            'app.url' => 'https://phr.example.test',
            'agent_api.mcp_allowed_origins' => ['https://client.example.test:443'],
        ]);
        $actor = $this->user('mcp-origin-policy@example.test');
        Passport::actingAs($actor, [AgentApiScopes::MCP_USE]);

        $this->withHeader('Origin', 'http://client.example.test:443')
            ->postJson('https://phr.example.test/api/v1/mcp', $this->initializeMessage(), [
                'Mcp-Protocol-Version' => '2025-06-18',
            ])
            ->assertForbidden()
            ->assertHeaderMissing('Access-Control-Allow-Origin');

        $this->withHeader('Origin', 'https://client.example.test:444')
            ->postJson('https://phr.example.test/api/v1/mcp', $this->initializeMessage(), [
                'Mcp-Protocol-Version' => '2025-06-18',
            ])
            ->assertForbidden()
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_mcp_checks_service_host_independently_from_browser_origin(): void
    {
        config([
            'app.url' => 'https://phr.example.test',
            'agent_api.mcp_allowed_origins' => ['https://client.example.test'],
        ]);
        $actor = $this->user('mcp-host-policy@example.test');
        Passport::actingAs($actor, [AgentApiScopes::MCP_USE]);

        $this->withHeader('Origin', 'https://client.example.test')
            ->postJson('https://client.example.test/api/v1/mcp', $this->initializeMessage(), [
                'Mcp-Protocol-Version' => '2025-06-18',
            ])
            ->assertForbidden();
    }

    public function test_mcp_rejects_query_string_credentials_before_authentication(): void
    {
        $response = $this->postJson('/api/v1/mcp?access_token=synthetic-secret', $this->initializeMessage(), [
            'Mcp-Protocol-Version' => '2025-06-18',
        ]);

        $response->assertBadRequest()
            ->assertHeader('Cache-Control', 'no-store, private');
        self::assertPrivateMcpResponse($response->baseResponse);
        $this->assertStringNotContainsString('synthetic-secret', $response->getContent());
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function callTool(string $session, int $id, string $name, array $arguments): array
    {
        return $this->callToolResponse($session, $id, $name, $arguments)->json();
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return TestResponse<Response>
     */
    private function callToolResponse(string $session, int $id, string $name, array $arguments): TestResponse
    {
        return $this->mcpPost([
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $arguments],
        ], $session)->assertOk();
    }

    private function initializeSession(): string
    {
        $response = $this->mcpPost($this->initializeMessage())->assertOk();
        $session = $response->headers->get('Mcp-Session-Id');
        $this->assertIsString($session);
        $this->assertNotSame('', $session);

        return $session;
    }

    /** @return array<string, mixed> */
    private function initializeMessage(): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => [],
                'clientInfo' => ['name' => 'Synthetic MCP Test Client', 'version' => '1.0.0'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function mcpPost(array $message, ?string $session = null, array $headers = []): TestResponse
    {
        $headers = ['Mcp-Protocol-Version' => '2025-06-18', ...$headers];
        if ($session !== null) {
            $headers['Mcp-Session-Id'] = $session;
        }

        // These tests read definitions of tools outside the core, so they list every
        // authorized tool; a tools/call never depends on what is listed.
        $path = ($message['method'] ?? null) === 'tools/list' ? '/api/v1/mcp?toolsets=all' : '/api/v1/mcp';

        return $this->postJson($path, $message, $headers);
    }

    private function sessionPrefix(User $user): string
    {
        $request = Request::create('/api/v1/mcp', 'POST');
        $request->setUserResolver(static fn (): User => $user);

        return CredentialSessionNamespace::prefix($request, AgentMcpServerFactory::SESSION_PREFIX);
    }

    private function user(string $email): User
    {
        return User::factory()->create([
            'name' => 'Synthetic MCP User',
            'email' => $email,
            'user_role' => 'user',
        ]);
    }

    private function patient(User $owner, string $displayName): PhrPatient
    {
        $patient = PhrPatient::query()->create([
            'owner_user_id' => $owner->id,
            'display_name' => $displayName,
            'relationship' => 'self',
            'birth_date' => '2000-01-01',
            'sex_at_birth' => 'unknown',
        ]);
        PhrPatientUserAccess::query()->create([
            'patient_id' => $patient->id,
            'user_id' => $owner->id,
            'access_level' => PhrPatientUserAccess::LEVEL_OWNER,
            'granted_by_user_id' => $owner->id,
            'granted_at' => now(),
        ]);

        return $patient;
    }
}
