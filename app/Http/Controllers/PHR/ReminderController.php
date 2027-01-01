<?php

namespace App\Http\Controllers\PHR;

use App\Http\Controllers\Controller;
use App\Models\PhrReminderState;
use App\Services\PHR\Access\PhrPatientAccessService;
use App\Services\PHR\Reminders\PhrReminderService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The Upcoming panel of a patient's Summary page (#491). Anyone who can read the patient
 * sees the items; people who can edit the patient snooze, dismiss or bring them back. A
 * snooze or dismissal is kept per patient, so everyone sharing the patient sees it, and it
 * never changes a record.
 */
final class ReminderController extends Controller
{
    /** The furthest ahead a snooze may run. */
    public const int MAX_SNOOZE_DAYS = 366;

    public function __construct(
        private PhrPatientAccessService $accessService,
        private PhrReminderService $reminders,
    ) {}

    public function index(Request $request, int $patient): JsonResponse
    {
        $validated = $request->validate(['include_hidden' => ['sometimes', 'boolean']]);
        $userId = (int) $request->user()?->id;
        $resolved = $this->accessService->accessiblePatient($patient, $userId);
        $today = PhrReminderService::today();
        $all = $this->reminders->listWithGoals($resolved, true, $today);
        $includeHidden = (bool) ($validated['include_hidden'] ?? false);

        return response()->json([
            'reminders' => $includeHidden ? $all : array_values(array_filter($all, static fn (array $item): bool => $item['state'] === PhrReminderService::OPEN)),
            'hidden_count' => count(array_filter($all, static fn (array $item): bool => $item['state'] !== PhrReminderService::OPEN)),
            // The day the items were computed for, from which a snooze date counts.
            'as_of' => $today->toDateString(),
            'refill_lead_days' => PhrReminderService::leadDays(),
            'can_manage' => $this->accessService->canWrite($resolved, $userId),
        ]);
    }

    /** Snooze the item until a date, or dismiss it. Answers with the item as the list reads it. */
    public function update(Request $request, int $patient, string $key): JsonResponse
    {
        $today = PhrReminderService::today();
        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in([PhrReminderState::SNOOZED, PhrReminderState::DISMISSED])],
            'snoozed_until' => [
                Rule::requiredIf($request->input('status') === PhrReminderState::SNOOZED),
                Rule::prohibitedIf($request->input('status') !== PhrReminderState::SNOOZED),
                'date_format:Y-m-d',
                'after:'.$today->toDateString(),
                'before_or_equal:'.$today->addDays(self::MAX_SNOOZE_DAYS)->toDateString(),
            ],
        ]);
        $resolved = $this->accessService->writablePatient($patient, (int) $request->user()?->id);
        $until = isset($validated['snoozed_until']) ? CarbonImmutable::parse((string) $validated['snoozed_until']) : null;

        return response()->json([
            'reminder' => $this->reminders->decide($resolved, $key, (string) $validated['status'], $until, $today),
        ]);
    }

    /** Show a snoozed or dismissed item again. */
    public function destroy(Request $request, int $patient, string $key): JsonResponse
    {
        $resolved = $this->accessService->writablePatient($patient, (int) $request->user()?->id);

        return response()->json(['reminder' => $this->reminders->decide($resolved, $key, null)]);
    }
}
