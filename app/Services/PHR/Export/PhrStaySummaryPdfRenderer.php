<?php

namespace App\Services\PHR\Export;

use Barryvdh\DomPDF\Facade\Pdf;

/**
 * The PDF of a stay summary (#493): the summary PhrStaySummary built, laid out by
 * `phr.pdf.stay-summary` and rendered with dompdf, as the patient summary PDF is. It is
 * rendered on request and streamed to the browser, never stored.
 */
final class PhrStaySummaryPdfRenderer
{
    /**
     * @param  array<string, mixed>  $summary  PhrStaySummary::build()
     * @param  callable(string, int): string  $recordUrl  the app URL of a record (a page id and a record id)
     */
    public function render(array $summary, callable $recordUrl): string
    {
        $appName = (string) config('app.name', 'PHR');

        return Pdf::loadView('phr.pdf.stay-summary', [
            'summary' => $summary,
            'recordUrl' => $recordUrl,
        ])
            ->setPaper('letter')
            ->addInfo([
                'Creator' => $appName,
                'Author' => $appName,
                'Title' => (string) $summary['title'],
            ])
            ->output();
    }
}
