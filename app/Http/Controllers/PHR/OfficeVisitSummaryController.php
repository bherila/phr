<?php

namespace App\Http\Controllers\PHR;

use App\Http\Controllers\Controller;
use App\Services\PHR\Access\PhrPatientAccessService;
use App\Services\PHR\Encounters\PhrStaySummary;
use App\Services\PHR\Export\PhrStaySummaryPdfRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A visit's or stay's summary for a primary care doctor (#493), as the visit page shows it
 * and as a PDF. Anyone who can read the patient reads it; a patient they cannot read, or a
 * visit that is not that patient's or was withdrawn, is a 404. The PDF is rendered on request
 * and streamed, never stored.
 */
final class OfficeVisitSummaryController extends Controller
{
    public function __construct(
        private PhrPatientAccessService $accessService,
        private PhrStaySummary $summaries,
    ) {}

    public function show(Request $request, int $patient, int $visit): JsonResponse
    {
        $resolved = $this->accessService->accessiblePatient($patient, (int) $request->user()?->id);

        return response()->json([
            'summary' => $this->summaries->build($resolved, $visit),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function pdf(Request $request, int $patient, int $visit, PhrStaySummaryPdfRenderer $renderer): StreamedResponse
    {
        $resolved = $this->accessService->accessiblePatient($patient, (int) $request->user()?->id);
        $summary = $this->summaries->build($resolved, $visit);
        $patientId = (int) $resolved->id;
        $pdf = $renderer->render($summary, static fn (string $page, int $id): string => url("/phr/patient/{$patientId}/{$page}/{$id}"));
        $date = $summary['stay']['started_at'] ?? $summary['stay']['visit_date'];
        $filename = sprintf('%s-%s%d.pdf', $summary['title'] === 'Hospital stay summary' ? 'stay-summary' : 'visit-summary', is_string($date) ? substr($date, 0, 10).'-' : '', $visit);

        return response()->streamDownload(static function () use ($pdf): void {
            echo $pdf;
        }, $filename, [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
