<?php

namespace App\Http\Controllers\PHR;

use App\Http\Controllers\Controller;
use App\Http\Requests\PHR\UpdateSinusEventFeedbackBatchRequest;
use App\Http\Resources\PHR\SinusEventFeedbackResource;
use App\Services\PHR\Access\PhrPatientAccessService;
use App\Services\PHR\Respiratory\PhrSinusEventFeedbackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Canonical Sinus Sentinel event feedback: what the person said about each detection,
 * shared by their devices. See docs/sinus-event-feedback.md for the contract.
 */
final class SinusEventFeedbackController extends Controller
{
    public function __construct(
        private PhrPatientAccessService $accessService,
        private PhrSinusEventFeedbackService $feedback,
    ) {}

    /**
     * Every document, embeddings included. They add up (about 5.5 KB each), and a device
     * asks at every sync, so an unchanged set is answered 304 from its revisions alone.
     */
    public function index(Request $request, int $patient): JsonResponse
    {
        $userId = (int) $request->user()?->id;
        $resolvedPatient = $this->accessService->accessiblePatient($patient, $userId);
        $canManage = $this->accessService->canWrite($resolvedPatient, $userId);

        $response = response()->json();
        // The fingerprint is read before the documents: a change between the two reads costs
        // the device one more download, never a change it does not see.
        $response->setEtag($this->feedback->fingerprint($resolvedPatient->id).($canManage ? '-w' : '-r'));
        if ($response->isNotModified($request)) {
            return $response;
        }

        return $response->setData([
            'sinus_event_feedback' => SinusEventFeedbackResource::collection(
                $this->feedback->documents($resolvedPatient->id),
            )->resolve(),
            'can_manage' => $canManage,
        ]);
    }

    public function batch(UpdateSinusEventFeedbackBatchRequest $request, int $patient): JsonResponse
    {
        $resolvedPatient = $this->accessService->writablePatient($patient, (int) $request->user()?->id);
        /** @var list<array<string, mixed>> $documents */
        $documents = array_values($request->validated()['documents']);

        return response()->json(['results' => $this->feedback->applyBatch($resolvedPatient->id, $documents)]);
    }
}
