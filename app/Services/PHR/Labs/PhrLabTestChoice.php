<?php

namespace App\Services\PHR\Labs;

use App\Models\PhrPatient;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A person says which test an unrecognized series is: its LOINC code goes on every result they
 * were shown, or on none.
 */
final class PhrLabTestChoice
{
    /**
     * An opaque name for an unrecognized series, to send back with the choice: it says which
     * test the results were when the person saw them. Null where the trend is of a known test.
     *
     * @param  array<string, mixed>  $trend  a PhrLabTrends::trend() result
     */
    public static function series(array $trend): ?string
    {
        $readings = [...$trend['points'], ...$trend['not_comparable']];
        $shown = $readings[0] ?? null;

        return $trend['key'] !== null || $shown === null
            ? null
            : self::opaque(LabReading::ownSeries($shown['loinc_code'], $shown['source_name'], $shown['panel'], $shown['source_unit']));
    }

    /**
     * Every result is locked, in id order, and read again before any is written. One that is
     * gone, no longer stands, or is now another test (renamed, given a code or a unit) refuses
     * them all: the person did not say that of it.
     *
     * @param  list<int>  $resultIds
     */
    public function apply(PhrPatient $patient, string $series, array $resultIds, string $loinc): void
    {
        sort($resultIds);
        DB::transaction(static function () use ($patient, $series, $resultIds, $loinc): void {
            $results = [];
            foreach ($resultIds as $id) {
                $result = PhrLabTrends::standing($patient)->whereKey($id)->lockForUpdate()->first();
                if ($result === null || PhrLabTrends::isWithdrawn($result) || ! hash_equals(self::opaque(LabReading::of($result)->series), $series)) {
                    throw new ConflictHttpException('One of these results changed since the page loaded, so none were changed. Reload the page and choose again.');
                }
                $results[] = $result;
            }
            foreach ($results as $result) {
                $offered = PhrLabTrends::choicesFor($result->loinc_code, $result->analyte ?? $result->test_name, $result->test_name, $result->unit);
                if (! in_array($loinc, array_column($offered, 'loinc_code'), true)) {
                    throw ValidationException::withMessages(['loinc_code' => 'These results cannot be that test.']);
                }
            }
            foreach ($results as $result) {
                $result->update(['loinc_code' => $loinc]);
            }
        });
    }

    private static function opaque(string $series): string
    {
        return hash('sha256', $series);
    }
}
