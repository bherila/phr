<?php

namespace Tests\Unit\Services;

use App\DataTransferObjects\AgentApi\ClinicalUpsertData;
use App\DataTransferObjects\AgentApi\DocumentUploadData;
use App\DataTransferObjects\AgentApi\HealthLogCreateData;
use App\DataTransferObjects\AgentApi\HealthLogEntryAppendData;
use App\DataTransferObjects\AgentApi\ImportReviewData;
use App\DataTransferObjects\AgentApi\RespiratoryEventBatchData;
use App\Services\AgentApi\Client\AgentApiReadDao;
use App\Services\AgentApi\Client\AgentApiWriteDao;
use Bherila\McpLaravelBridge\Http\AgentApiMultipart;
use Bherila\McpLaravelBridge\Http\AgentApiTransport;
use Bherila\McpLaravelBridge\Http\AgentApiTransportResponse;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\TestCase;

final class AgentApiReadDaoTest extends TestCase
{
    public function test_it_builds_a_bounded_query_without_null_placeholders(): void
    {
        $transport = new RecordingAgentApiTransport(new AgentApiTransportResponse(200, [
            'data' => [['id' => 7]],
            'pagination' => ['limit' => 10, 'has_more' => false, 'next_cursor' => null],
        ]));
        $dao = new AgentApiReadDao($transport);

        $payload = $dao->patients(limit: 10, updatedAfter: '2026-08-16T00:00:00Z')->toArray();

        $this->assertSame([['id' => 7]], $payload['data']);
        $this->assertSame('GET', $transport->method);
        $this->assertSame('patients', $transport->path);
        $this->assertSame([
            'limit' => 10,
            'updated_after' => '2026-08-16T00:00:00Z',
            'archived' => 'include',
        ], $transport->query);
    }

    public function test_it_rejects_a_malformed_page_at_the_dao_boundary(): void
    {
        $dao = new AgentApiReadDao(new RecordingAgentApiTransport(new AgentApiTransportResponse(200, [
            'data' => ['not-an-object'],
            'pagination' => ['limit' => 25, 'has_more' => false, 'next_cursor' => null],
        ])));

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('The PHR API returned an invalid response.');
        $dao->patients();
    }

    public function test_it_rejects_a_json_list_resolution_map_at_the_dao_boundary(): void
    {
        // The resolver contract is a JSON object keyed by external ID. An empty
        // object decodes to stdClass, so a PHP list here can only mean the
        // response drifted to `[]` -- the one shape AgentApiJson exists to keep
        // distinct from `{}`.
        $dao = new AgentApiReadDao(new RecordingAgentApiTransport(new AgentApiTransportResponse(200, [
            'resource_type' => 'medication',
            'patient_id' => 4,
            'resolved' => [],
            'unresolved' => [],
        ])));

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('The PHR API returned an invalid response.');
        $dao->resolveClinicalRecords(4, 'medications', ['synthetic-external-1']);
    }

    public function test_it_accepts_an_empty_object_resolution_map_at_the_dao_boundary(): void
    {
        // A client's first synchronization pass resolves nothing, so `{}` is the
        // most common resolver response there is and must survive the boundary.
        $dao = new AgentApiReadDao(new RecordingAgentApiTransport(new AgentApiTransportResponse(200, [
            'resource_type' => 'medication',
            'patient_id' => 4,
            'resolved' => (object) [],
            'unresolved' => ['synthetic-external-1'],
        ])));

        $payload = $dao->resolveClinicalRecords(4, 'medications', ['synthetic-external-1'])->toArray();

        $this->assertEquals((object) [], $payload['resolved']);
        $this->assertSame(['synthetic-external-1'], $payload['unresolved']);
    }

    public function test_it_maps_rest_failures_without_copying_response_content(): void
    {
        $dao = new AgentApiReadDao(new RecordingAgentApiTransport(new AgentApiTransportResponse(403, [
            'message' => 'Synthetic value that must not escape',
        ])));

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('This connection lacks the required permission.');
        $dao->patient(1);
    }

    public function test_a_conflict_tells_the_client_what_to_do(): void
    {
        $dao = new AgentApiReadDao(new RecordingAgentApiTransport(new AgentApiTransportResponse(409, [
            'message' => 'The clinical record changed; fetch it and retry with its current version.',
        ])));

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('The clinical record changed; fetch it and retry with its current version.');
        $dao->patient(1);
    }

