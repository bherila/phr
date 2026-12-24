<?php

namespace App\Services\PHR\Respiratory;

use App\Http\Resources\PHR\SinusEventFeedbackResource;
use App\Models\PhrRespiratoryEvent;
use App\Models\PhrSinusEnrollment;
use App\Models\PhrSinusEventFeedback;
use App\Models\PhrSinusSetting;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Reconciles Sinus Sentinel's canonical event feedback, one document per event.
 *
 * The write with the greater (feedback_updated_at, actor_device_id) wins, compared byte
 * for byte, exactly as the devices compare it. Every writer, the legacy flag endpoint
 * included, first locks the event's row and holds it until it commits. The event always
 * exists before its feedback, so that one lock also serializes two first writes, which
 * have no feedback row to lock yet.
 *
 * Each document is its own transaction: a batch is a transport, not a unit of work, and
 * a transaction holding one event's lock cannot deadlock with another over their order.
 */
final class PhrSinusEventFeedbackService
{
    /** The columns that describe the event's retained embedding, and travel with it. */
    private const array EVIDENCE = [
        'embedding',
        'embedding_dim',
        'model_version',
        'peak_dbfs',
        'mean_dbfs',
        'noise_floor_dbfs',
        'capture_device_id',
    ];

    public function __construct(private PhrRespiratoryEventDao $events) {}

    /** @return Collection<int, PhrSinusEventFeedback> */
    public function documents(int $patientId): Collection
    {
        return $this->query($patientId)->with('respiratoryEvent')->orderBy('id')->get();
    }

