<?php

namespace App\Http\Resources\PHR;

use App\Models\PhrSinusEventFeedback;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SinusEventFeedbackResource extends JsonResource
{
    /**
     * `event_type` is what the detector called the event. A device that did not record
     * the event has no other way to know which class a confirmation, a correction or a
     * false detection is about.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var PhrSinusEventFeedback $feedback */
        $feedback = $this->resource;

        return [
            'source_event_uuid' => $feedback->respiratoryEvent->client_event_uuid,
            'event_type' => $feedback->respiratoryEvent->event_type,
            'state' => $feedback->state,
            'target_class' => $feedback->target_class,
            'embedding' => $feedback->embedding === null ? null : base64_encode($feedback->embedding),
            'embedding_dim' => $feedback->embedding_dim,
            'model_version' => $feedback->model_version,
            'peak_dbfs' => $feedback->peak_dbfs,
            'mean_dbfs' => $feedback->mean_dbfs,
            'noise_floor_dbfs' => $feedback->noise_floor_dbfs,
            'capture_device_id' => $feedback->capture_device_id,
            'actor_device_id' => $feedback->actor_device_id,
            'feedback_updated_at' => $feedback->feedback_updated_at,
            'server_revision' => $feedback->server_revision,
        ];
    }
}