    public function test_a_validation_refusal_names_the_first_failing_field(): void
    {
        $dao = new AgentApiReadDao(new RecordingAgentApiTransport(new AgentApiTransportResponse(422, [
            'message' => 'The limit field must not be greater than 100. (and 1 more error)',
            'errors' => ['limit' => ['The limit field must not be greater than 100.'], 'cursor' => ['The cursor is invalid.']],
        ])));

        try {
            $dao->patient(1);
            $this->fail('A 422 must throw.');
        } catch (ToolCallException $exception) {
            $this->assertSame('The limit field must not be greater than 100. (and 1 more error) The limit field must not be greater than 100.', $exception->getMessage());
        }
    }

    public function test_a_refusal_without_a_message_or_with_an_oversized_one_stays_bounded(): void
    {
        foreach ([
            [new AgentApiTransportResponse(422, null), 'The PHR API rejected one or more request values.'],
            [new AgentApiTransportResponse(409, ['message' => ['not' => 'a string']]), 'The PHR API rejected the request because its current state conflicts.'],
        ] as [$response, $expected]) {
            try {
                (new AgentApiReadDao(new RecordingAgentApiTransport($response)))->patient(1);
                $this->fail('A refusal must throw.');
            } catch (ToolCallException $exception) {
                $this->assertSame($expected, $exception->getMessage());
            }
        }

        try {
            (new AgentApiReadDao(new RecordingAgentApiTransport(new AgentApiTransportResponse(409, ['message' => str_repeat('x', 2000)."\n\u{0007}"]))))->patient(1);
            $this->fail('A refusal must throw.');
        } catch (ToolCallException $exception) {
            $this->assertLessThanOrEqual(500, mb_strwidth($exception->getMessage()));
            $this->assertDoesNotMatchRegularExpression('/[[:cntrl:]]/', $exception->getMessage());
        }
    }

    public function test_write_dao_preserves_nullable_concurrency_fields_and_validates_its_response(): void
    {
        $transport = new RecordingAgentApiTransport(new AgentApiTransportResponse(201, [
            'resource_type' => 'procedures',
            'patient_id' => 7,
            'outcome' => 'created',
            'version' => str_repeat('a', 64),
            'data' => ['id' => 11],
        ]));
        $dao = new AgentApiWriteDao($transport);
        $command = ClinicalUpsertData::fromValidated('procedures', [
            'external_id' => 'synthetic-external-id',
            'source_document_id' => null,
            'expected_version' => null,
            'data' => ['name' => 'Synthetic typed procedure'],
        ]);

        $payload = $dao->clinicalUpsert(7, $command)->toArray();

        $this->assertSame('created', $payload['outcome']);
        $this->assertSame('PUT', $transport->method);
        $this->assertSame('patients/7/procedures', $transport->path);
        $this->assertSame([
            'external_id' => 'synthetic-external-id',
            'source_document_id' => null,
            'expected_version' => null,
            'data' => ['name' => 'Synthetic typed procedure'],
        ], $transport->json);
    }

    public function test_write_dao_builds_a_typed_multipart_document_upload(): void
    {
        $transport = new RecordingAgentApiTransport(new AgentApiTransportResponse(201, [
            'resource_type' => 'document',
            'patient_id' => 7,
            'outcome' => 'created',
            'data' => ['id' => 12],
        ]));
        $dao = new AgentApiWriteDao($transport);
        $command = DocumentUploadData::fromBase64([
            'external_id' => 'synthetic-document-id',
            'filename' => 'synthetic.pdf',
            'content_base64' => base64_encode('%PDF-1.4 synthetic'),
            'title' => null,
            'document_type' => 'lab_report',
            'observed_at' => null,
            'summary' => null,
            'tags' => ['synthetic'],
        ]);

        $payload = $dao->documentUpload(7, $command)->toArray();

        $this->assertSame('created', $payload['outcome']);
        $this->assertSame('POST', $transport->method);
        $this->assertSame('patients/7/documents', $transport->path);
        $this->assertSame('synthetic-document-id', $transport->multipart?->fields['external_id']);
        $this->assertSame('%PDF-1.4 synthetic', $transport->multipart?->files['file']->contents);
    }

    public function test_read_dao_builds_typed_import_queries(): void
    {
        $transport = new RecordingAgentApiTransport(new AgentApiTransportResponse(200, [
            'resource_type' => 'import_job',
            'patient_id' => 7,
            'data' => [],
            'pagination' => ['limit' => 10, 'has_more' => false, 'next_cursor' => null],
        ]));

        $payload = (new AgentApiReadDao($transport))->imports(7, 10, 'synthetic-cursor', 'failed')->toArray();

        $this->assertSame('import_job', $payload['resource_type']);
        $this->assertSame('GET', $transport->method);
        $this->assertSame('patients/7/imports', $transport->path);
        $this->assertSame([
            'limit' => 10,
            'cursor' => 'synthetic-cursor',
            'status' => 'failed',
        ], $transport->query);
    }

