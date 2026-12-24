<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\AgentApi\ReadAgentLabTrendRequest;
use App\Models\PhrPatient;
use App\Services\PHR\Access\PhrPatientAccessService;
use App\Services\PHR\Labs\PhrLabTrends;
use Illuminate\Http\JsonResponse;

/** lab_trends.list, lab_trends.get and lab_panels.get: read-only, computed from the record. */
final class AgentLabTrendController extends Controller
{
    public const int DEFAULT_POINTS = 100;

    public const int DEFAULT_DRAWS = 10;

    public function __construct(
        private PhrPatientAccessService $accessService,
        private PhrLabTrends $trends,
    ) {}

    public function index(ReadAgentLabTrendRequest $request, int $patient): JsonResponse
    {
        $resolved = $this->patient($request, $patient);

        return response()->json(['resource_type' => 'lab_trend_list', 'patient_id' => $resolved->id, 'data' => $this->trends->summary($resolved)]);
    }

    public function show(ReadAgentLabTrendRequest $request, int $patient, string $test): JsonResponse
    {
        $resolved = $this->patient($request, $patient);

        return response()->json([
            'resource_type' => 'lab_trend',
            'patient_id' => $resolved->id,
            'data' => $this->trends->trend($resolved, $test, $request->limit(self::DEFAULT_POINTS)),
        ]);
    }

    public function panel(ReadAgentLabTrendRequest $request, int $patient, string $panel): JsonResponse
    {
        $resolved = $this->patient($request, $patient);

        return response()->json([
            'resource_type' => 'lab_panel',
            'patient_id' => $resolved->id,
            'data' => $this->trends->panel($resolved, $panel, $request->limit(self::DEFAULT_DRAWS)),
        ]);
    }

    private function patient(ReadAgentLabTrendRequest $request, int $patient): PhrPatient
    {
        return $this->accessService->accessiblePatientWithCurrentGrant($patient, (int) $request->user('api')?->id);
    }
}
