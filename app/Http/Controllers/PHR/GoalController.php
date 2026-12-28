<?php

namespace App\Http\Controllers\PHR;

use App\Http\Controllers\Controller;
use App\Http\Requests\PHR\StoreGoalRequest;
use App\Http\Requests\PHR\UpdateGoalRequest;
use App\Services\PHR\Access\PhrPatientAccessService;
use App\Services\PHR\Goals\PhrGoalService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A patient's goals. Anyone who can read the patient sees them; people who can edit the patient
 * set, change, finish and delete them.
 */
final class GoalController extends Controller
{
    public function __construct(
        private PhrPatientAccessService $accessService,
        private PhrGoalService $goals,
    ) {}

    public function index(Request $request, int $patient): JsonResponse
    {
        $userId = (int) $request->user()?->id;
        $resolved = $this->accessService->accessiblePatient($patient, $userId);

        return response()->json([
            'goals' => $this->goals->list($resolved, CarbonImmutable::today()),
            'can_manage' => $this->accessService->canWrite($resolved, $userId),
        ]);
    }

    /** What the record already measures, to set a goal for, and whom it could be set with. */
    public function choices(Request $request, int $patient): JsonResponse
    {
        $resolved = $this->accessService->writablePatient($patient, (int) $request->user()?->id);

        return response()->json($this->goals->choices($resolved, CarbonImmutable::today()));
    }

    public function show(Request $request, int $patient, int $goal): JsonResponse
    {
        $userId = (int) $request->user()?->id;
        $resolved = $this->accessService->accessiblePatient($patient, $userId);

        return response()->json([
            'goal' => $this->goals->read($resolved, $goal, CarbonImmutable::today()),
            'can_manage' => $this->accessService->canWrite($resolved, $userId),
        ]);
    }

    public function store(StoreGoalRequest $request, int $patient): JsonResponse
    {
        $userId = (int) $request->user()?->id;
        $resolved = $this->accessService->writablePatient($patient, $userId);

        return response()->json(['goal' => $this->goals->create($resolved, $userId, $request->validated(), CarbonImmutable::today())], 201);
    }

    public function update(UpdateGoalRequest $request, int $patient, int $goal): JsonResponse
    {
        $resolved = $this->accessService->writablePatient($patient, (int) $request->user()?->id);

        return response()->json(['goal' => $this->goals->update($resolved, $goal, $request->validated(), CarbonImmutable::today())]);
    }

    public function destroy(Request $request, int $patient, int $goal): Response
    {
        $this->goals->delete($this->accessService->writablePatient($patient, (int) $request->user()?->id), $goal);

        return response()->noContent();
    }
}