    public function test_write_dao_builds_typed_import_review(): void
    {
        $transport = new RecordingAgentApiTransport(new AgentApiTransportResponse(200, [
            'resource_type' => 'import_result',
            'patient_id' => 7,
            'job_id' => 12,
            'outcome' => 'accepted',
            'import' => ['created' => 1, 'updated' => 0, 'skipped' => 0, 'documents' => 0],
            'data' => ['id' => 15, 'status' => 'imported'],
        ]));
        $review = ImportReviewData::make('accept', ['analyte' => 'Synthetic corrected result']);

        $payload = (new AgentApiWriteDao($transport))->importReview(7, 12, 15, $review)->toArray();

        $this->assertSame('accepted', $payload['outcome']);
        $this->assertSame('POST', $transport->method);
        $this->assertSame('patients/7/imports/12/results/15/review', $transport->path);
        $this->assertSame([
            'action' => 'accept',
            'payload' => ['analyte' => 'Synthetic corrected result'],
        ], $transport->json);
    }

    public function test_health_and_device_daos_keep_nested_routes_and_payloads_typed(): void
    {
        $pageTransport = new RecordingAgentApiTransport(new AgentApiTransportResponse(200, [
            'resource_type' => 'health-log-entry',
            'patient_id' => 7,
            'health_log_id' => 9,
            'data' => [],
            'pagination' => ['limit' => 10, 'has_more' => false, 'next_cursor' => null],
        ]));
        (new AgentApiReadDao($pageTransport))->healthLogEntries(
            7,
            9,
            10,
            occurredAfter: '2026-08-16T00:00:00Z',
        );
        $this->assertSame('patients/7/health-logs/9/entries', $pageTransport->path);
        $this->assertSame([
            'limit' => 10,
            'occurred_after' => '2026-08-16T00:00:00Z',
        ], $pageTransport->query);

        $mutationTransport = new RecordingAgentApiTransport(new AgentApiTransportResponse(201, [
            'resource_type' => 'health-log-entry',
            'patient_id' => 7,
            'health_log_id' => 9,
            'outcome' => 'created',
            'data' => ['id' => 11],
        ]));
        $entry = HealthLogEntryAppendData::fromValidated([
            'external_id' => 'synthetic-entry',
            'occurred_at' => '2026-08-16T01:00:00Z',
        ]);
        (new AgentApiWriteDao($mutationTransport))->healthLogEntryAppend(7, 9, $entry);
        $this->assertSame('patients/7/health-logs/9/entries', $mutationTransport->path);
        $this->assertSame('synthetic-entry', $mutationTransport->json['external_id'] ?? null);
        $this->assertSame([], $mutationTransport->json['tags'] ?? null);

        $batchTransport = new RecordingAgentApiTransport(new AgentApiTransportResponse(200, [
            'resource_type' => 'respiratory-event-batch',
            'patient_id' => 7,
            'results' => [['uuid' => 'synthetic-event', 'status' => 'accepted']],
        ]));
        $batch = RespiratoryEventBatchData::from([[
            'client_event_uuid' => 'synthetic-event',
            'event_type' => 'cough',
            'occurred_at' => '2026-08-16T02:00:00Z',
        ]]);
        (new AgentApiWriteDao($batchTransport))->respiratoryEventsIngest(7, $batch);
        $this->assertSame('patients/7/respiratory-events/batch', $batchTransport->path);
        $this->assertSame($batch->events, $batchTransport->json['events'] ?? null);

        $log = HealthLogCreateData::fromValidated([
            'external_id' => 'synthetic-log',
            'name' => 'Synthetic log',
            'kind' => 'custom',
        ]);
        $this->assertNull($log->attributes['description']);
        $this->assertNull($log->attributes['archived_at']);
    }
}

final class RecordingAgentApiTransport implements AgentApiTransport
{
    public ?string $method = null;

    public ?string $path = null;

    /** @var array<string, scalar|list<scalar>|null> */
    public array $query = [];

    /** @var array<string, mixed>|null */
    public ?array $json = null;

    public ?AgentApiMultipart $multipart = null;

    public function __construct(private readonly AgentApiTransportResponse $response) {}

    public function send(
        string $method,
        string $path,
        array $query = [],
        ?array $json = null,
        ?AgentApiMultipart $multipart = null,
        array $headers = [],
    ): AgentApiTransportResponse {
        $this->method = $method;
        $this->path = $path;
        $this->query = $query;
        $this->json = $json;
        $this->multipart = $multipart;

        return $this->response;
    }
}