    /**
     * Changes whenever a document is added, changed or removed, without reading any
     * embedding. A device compares it before downloading every document again.
     */
    public function fingerprint(int $patientId): string
    {
        $revisions = $this->query($patientId)->orderBy('id')->pluck('server_revision', 'id')->all();

        return hash('sha256', $patientId.'|'.json_encode($revisions, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  list<array<string, mixed>>  $documents
     * @return list<array<string, mixed>>
     */
    public function applyBatch(int $patientId, array $documents): array
    {
        return array_map(fn (array $document): array => $this->apply($patientId, $document), $documents);
    }

    /**
     * Carry a flag from the legacy endpoint into the event's canonical document, if it has
     * one. Call it holding the event's lock. That endpoint sends no time, only the state as
     * of now, so the change is stamped with the server's clock, and always after the state
     * it replaces: devices that sync documents then converge on it.
     *
     * @return bool whether the event has a canonical document, which now decides its flags
     */
    public function applyLegacyFlag(PhrRespiratoryEvent $event, bool $falsePositive, ?string $correctedTo): bool
    {
        $stored = $this->forEvent($event);
        if ($stored === null) {
            return false;
        }

        [$state, $target] = self::legacyState($event, $falsePositive, $correctedTo);
        // `none` and `confirmed` look the same to a client that only knows flags, so a flag
        // that changes nothing it can see must not take a confirmation back.
        if (self::flagsOf($stored->state, $stored->target_class) !== self::flagsOf($state, $target)) {
            $now = CarbonImmutable::now('UTC');
            $afterStored = self::parseTimestamp($stored->feedback_updated_at)?->addMicroseconds(1) ?? $now;
            $stored->fill([
                'state' => $state,
                'target_class' => $target,
                'actor_device_id' => PhrSinusEventFeedback::LEGACY_FLAG_ACTOR,
                'feedback_updated_at' => ($afterStored->greaterThan($now) ? $afterStored : $now)
                    ->format(PhrSinusEventFeedback::TIMESTAMP_FORMAT),
                'server_revision' => $stored->server_revision + 1,
            ])->save();
        }
        $this->projectOnto($event, $stored);

        return true;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    private function apply(int $patientId, array $document): array
    {
        $uuid = isset($document['source_event_uuid']) && is_string($document['source_event_uuid'])
            ? $document['source_event_uuid'] : null;

        $validator = Validator::make($document, self::rules());
        if ($validator->fails()) {
            return self::refused($uuid, 'rejected', 'invalid', (string) $validator->errors()->first());
        }
        /** @var array<string, mixed> $data */
        $data = $validator->validated();
        $uuid = (string) $data['source_event_uuid'];

        $updatedAt = self::parseTimestamp((string) $data['feedback_updated_at']);
        if ($updatedAt === null) {
            return self::refused($uuid, 'rejected', 'invalid', 'feedback_updated_at must be UTC with six fractional digits, like 2026-01-02T03:04:05.678901Z.');
        }
        if ($updatedAt->greaterThan(CarbonImmutable::now('UTC')->addMinutes(PhrSinusSetting::MAX_CLOCK_SKEW_MINUTES))) {
            return self::refused($uuid, 'rejected', 'clock_skew', 'feedback_updated_at is too far in the future; check this device\'s clock.', true);
        }

        $evidence = self::evidence($data);
        if (is_string($evidence)) {
            return self::refused($uuid, 'rejected', 'invalid', $evidence);
        }

        return DB::transaction(function () use ($patientId, $uuid, $data, $evidence): array {
            $event = $this->events->lockByUuid($patientId, $uuid);
            if ($event === null) {
                return self::refused($uuid, 'conflict', 'event_missing', 'The event has not been uploaded. Upload it, then send its feedback again.', true);
            }
            if (($data['target_class'] ?? null) === $event->event_type) {
                return self::refused($uuid, 'rejected', 'invalid', 'A correction back to the detected class is the state none.');
            }

            $incoming = [
                'state' => $data['state'],
                'target_class' => $data['target_class'] ?? null,
                'actor_device_id' => $data['actor_device_id'],
                'feedback_updated_at' => $data['feedback_updated_at'],
                ...$evidence,
            ];

            // Read only now: the event's lock is what makes this the current document.
            $stored = $this->forEvent($event) ?? $this->documentFromNewerLegacyFlag($event, $incoming);
            if ($stored !== null && ! self::wins($incoming, $stored->getAttributes())) {
                return self::resolved($event, false, $stored);
            }

            // The embedding belongs to the event, not to one device's answer about it. A
            // winner that no longer has it must not take it from the devices that may need it.
            if ($stored?->embedding !== null && $incoming['embedding'] === null) {
                $incoming = array_diff_key($incoming, array_flip(self::EVIDENCE));
            }
            $stored ??= new PhrSinusEventFeedback([
                'phr_patient_id' => $event->phr_patient_id,
                'respiratory_event_id' => $event->id,
                'server_revision' => 0,
            ]);
            $stored->fill([...$incoming, 'server_revision' => $stored->server_revision + 1])->save();
            $this->projectOnto($event, $stored);

            return self::resolved($event, true, $stored);
        });
    }

    /**
     * An event may carry a flag that a released client, which knows no documents, set
     * through the legacy endpoint. If that flag is newer than the first document to arrive
     * and disagrees with it, the flag stands: it becomes the canonical document, keeping
     * the embedding that arrived, and the arriving one loses to it.
     *
     * @param  array<string, mixed>  $incoming
     */
    private function documentFromNewerLegacyFlag(PhrRespiratoryEvent $event, array $incoming): ?PhrSinusEventFeedback
    {
        $flaggedAt = $event->false_positive_at ?? $event->corrected_at;
        if ($flaggedAt === null) {
            return null;
        }
        [$state, $target] = self::legacyState($event, $event->false_positive_at !== null, $event->corrected_to_event_type);
        $flag = [
            'state' => $state,
            'target_class' => $target,
            'actor_device_id' => PhrSinusEventFeedback::LEGACY_FLAG_ACTOR,
            'feedback_updated_at' => $flaggedAt->copy()->utc()->format(PhrSinusEventFeedback::TIMESTAMP_FORMAT),
        ];
        if (self::flagsOf($state, $target) === self::flagsOf((string) $incoming['state'], $incoming['target_class'])
            || ! self::wins($flag, $incoming)) {
            return null;
        }

        return PhrSinusEventFeedback::query()->create([
            ...$incoming,
            ...$flag,
            'phr_patient_id' => $event->phr_patient_id,
            'respiratory_event_id' => $event->id,
            'server_revision' => 1,
        ]);
    }

    /** Write the event's flag columns from its canonical document. Both rows are the caller's transaction. */
    private function projectOnto(PhrRespiratoryEvent $event, PhrSinusEventFeedback $feedback): void
    {
        [$falsePositive, $correctedTo] = self::flagsOf($feedback->state, $feedback->target_class);
        $at = self::parseTimestamp($feedback->feedback_updated_at);
        $event->fill([
            'false_positive_at' => $falsePositive ? $at : null,
            'corrected_to_event_type' => $correctedTo,
            'corrected_at' => $correctedTo === null ? null : $at,
        ])->save();
    }

    private function forEvent(PhrRespiratoryEvent $event): ?PhrSinusEventFeedback
    {
        return PhrSinusEventFeedback::query()->where('respiratory_event_id', $event->id)->first();
    }

    /** @return Builder<PhrSinusEventFeedback> */
    private function query(int $patientId): Builder
    {
        return PhrSinusEventFeedback::query()->where('phr_patient_id', $patientId);
    }

    /**
     * What a client that only knows flags sees of a state.
     *
     * @return array{bool, string|null}
     */
    private static function flagsOf(string $state, ?string $target): array
    {
        return match ($state) {
            PhrSinusEventFeedback::STATE_FALSE_POSITIVE => [true, null],
            PhrSinusEventFeedback::STATE_CORRECTED => [false, $target],
            default => [false, null],
        };
    }

    /** @return array{string, string|null} */
    private static function legacyState(PhrRespiratoryEvent $event, bool $falsePositive, ?string $correctedTo): array
    {
        return match (true) {
            $falsePositive => [PhrSinusEventFeedback::STATE_FALSE_POSITIVE, null],
            $correctedTo !== null && $correctedTo !== $event->event_type => [PhrSinusEventFeedback::STATE_CORRECTED, $correctedTo],
            default => [PhrSinusEventFeedback::STATE_NONE, null],
        };
    }

    /**
     * Last write wins on (feedback_updated_at, actor_device_id), compared by their bytes,
     * which for the fixed-width timestamp is its order in time. A document never beats
     * itself, so sending one twice changes nothing.
     *
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $other
     */
    private static function wins(array $document, array $other): bool
    {
        $byTime = strcmp((string) $document['feedback_updated_at'], (string) $other['feedback_updated_at']);

        return $byTime > 0
            || ($byTime === 0 && strcmp((string) $document['actor_device_id'], (string) $other['actor_device_id']) > 0);
    }

    /** Null unless $value is exactly what TIMESTAMP_FORMAT writes, so an impossible date is refused too. */
    private static function parseTimestamp(string $value): ?CarbonImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!'.PhrSinusEventFeedback::TIMESTAMP_FORMAT, $value, new DateTimeZone('UTC'));

        return $parsed !== false && $parsed->format(PhrSinusEventFeedback::TIMESTAMP_FORMAT) === $value
            ? CarbonImmutable::instance($parsed) : null;
    }

    /**
     * The document's evidence columns, or why they are refused.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|string
     */
    private static function evidence(array $data): array|string
    {
        $embedding = $data['embedding'] ?? null;
        $dim = $data['embedding_dim'] ?? null;
        if (($embedding === null) !== ($dim === null)) {
            return 'embedding and embedding_dim must be sent together.';
        }
        if ($embedding !== null) {
            $embedding = base64_decode((string) $embedding, true);
            if ($embedding === false) {
                return 'embedding is not valid base64.';
            }
            $expectedBytes = (int) $dim * PhrSinusEnrollment::BYTES_PER_DIM;
            if (strlen($embedding) !== $expectedBytes) {
                return 'embedding is '.strlen($embedding).' bytes but embedding_dim implies '.$expectedBytes.'.';
            }
        }

        $evidence = [];
        foreach (self::EVIDENCE as $column) {
            $evidence[$column] = $data[$column] ?? null;
        }
        $evidence['embedding'] = $embedding;

        return $evidence;
    }

    /**
     * Read back rather than answered from memory: on PostgreSQL a binary attribute just
     * written still holds its input encoding, not the bytes.
     *
     * @return array<string, mixed>
     */
    private static function resolved(PhrRespiratoryEvent $event, bool $applied, PhrSinusEventFeedback $canonical): array
    {
        $canonical->refresh()->setRelation('respiratoryEvent', $event);

        return [
            'source_event_uuid' => $event->client_event_uuid,
            'status' => $applied ? 'applied' : 'stale',
            'applied' => $applied,
            'retryable' => false,
            'document' => (new SinusEventFeedbackResource($canonical))->resolve(),
        ];
    }

    /** @return array<string, mixed> */
    private static function refused(?string $uuid, string $status, string $code, string $reason, bool $retryable = false): array
    {
        return [
            'source_event_uuid' => $uuid,
            'status' => $status,
            'applied' => false,
            'retryable' => $retryable,
            'code' => $code,
            'reason' => $reason,
            'document' => null,
        ];
    }

    /** @return array<string, mixed> */
    private static function rules(): array
    {
        $classes = 'in:'.implode(',', PhrRespiratoryEvent::EVENT_TYPES);
        $corrected = PhrSinusEventFeedback::STATE_CORRECTED;
        $maxDim = intdiv(PhrSinusEnrollment::MAX_EMBEDDING_BYTES, PhrSinusEnrollment::BYTES_PER_DIM);
        $level = ['nullable', 'numeric', 'between:-120,20'];
        // JSON can carry a null byte, which the date parser and PostgreSQL text both refuse by
        // throwing: that would fail the whole batch instead of the one document.
        $noNullByte = 'not_regex:/\x00/';

        return [
            'source_event_uuid' => ['required', 'string', 'max:64', $noNullByte],
            'state' => ['required', 'string', 'in:'.implode(',', PhrSinusEventFeedback::STATES)],
            'target_class' => ['nullable', 'required_if:state,'.$corrected, 'prohibited_unless:state,'.$corrected, 'string', $classes],
            'embedding' => ['nullable', 'string'],
            'embedding_dim' => ['nullable', 'integer', 'between:1,'.$maxDim],
            'model_version' => ['nullable', 'string', 'max:64', $noNullByte],
            'peak_dbfs' => $level,
            'mean_dbfs' => $level,
            'noise_floor_dbfs' => $level,
            'capture_device_id' => ['nullable', 'string', 'max:64', $noNullByte],
            // Breaks ties byte for byte on devices and here, so no byte of it may be open to
            // trimming or Unicode normalization on the way.
            'actor_device_id' => ['required', 'string', 'regex:/^[\x21-\x7E]{1,64}$/D'],
            'feedback_updated_at' => ['required', 'string', $noNullByte],
        ];
    }
}
