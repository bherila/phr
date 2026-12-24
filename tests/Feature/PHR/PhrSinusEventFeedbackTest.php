<?php

namespace Tests\Feature\PHR;

use App\Http\Controllers\PHR\SinusEnrollmentController;
use App\Models\PhrRespiratoryEvent;
use App\Models\PhrSinusEnrollment;
use App\Models\PhrSinusEventFeedback;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class PhrSinusEventFeedbackTest extends TestCase
{
    private const string EARLY = '2026-07-01T09:00:00.000001Z';

    private const string LATE = '2026-07-01T09:00:00.000002Z';

    private User $owner;

    private int $patientId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-07-01T12:00:00Z'));
        $this->owner = $this->createUser();
        $this->patientId = (int) $this->actingAs($this->owner)
            ->postJson('/api/phr/patients', ['display_name' => 'Synthetic Patient'])->assertCreated()->json('patient.id');
    }

    public function test_a_first_document_is_stored_projected_onto_its_event_and_read_back_whole(): void
    {
        $this->uploadEvents('event-a');

        $sent = $this->document('event-a', ['state' => 'corrected', 'target_class' => 'sneeze']);
        $result = $this->putDocuments([$sent])->assertOk()
            ->assertJsonPath('results.0.status', 'applied')
            ->assertJsonPath('results.0.applied', true)
            ->assertJsonPath('results.0.document.server_revision', 1)
            ->json('results.0.document');

        $this->assertEquals([...$sent, 'event_type' => 'cough', 'server_revision' => 1], $result);
        $this->assertEquals([$result], $this->documents());
        $event = $this->event('event-a');
        $this->assertSame('sneeze', $event->corrected_to_event_type);
        $this->assertSame('2026-07-01T09:00:00', $event->corrected_at?->copy()->utc()->format('Y-m-d\TH:i:s'));
        $this->assertNull($event->false_positive_at);
    }

    public function test_every_state_projects_onto_the_event(): void
    {
        $this->uploadEvents('event-a');
        $expected = [
            ['false_positive', null, true, null],
            ['corrected', 'sneeze', false, 'sneeze'],
            ['confirmed', null, false, null],
            ['corrected', 'sniffle', false, 'sniffle'],
            ['none', null, false, null],
        ];

        foreach ($expected as $i => [$state, $target, $falsePositive, $correctedTo]) {
            $this->putDocuments([$this->document('event-a', [
                'state' => $state, 'target_class' => $target, 'feedback_updated_at' => "2026-07-01T09:00:0{$i}.000000Z",
            ])])->assertJsonPath('results.0.status', 'applied')->assertJsonPath('results.0.document.server_revision', $i + 1);

            $event = $this->event('event-a');
            $this->assertSame($falsePositive, $event->false_positive_at !== null, $state);
            $this->assertSame($correctedTo, $event->corrected_to_event_type, $state);
            $this->assertSame($correctedTo !== null, $event->corrected_at !== null, $state);
        }
    }

    public function test_the_later_document_wins_by_a_microsecond_and_the_loser_is_told_the_winner(): void
    {
        $this->uploadEvents('event-a');
        $this->putDocuments([$this->document('event-a', ['state' => 'false_positive', 'feedback_updated_at' => self::LATE])]);
        $winner = $this->documents();

        // Later to arrive, earlier by the person's clock.
        $this->putDocuments([$this->document('event-a', ['state' => 'confirmed', 'actor_device_id' => 'zz-device', 'feedback_updated_at' => self::EARLY])])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'stale')
            ->assertJsonPath('results.0.applied', false)
            ->assertJsonPath('results.0.retryable', false)
            ->assertJsonPath('results.0.document', $winner[0]);

        $this->assertSame($winner, $this->documents());
        $this->assertNotNull($this->event('event-a')->false_positive_at);
    }

    public function test_two_devices_reach_the_same_document_whichever_arrives_first(): void
    {
        $this->uploadEvents('event-a', 'event-b');
        $one = ['state' => 'false_positive', 'feedback_updated_at' => self::EARLY, 'actor_device_id' => 'device-one'];
        $two = ['state' => 'corrected', 'target_class' => 'sneeze', 'feedback_updated_at' => self::LATE, 'actor_device_id' => 'device-two'];

        $this->putDocuments([$this->document('event-a', $one), $this->document('event-a', $two)]);
        $this->putDocuments([$this->document('event-b', $two), $this->document('event-b', $one)]);

        foreach ($this->documents() as $document) {
            $this->assertSame('corrected', $document['state']);
            $this->assertSame('device-two', $document['actor_device_id']);
        }
        // Only a write that changed the document counted.
        $this->assertSame([2, 1], array_column($this->documents(), 'server_revision'));
    }

    /** Numeric-looking ids and mixed case are where a language or a collation would order otherwise. */
    #[DataProvider('tiedActors')]
    public function test_an_equal_time_is_settled_by_the_bytes_of_the_device_id(string $lesser, string $greater): void
    {
        $this->uploadEvents('event-a', 'event-b');
        $losing = ['actor_device_id' => $lesser, 'state' => 'confirmed'];
        $winning = ['actor_device_id' => $greater, 'state' => 'false_positive'];

        $this->putDocuments([$this->document('event-a', $losing), $this->document('event-a', $winning)])
            ->assertJsonPath('results.0.status', 'applied')->assertJsonPath('results.1.status', 'applied');
        $this->putDocuments([$this->document('event-b', $winning), $this->document('event-b', $losing)])
            ->assertJsonPath('results.0.status', 'applied')->assertJsonPath('results.1.status', 'stale');

        $this->assertSame([$greater, $greater], array_column($this->documents(), 'actor_device_id'));
    }

    /** @return array<string, array{string, string}> */
    public static function tiedActors(): array
    {
        return [
            'letters' => ['device-a', 'device-b'],
            'upper before lower' => ['device-B', 'device-a'],
            'numbers as text' => ['10', '9'],
            'equal as numbers' => ['10.0', '1e1'],
            'prefix' => ['device', 'device-a'],
        ];
    }

    public function test_sending_a_document_twice_changes_nothing(): void
    {
        $this->uploadEvents('event-a');
        $this->putDocuments([$this->document('event-a')])->assertJsonPath('results.0.document.server_revision', 1);
        $before = $this->documents();

        $this->putDocuments([$this->document('event-a')])
            ->assertJsonPath('results.0.applied', false)
            ->assertJsonPath('results.0.document', $before[0]);

        $this->assertSame($before, $this->documents());
    }

    public function test_a_time_more_than_five_minutes_ahead_is_refused_for_that_document_alone(): void
    {
        $this->uploadEvents('event-a', 'event-b');

        $this->putDocuments([
            $this->document('event-a', ['feedback_updated_at' => '2026-07-01T12:05:00.000001Z']),
            $this->document('event-b', ['feedback_updated_at' => '2026-07-01T12:05:00.000000Z']),
        ])->assertOk()
            ->assertJsonPath('results.0.status', 'rejected')
            ->assertJsonPath('results.0.code', 'clock_skew')
            ->assertJsonPath('results.0.retryable', true)
            ->assertJsonPath('results.1.status', 'applied');

        $this->assertSame(['event-b'], array_column($this->documents(), 'source_event_uuid'));
        $this->assertNull($this->event('event-a')->false_positive_at);
    }

    public function test_feedback_before_its_event_is_retryable_and_leaves_nothing_behind(): void
    {
        $this->uploadEvents('event-a');

        // Within one batch: the others are applied.
        $this->putDocuments([$this->document('event-late'), $this->document('event-a')])->assertOk()
            ->assertJsonPath('results.0.source_event_uuid', 'event-late')
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.code', 'event_missing')
            ->assertJsonPath('results.0.retryable', true)
            ->assertJsonPath('results.0.document', null)
            ->assertJsonPath('results.1.status', 'applied');
        $this->assertSame(1, PhrSinusEventFeedback::query()->count());

        // Across batches: once the event is there, the same document goes in.
        $this->uploadEvents('event-late');
        $this->putDocuments([$this->document('event-late')])->assertJsonPath('results.0.status', 'applied');
        $this->assertNotNull($this->event('event-late')->false_positive_at);
    }

    public function test_another_patients_event_is_missing_here(): void
    {
        $this->uploadEvents('event-a');
        $other = (int) $this->actingAs($this->owner)->postJson('/api/phr/patients', ['display_name' => 'Other Synthetic Patient'])
            ->assertCreated()->json('patient.id');

        $this->putJson("/api/phr/patients/{$other}/sinus-event-feedback/batch", ['documents' => [$this->document('event-a')]])
            ->assertOk()->assertJsonPath('results.0.code', 'event_missing');

        $this->assertNull($this->event('event-a')->false_positive_at);
        $this->assertSame([], $this->documents());
    }

    /** @param  array<string, mixed>  $overrides */
    #[DataProvider('invalidDocuments')]
    public function test_an_invalid_document_is_refused_alone(array $overrides): void
    {
        $this->uploadEvents('event-a', 'event-b');

        $this->putDocuments([$this->document('event-a', $overrides), $this->document('event-b')])->assertOk()
            ->assertJsonPath('results.0.status', 'rejected')
            ->assertJsonPath('results.0.code', 'invalid')
            ->assertJsonPath('results.0.retryable', false)
            ->assertJsonPath('results.1.status', 'applied');

        $this->assertSame(['event-b'], array_column($this->documents(), 'source_event_uuid'));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function invalidDocuments(): array
    {
        return [
            'unknown state' => [['state' => 'maybe']],
            'correction without a class' => [['state' => 'corrected']],
            'correction to an unknown class' => [['state' => 'corrected', 'target_class' => 'yodel']],
            'correction to the detected class' => [['state' => 'corrected', 'target_class' => 'cough']],
            'a class without a correction' => [['target_class' => 'sneeze']],
            'whole seconds' => [['feedback_updated_at' => '2026-07-01T09:00:00Z']],
            'nanoseconds' => [['feedback_updated_at' => '2026-07-01T09:00:00.000000001Z']],
            'an offset' => [['feedback_updated_at' => '2026-07-01T09:00:00.000001+00:00']],
            'an impossible date' => [['feedback_updated_at' => '2026-02-30T09:00:00.000001Z']],
            'a null byte in the time' => [['feedback_updated_at' => "2026-07-01T09:00:00\0.000001Z"]],
            'a null byte in the event' => [['source_event_uuid' => "event\0a"]],
            'a null byte in the model' => [['model_version' => "yamnet\0v1"]],
            'a null byte in the recording device' => [['capture_device_id' => "device\0a"]],
            'no device' => [['actor_device_id' => null]],
            'a device id that is not plain ASCII' => [['actor_device_id' => 'dévice']],
            'not base64' => [['embedding' => '***']],
            'bytes that disagree with the dimensions' => [['embedding_dim' => 3]],
            'more dimensions than the column holds' => [['embedding' => base64_encode(str_repeat("\0", 4097 * 4)), 'embedding_dim' => 4097]],
            'an embedding without dimensions' => [['embedding_dim' => null]],
        ];
    }

    public function test_the_largest_embedding_and_every_byte_value_survive(): void
    {
        $this->uploadEvents('event-a');
        $bytes = implode('', array_map(static fn (int $i): string => chr($i % 256), range(0, PhrSinusEnrollment::MAX_EMBEDDING_BYTES - 1)));

        $this->putDocuments([$this->document('event-a', ['embedding' => base64_encode($bytes), 'embedding_dim' => 4096])])
            ->assertJsonPath('results.0.status', 'applied')
            ->assertJsonPath('results.0.document.embedding', base64_encode($bytes));

        $this->assertSame(base64_encode($bytes), $this->documents()[0]['embedding']);
    }

    public function test_a_winner_without_an_embedding_keeps_the_events_embedding(): void
    {
        $this->uploadEvents('event-a');
        $this->putDocuments([$this->document('event-a', ['feedback_updated_at' => self::EARLY])]);
        $evidence = ['embedding', 'embedding_dim', 'model_version', 'peak_dbfs', 'mean_dbfs', 'noise_floor_dbfs', 'capture_device_id'];

        $this->putDocuments([$this->document('event-a', [
            ...array_fill_keys($evidence, null), 'state' => 'none', 'feedback_updated_at' => self::LATE, 'actor_device_id' => 'device-b',
        ])])->assertJsonPath('results.0.status', 'applied');

        $stored = $this->documents()[0];
        $this->assertSame('none', $stored['state']);
        foreach ($evidence as $field) {
            $this->assertEquals($this->document('event-a')[$field], $stored[$field], $field);
        }
    }

    public function test_the_document_and_the_events_flags_are_written_together_or_not_at_all(): void
    {
        $this->uploadEvents('event-a');
        PhrRespiratoryEvent::updating(static function (): void {
            throw new RuntimeException('Synthetic failure while the event is written.');
        });

        try {
            $this->putDocuments([$this->document('event-a')])->assertStatus(500);
        } finally {
            PhrRespiratoryEvent::flushEventListeners();
        }

        $this->assertSame(0, PhrSinusEventFeedback::query()->count());
        $this->assertNull($this->event('event-a')->false_positive_at);
    }

    public function test_deleting_the_event_deletes_its_feedback(): void
    {
        $this->uploadEvents('event-a');
        $this->putDocuments([$this->document('event-a')]);

        $this->deleteJson("/api/phr/patients/{$this->patientId}/respiratory-events/batch", ['uuids' => ['event-a']])->assertOk();

        $this->assertSame(0, PhrSinusEventFeedback::query()->count());
    }

    public function test_an_unchanged_set_is_answered_304_and_any_change_is_not(): void
    {
        $this->uploadEvents('event-a', 'event-b');
        $etag = fn (): string => (string) $this->getJson($this->url())->assertOk()->headers->get('ETag');
        $unchanged = fn (string $tag): int => $this->getJson($this->url(), ['If-None-Match' => $tag])->status();

        $empty = $etag();
        $this->assertSame(304, $unchanged($empty));

        $this->putDocuments([$this->document('event-a')]);
        $this->assertSame(200, $unchanged($empty));
        $one = $etag();
        $this->assertSame(304, $unchanged($one));

        $this->putDocuments([$this->document('event-a', ['feedback_updated_at' => '2026-07-01T10:00:00.000000Z', 'state' => 'none'])]);
        $this->assertSame(200, $unchanged($one));

        $this->deleteJson("/api/phr/patients/{$this->patientId}/respiratory-events/batch", ['uuids' => ['event-a']])->assertOk();
        $this->assertSame(200, $unchanged($one));
    }

    public function test_a_legacy_flag_goes_into_the_events_document_instead_of_diverging_from_it(): void
    {
        $this->uploadEvents('event-a');
        $this->putDocuments([$this->document('event-a', ['state' => 'confirmed'])]);

        $this->flag('event-a', false, 'sneeze');

        $document = $this->documents()[0];
        $this->assertSame('corrected', $document['state']);
        $this->assertSame('sneeze', $document['target_class']);
        $this->assertSame(PhrSinusEventFeedback::LEGACY_FLAG_ACTOR, $document['actor_device_id']);
        $this->assertSame('2026-07-01T12:00:00.000000Z', $document['feedback_updated_at']);
        $this->assertSame(2, $document['server_revision']);
        $this->assertSame($this->document('event-a')['embedding'], $document['embedding']);
        $this->assertSame('sneeze', $this->event('event-a')->corrected_to_event_type);

        // A device that answered before the flag loses to it.
        $this->putDocuments([$this->document('event-a', ['feedback_updated_at' => '2026-07-01T11:59:59.999999Z'])])
            ->assertJsonPath('results.0.status', 'stale')->assertJsonPath('results.0.document.state', 'corrected');
    }

    public function test_a_legacy_flag_is_always_after_the_document_it_replaces(): void
    {
        $this->uploadEvents('event-a');
        // Within the allowed skew, so ahead of the server's clock.
        $this->putDocuments([$this->document('event-a', ['feedback_updated_at' => '2026-07-01T12:04:00.999999Z'])]);

        $this->flag('event-a', false, null);

        $this->assertSame(['none', '2026-07-01T12:04:01.000000Z'], [$this->documents()[0]['state'], $this->documents()[0]['feedback_updated_at']]);
        $this->assertNull($this->event('event-a')->false_positive_at);
    }

    public function test_a_legacy_flag_that_says_what_the_document_says_leaves_it_alone(): void
    {
        $this->uploadEvents('event-a', 'event-b');
        $this->putDocuments([$this->document('event-a', ['state' => 'confirmed']), $this->document('event-b')]);
        $before = $this->documents();

        // A client that knows only flags cannot see a confirmation, so it cannot take one back.
        $this->flag('event-a', false, null);
        $this->flag('event-b', true, null);

        $this->assertSame($before, $this->documents());
        $this->assertNotNull($this->event('event-b')->false_positive_at);
    }

    public function test_a_first_document_does_not_overwrite_a_newer_legacy_flag(): void
    {
        $this->uploadEvents('event-a');
        $this->flag('event-a', false, 'sneeze');

        $this->putDocuments([$this->document('event-a', ['feedback_updated_at' => '2026-07-01T11:00:00.000000Z'])])
            ->assertJsonPath('results.0.status', 'stale')
            ->assertJsonPath('results.0.document.state', 'corrected')
            ->assertJsonPath('results.0.document.target_class', 'sneeze')
            ->assertJsonPath('results.0.document.actor_device_id', PhrSinusEventFeedback::LEGACY_FLAG_ACTOR)
            // The embedding is still kept, for the device that corrects it next.
            ->assertJsonPath('results.0.document.embedding', $this->document('event-a')['embedding']);

        $this->assertSame('sneeze', $this->event('event-a')->corrected_to_event_type);
        $this->assertNull($this->event('event-a')->false_positive_at);
    }

    public function test_a_first_document_replaces_an_older_legacy_flag_and_adopts_an_equal_one(): void
    {
        $this->uploadEvents('event-a', 'event-b');
        $this->flag('event-a', false, 'sneeze');
        $this->flag('event-b', true, null);

        $this->putDocuments([
            $this->document('event-a', ['feedback_updated_at' => '2026-07-01T12:00:00.500000Z']),
            // Made before its own flag reached the server, and saying the same.
            $this->document('event-b', ['feedback_updated_at' => '2026-07-01T11:00:00.000000Z']),
        ])->assertJsonPath('results.0.status', 'applied')->assertJsonPath('results.1.status', 'applied');

        $this->assertNull($this->event('event-a')->corrected_to_event_type);
        $this->assertNotNull($this->event('event-a')->false_positive_at);
        $this->assertSame('2026-07-01T11:00:00.000000Z', $this->documents()[1]['feedback_updated_at']);
    }

    public function test_a_flag_on_an_event_without_a_document_makes_none(): void
    {
        $this->uploadEvents('event-a');

        $this->flag('event-a', true, null);

        $this->assertSame([], $this->documents());
        $this->assertNotNull($this->event('event-a')->false_positive_at);
    }

    public function test_only_a_client_that_knows_documents_is_refused_enrollments_that_name_an_event(): void
    {
        $url = "/api/phr/patients/{$this->patientId}/sinus-enrollments/batch";
        $enrollment = static fn (string $uuid, ?string $event): array => [
            'client_enrollment_uuid' => base64_encode(str_pad($uuid, 16, "\0")), 'class' => 'cough', 'is_negative' => false,
            'embedding' => base64_encode(pack('g*', 0.25, 0.5)), 'embedding_dim' => 2, 'source_event_uuid' => $event,
            'captured_at' => '2026-07-01T08:30:00',
        ];

        // The released client sends no version. Nothing changes for it.
        $this->postJson($url, ['enrollments' => [$enrollment('released', 'event-a')]])
            ->assertOk()->assertJsonPath('results.0.status', 'accepted');

        $this->postJson($url, ['enrollments' => [$enrollment('derived', 'event-a'), $enrollment('taught', null)]], [
            SinusEnrollmentController::SYNC_VERSION_HEADER => (string) SinusEnrollmentController::CANONICAL_FEEDBACK_SYNC_VERSION,
        ])->assertOk()
            ->assertJsonPath('results.0.uuid', base64_encode(str_pad('derived', 16, "\0")))
            ->assertJsonPath('results.0.status', 'rejected')
            ->assertJsonPath('results.1.status', 'accepted');

        $this->assertSame(2, PhrSinusEnrollment::query()->count());
    }

    public function test_a_viewer_may_read_but_not_write_and_a_stranger_may_do_neither(): void
    {
        $this->uploadEvents('event-a');
        $this->putDocuments([$this->document('event-a')]);
        $viewer = $this->createUser();
        $this->postJson("/api/phr/patients/{$this->patientId}/access", ['email' => $viewer->email, 'access_level' => 'viewer'])->assertCreated();

        $this->actingAs($viewer)->getJson($this->url())->assertOk()
            ->assertJsonPath('can_manage', false)->assertJsonCount(1, 'sinus_event_feedback');
        $this->putDocuments([$this->document('event-a')])->assertForbidden();

        $this->actingAs($this->createUser())->getJson($this->url())->assertNotFound();
        $this->putDocuments([$this->document('event-a')])->assertNotFound();
    }

    public function test_only_json_is_accepted_and_a_batch_is_bounded(): void
    {
        $this->call('PUT', $this->url().'/batch', ['documents' => [['state' => 'none']]], server: ['HTTP_ACCEPT' => 'application/json'])
            ->assertStatus(415);
        $this->putDocuments([])->assertUnprocessable();
        $this->putDocuments(array_fill(0, 101, $this->document('event-a')))->assertUnprocessable();
    }

    private function url(): string
    {
        return "/api/phr/patients/{$this->patientId}/sinus-event-feedback";
    }

    /**
     * @param  list<array<string, mixed>>  $documents
     * @return TestResponse<Response>
     */
    private function putDocuments(array $documents): TestResponse
    {
        return $this->putJson($this->url().'/batch', ['documents' => $documents]);
    }

    /** @return list<array<string, mixed>> */
    private function documents(): array
    {
        return $this->getJson($this->url())->assertOk()->json('sinus_event_feedback');
    }

    private function flag(string $uuid, bool $falsePositive, ?string $correctedTo): void
    {
        $this->postJson("/api/phr/patients/{$this->patientId}/respiratory-events/flag-batch", [
            'items' => [['uuid' => $uuid, 'false_positive' => $falsePositive, 'corrected_to' => $correctedTo]],
        ])->assertOk()->assertJsonPath('results.0.status', 'flagged');
    }

    private function event(string $uuid): PhrRespiratoryEvent
    {
        return PhrRespiratoryEvent::query()->where('phr_patient_id', $this->patientId)->where('client_event_uuid', $uuid)->sole();
    }

    private function uploadEvents(string ...$uuids): void
    {
        $this->postJson("/api/phr/patients/{$this->patientId}/respiratory-events/batch", [
            'events' => array_map(static fn (string $uuid): array => [
                'client_event_uuid' => $uuid, 'event_type' => 'cough', 'occurred_at' => '2026-07-01T08:30:00', 'tz_offset_min' => 0,
                'duration_ms' => 350, 'confidence' => 0.9, 'burst_count' => 1, 'source' => 'desktop-mac',
                'device_id' => 'device-a', 'model_version' => 'synthetic@1',
            ], array_values($uuids)),
        ])->assertOk();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function document(string $uuid, array $overrides = []): array
    {
        return [
            'source_event_uuid' => $uuid,
            'state' => 'false_positive',
            'target_class' => null,
            // 0.25 and 0.5 are exact in f32.
            'embedding' => base64_encode(pack('g*', 0.25, 0.5)),
            'embedding_dim' => 2,
            'model_version' => 'synthetic@1',
            'peak_dbfs' => -14.5,
            'mean_dbfs' => -20.25,
            'noise_floor_dbfs' => -60.5,
            'capture_device_id' => 'device-a',
            'actor_device_id' => 'device-a',
            'feedback_updated_at' => '2026-07-01T09:00:00.123456Z',
            ...$overrides,
        ];
    }
}
