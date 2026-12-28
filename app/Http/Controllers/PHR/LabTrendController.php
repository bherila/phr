<?php

namespace App\Http\Controllers\PHR;

use App\Http\Controllers\Controller;
use App\Http\Requests\PHR\ChooseLabTestRequest;
use App\Models\PhrPatient;
use App\Services\PHR\Access\PhrPatientAccessService;
use App\Services\PHR\Labs\PhrLabTestChoice;
use App\Services\PHR\Labs\PhrLabTrends;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The Labs page's tests, one test's trend, and a panel's grid, as PhrLabTrends computes them. */
final class LabTrendController extends Controller
{
    /** Draws a panel's grid shows; the API has the rest. */
    private const int DRAWS = 50;

    /** The newest measurements of each test, for the list's small trends. */
    private const int RECENT = 8;

    public function __construct(
        private PhrPatientAccessService $accessService,
        private PhrLabTrends $trends,
    ) {}

    public function index(Request $request, int $patient): JsonResponse
    {
        return response()->json($this->trends->summary($this->patient($request, $patient), self::RECENT));
    }

    public function show(Request $request, int $patient, string $test): JsonResponse
    {
        $resolved = $this->patient($request, $patient);
        $trend = $this->trends->trend($resolved, $test);
        $canManage = $this->accessService->canWrite($resolved, (int) $request->user()?->id);

        return response()->json([
            'trend' => $trend,
            'choices' => $canManage ? $this->trends->choices($trend) : [],
            'series' => $canManage ? PhrLabTestChoice::series($trend) : null,
            'can_manage' => $canManage,
        ]);
    }

    /** Which test an unrecognized series is, on every result the person was shown or on none. */
    public function choose(ChooseLabTestRequest $request, PhrLabTestChoice $choice, int $patient): Response
    {
        $resolved = $this->accessService->writablePatient($patient, (int) $request->user()?->id);
        $choice->apply($resolved, (string) $request->validated('series'), $request->resultIds(), (string) $request->validated('loinc_code'));

        return response()->noContent();
    }

    public function panel(Request $request, int $patient, string $panel): JsonResponse
    {
        return response()->json(['panel' => $this->trends->panel($this->patient($request, $patient), $panel, self::DRAWS)]);
    }

    private function patient(Request $request, int $patient): PhrPatient
    {
        return $this->accessService->accessiblePatient($patient, (int) $request->user()?->id);
    }
}
