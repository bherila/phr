<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\AgentApi\ListAgentRemindersRequest;
use App\Services\PHR\Access\PhrPatientAccessService;
use App\Services\PHR\Reminders\PhrReminderService;
use Illuminate\Http\JsonResponse;

/**
 * reminders.list (#491): the patient's upcoming items, as the Summary page's Upcoming panel
 * shows them. Read-only: snoozing and dismissing stay with the person in PHR.
 */
final class AgentReminderController extends Controller
{
    public function __construct(
        private PhrPatientAccessService $accessService,
        private PhrReminderService $reminders,
    ) {}

    public function index(ListAgentRemindersRequest $request, int $patient): JsonResponse
    {
        $validated = $request->validated();
        $resolved = $this->accessService->accessiblePatientWithCurrentGrant($patient, (int) $request->user('api')?->id);
        $today = PhrReminderService::today();

        return response()->json([
            'resource_type' => 'reminder',
            'patient_id' => $resolved->id,
            'as_of' => $today->toDateString(),
            'data' => $this->reminders->list($resolved, (bool) ($validated['include_hidden'] ?? false), $today),
        ]);
    }
}
