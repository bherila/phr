<?php

namespace App\Services\PHR\Labs;

use App\Models\PhrLabResult;
use App\Models\PhrPatient;
use App\Support\PHR\Labs\LabAnalyteCatalog;
use App\Support\PHR\Labs\LabAnalyteMatcher;
use App\Support\PHR\Labs\LabUnits;
use App\Support\PHR\PhrRecordLifecycle;
use App\Support\PHR\PhrReviewStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * A patient's lab results as the same test over time, whatever each lab called it and whichever
 * unit it used (see LabAnalyteMatcher). Computed from the record on every read; nothing is stored.
 *
 * Only results that stand are read: not deleted, not retracted, not rejected in review, and not
 * canceled or entered in error by their source. A result still waiting for review is included and
 * says so.
 */
final class PhrLabTrends
{
    /** Statuses with which a source withdraws a result. */
    private const array WITHDRAWN = ['cancelled', 'canceled', 'entered-in-error', 'entered in error'];

    /** What a reading uses, so a long history does not load every note and comment. */
    private const array COLUMNS = [
        'id', 'patient_id', 'review_status', 'test_name', 'analyte', 'loinc_code', 'value', 'value_numeric', 'value_comparator', 'unit',
        'range_min', 'range_max', 'range_min_inclusive', 'range_max_inclusive', 'range_unit', 'reference_range_text', 'abnormal_flag', 'result_status', 'resulting_lab',
        'collection_datetime', 'result_datetime', 'collected_at_precision', 'resulted_at_precision',
    ];

    /**
     * Every test the patient has a result for: the catalog's tests with their latest reading,
     * in catalog order, then the names it does not know. With `$recent`, each also has its newest
     * measurements (never a bound or a word), oldest first, and the one to set beside the latest.
     *
     * @return array{tests: list<array<string, mixed>>, unmatched: list<array<string, mixed>>, panels: list<array<string, mixed>>}
     */
    public function summary(PhrPatient $patient, int $recent = 0): array
    {
        $series = [];
        foreach ($this->readings($patient) as $reading) {
            $series[$reading->series][] = $reading;
        }

        $tests = [];
        $panels = [];
        foreach (LabAnalyteCatalog::ANALYTES as $key => $entry) {
            if (! isset($series[$key])) {
                continue;
            }
            $memberOf = LabAnalyteCatalog::panelsOf($key);
            $panels = [...$panels, ...$memberOf];
            $tests[] = [
                'key' => $key,
                'name' => $entry['name'],
                'unit' => $entry['unit'],
                'panels' => $memberOf,
                ...$this->counted($series[$key], $recent),
            ];
        }

        $unmatched = [];
        foreach ($series as $readings) {
            if ($readings[0]->analyte !== null) {
                continue;
            }
            $latest = $readings[array_key_last($readings)]->result;
            $unmatched[] = [
                'name' => $latest->analyte ?? $latest->test_name ?? 'Lab result',
                'panel' => $latest->test_name,
                'unit' => $latest->unit,
                ...$this->counted($readings, $recent),
            ];
        }
        usort($unmatched, static fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['latest']['result_id']] <=> [mb_strtolower($b['name']), $b['latest']['result_id']]);

        return [
            'tests' => $tests,
            'unmatched' => $unmatched,
            'panels' => array_values(array_map(
                static fn (string $key): array => ['key' => $key, 'name' => LabAnalyteCatalog::PANELS[$key]['name'], 'title' => LabAnalyteCatalog::PANELS[$key]['title']],
                array_filter(array_keys(LabAnalyteCatalog::PANELS), static fn (string $key): bool => in_array($key, $panels, true)),
            )),
        ];
    }

    /**
     * One test's readings, oldest first: the test a catalog key names, or the one a lab result
     * (by its id) is of. An unknown key, or a result that is not the patient's or does not
     * stand, is a 404; a catalog test the patient never had is an empty series.
     *
     * With `$limit`, the newest readings only; `total_points` and `total_not_comparable` count
     * them all.
     *
     * @return array<string, mixed>
     */
    public function trend(PhrPatient $patient, string $test, ?int $limit = null): array
    {
        $readings = $this->readings($patient);
        $series = $test;
        if (ctype_digit($test)) {
            $named = array_values(array_filter($readings, static fn (LabReading $reading): bool => $reading->result->id === (int) $test));
            $series = ($named[0] ?? throw (new ModelNotFoundException)->setModel(PhrLabResult::class, [$test]))->series;
        } elseif (! isset(LabAnalyteCatalog::ANALYTES[$test])) {
            throw (new ModelNotFoundException)->setModel(PhrLabResult::class, [$test]);
        }

        return $this->trendOf($series, array_values(array_filter($readings, static fn (LabReading $reading): bool => $reading->series === $series)), $limit);
    }

    /**
     * Several catalog tests' trends, as trend(), from one read of the patient's results.
     *
     * @param  list<string>  $tests
     * @return array<string, array<string, mixed>>
     */
    public function trends(PhrPatient $patient, array $tests): array
    {
        $series = array_fill_keys($tests, []);
        foreach ($this->readings($patient) as $reading) {
            if (isset($series[$reading->series])) {
                $series[$reading->series][] = $reading;
            }
        }
        $trends = [];
        foreach ($series as $test => $readings) {
            $trends[$test] = $this->trendOf((string) $test, $readings, null);
        }

        return $trends;
    }

    /**
     * @param  list<LabReading>  $readings  one series', oldest first
     * @return array<string, mixed>
     */
    private function trendOf(string $series, array $readings, ?int $limit): array
    {
        $entry = LabAnalyteCatalog::ANALYTES[$series] ?? null;
        $latest = $readings === [] ? null : $readings[array_key_last($readings)]->result;
        $points = [];
        $notComparable = [];
        foreach ($this->merged($readings) as [$reading, $ids]) {
            if ($reading->at === null || $reading->value === null) {
                $notComparable[] = [...$this->point($reading, $ids), 'reason' => $reading->problem ?? LabReading::NO_DATE];
            } else {
                $points[] = $this->point($reading, $ids);
            }
        }

        return [
            'key' => $entry === null ? null : $series,
            'name' => $entry['name'] ?? $latest->analyte ?? $latest->test_name ?? 'Lab result',
            'unit' => $entry['unit'] ?? $latest?->unit,
            'note' => $entry['note'] ?? null,
            'panels' => $entry === null ? [] : LabAnalyteCatalog::panelsOf($series),
            'total_points' => count($points),
            'points' => $limit === null ? $points : array_slice($points, -$limit),
            'total_not_comparable' => count($notComparable),
            'not_comparable' => $limit === null ? $notComparable : array_slice($notComparable, -$limit),
        ];
    }

    /**
     * The catalog tests a person may say an unrecognized series is, each with the LOINC code
     * that says so. None where the source's code already names another test, or where the name
     * says another specimen; else those reported in the series' unit, or all when it has none.
     * The code agrees with the unit: a glucose in mmol/L is not given the code for mg/dL.
     *
     * @param  array<string, mixed>  $trend  a trend() result
     * @return list<array{loinc_code: string, name: string, unit: string}>
     */
    public function choices(array $trend): array
    {
        $readings = [...$trend['points'], ...$trend['not_comparable']];
        $latest = $readings[array_key_last($readings)] ?? null;

        return $trend['key'] !== null || $latest === null ? [] : self::choicesFor($latest['loinc_code'], $latest['source_name'], $latest['panel'], $latest['source_unit']);
    }

    /** @return list<array{loinc_code: string, name: string, unit: string}> as choices(), for one unrecognized result */
    public static function choicesFor(?string $loinc, ?string $name, ?string $panel, ?string $sourceUnit): array
    {
        if ($loinc !== null || LabAnalyteMatcher::isAnotherTest($name, $panel)) {
            return [];
        }
        $unit = LabUnits::fold($sourceUnit);
        $choices = [];
        foreach (LabAnalyteCatalog::ANALYTES as $key => $entry) {
            if ($unit === LabUnits::NONE || isset($entry['units'][$unit])) {
                $code = LabAnalyteCatalog::codeFor($key, $unit);
                if ($code !== null) {
                    $choices[] = ['loinc_code' => $code, 'name' => $entry['name'], 'unit' => $entry['unit']];
                }
            }
        }

        return $choices;
    }

    /**
     * A panel as a grid: its tests, and the draws that measured any of them, newest first. A
     * draw is one moment, so tests ordered separately but taken together share a column.
     *
     * @return array<string, mixed>
     */
    public function panel(PhrPatient $patient, string $panel, int $limit): array
    {
        $entry = LabAnalyteCatalog::PANELS[$panel] ?? throw (new ModelNotFoundException)->setModel(PhrLabResult::class, [$panel]);
        $draws = [];
        foreach ($this->merged($this->readings($patient)) as [$reading, $ids]) {
            if ($reading->at === null || ! in_array($reading->analyte, $entry['analytes'], true)) {
                continue;
            }
            // Two values for one test at one moment are a correction, or two sources that
            // disagree; the later record is shown and the other named, never dropped unsaid.
            $at = $reading->at->toDateTimeString();
            $shown = $draws[$at][$reading->analyte] ?? null;
            $draws[$at][$reading->analyte] = [
                ...$this->point($reading, $ids),
                'other_result_ids' => $shown === null ? [] : [...$shown['other_result_ids'], ...$shown['result_ids']],
            ];
        }
        krsort($draws);
        $shown = array_slice($draws, 0, $limit, true);
        $measured = array_keys(array_merge(...array_values($shown)));

        return [
            'key' => $panel,
            'name' => $entry['name'],
            'title' => $entry['title'],
            'tests' => array_values(array_map(
                static fn (string $key): array => ['key' => $key, 'name' => LabAnalyteCatalog::ANALYTES[$key]['name'], 'unit' => LabAnalyteCatalog::ANALYTES[$key]['unit']],
                array_filter($entry['analytes'], static fn (string $key): bool => in_array($key, $measured, true)),
            )),
            'total_draws' => count($draws),
            'draws' => array_map(
                static fn (string $at, array $results): array => ['at' => $at, 'results' => $results],
                array_keys($shown),
                array_values($shown),
            ),
        ];
    }

    /**
     * Which way each result moved from the reading before it, by result id: 'up', 'down' or
     * 'flat', or null where there is none, or where either is a bound: 8 after "<5" is not a fall
     * from the 10 before that, even where the bound's unit is unknown. A result that is not a
     * number is passed over. A result that does not stand has no trend, and no key.
     *
     * @param  list<int>  $resultIds
     * @return array<int, 'up'|'down'|'flat'|null>
     */
    public function directions(PhrPatient $patient, array $resultIds): array
    {
        return array_map(
            static fn (array $pair): ?string => $pair[1] !== null && $pair[1]->isMeasured() && $pair[0]->isMeasured()
                ? ['down', 'flat', 'up'][($pair[0]->value <=> $pair[1]->value) + 1]
                : null,
            $this->withPrevious($patient, $resultIds),
        );
    }

    /**
     * The measurement before each result, by result id, where both are measurements of one test:
     * what to set beside a result to say it moved. Results with nothing to compare have no key.
     *
     * @param  list<int>  $resultIds
     * @return array<int, array{at: string|null, value: float|null, current: float|null, unit: string|null}>
     */
    public function previous(PhrPatient $patient, array $resultIds): array
    {
        $previous = [];
        foreach ($this->withPrevious($patient, $resultIds) as $id => [$reading, $before]) {
            if ($before !== null && $before->isMeasured() && $reading->isMeasured()) {
                $previous[$id] = [
                    'at' => $before->at?->toDateTimeString(),
                    'value' => $before->value,
                    // The result itself in the same unit, which may not be the one its lab wrote.
                    'current' => $reading->value,
                    'unit' => LabAnalyteCatalog::ANALYTES[$reading->series]['unit'] ?? $reading->result->unit,
                ];
            }
        }

        return $previous;
    }

    /**
     * Each asked-for result that stands, with the reading of its test at the moment before it.
     *
     * @param  list<int>  $resultIds
     * @return array<int, array{0: LabReading, 1: LabReading|null}>
     */
    private function withPrevious(PhrPatient $patient, array $resultIds): array
    {
        $asked = array_fill_keys($resultIds, true);
        $pairs = [];
        /** @var array<string, LabReading> $previous the latest reading of each series so far */
        $previous = [];
        /** @var array<string, LabReading> $current the reading at the moment being read */
        $current = [];
        foreach ($this->readings($patient) as $reading) {
            if (isset($asked[$reading->result->id])) {
                $pairs[$reading->result->id] = [$reading, null];
            }
            if ($reading->at === null || ($reading->value === null && $reading->comparator === null)) {
                continue;
            }
            // Results of one moment (a duplicate, a correction) are each compared with the
            // moment before, not with one another.
            if (isset($current[$reading->series]) && ! $current[$reading->series]->at?->equalTo($reading->at)) {
                $previous[$reading->series] = $current[$reading->series];
            }
            $current[$reading->series] = $reading;
            if (isset($asked[$reading->result->id])) {
                $pairs[$reading->result->id] = [$reading, $previous[$reading->series] ?? null];
            }
        }

        return $pairs;
    }

    /** @return list<LabReading> oldest first, with undated results before all others */
    private function readings(PhrPatient $patient): array
    {
        $readings = [];
        foreach (self::standing($patient)->orderBy('id')->get(self::COLUMNS) as $result) {
            if (! self::isWithdrawn($result)) {
                $readings[] = LabReading::of($result);
            }
        }
        usort($readings, static fn (LabReading $a, LabReading $b): int => [$a->at?->getTimestamp() ?? PHP_INT_MIN, $a->result->id] <=> [$b->at?->getTimestamp() ?? PHP_INT_MIN, $b->result->id]);

        return $readings;
    }

    /**
     * The patient's results that are read, but for those isWithdrawn() leaves out.
     *
     * @return Builder<PhrLabResult>
     */
    public static function standing(PhrPatient $patient): Builder
    {
        $query = PhrLabResult::query()->where('patient_id', $patient->id)->where('review_status', '!=', PhrReviewStatus::REJECTED);
        PhrRecordLifecycle::scopeLive($query);

        return $query;
    }

    /** Whether the source canceled a result or entered it in error. */
    public static function isWithdrawn(PhrLabResult $result): bool
    {
        return in_array(mb_strtolower(trim((string) $result->result_status)), self::WITHDRAWN, true);
    }

    /**
     * One reading for each measurement: the same test, moment and value read from two sources
     * (a C-CDA and a FHIR export of one chart) is one measurement, with both records' ids. It
     * takes the place of its latest record, so the last of a moment's values is the latest one.
     * Values are compared before a conversion rounds them, so two that only then look alike stay
     * two; to ten digits, so one value written in two units is still one.
     *
     * @param  list<LabReading>  $readings
     * @return list<array{0: LabReading, 1: list<int>}>
     */
    private function merged(array $readings): array
    {
        $merged = [];
        foreach ($readings as $reading) {
            $id = $reading->result->id;
            $key = $reading->at === null || $reading->value === null
                ? 'result:'.$id
                : implode("\0", [$reading->series, $reading->at->toDateTimeString(), $reading->comparator, sprintf('%.9e', $reading->exact)]);
            $ids = [...($merged[$key][1] ?? []), $id];
            unset($merged[$key]);
            $merged[$key] = [$reading, $ids];
        }

        return array_values($merged);
    }

    /**
     * @param  non-empty-list<LabReading>  $readings  oldest first
     * @param  int  $recent  how many of the newest measurements to add, for a small trend
     * @return array{count: int, latest: array<string, mixed>, recent?: list<array{result_id: int, at: string|null, value: float|null}>, previous?: array{at: string|null, value: float|null}|null}
     */
    private function counted(array $readings, int $recent): array
    {
        $merged = $this->merged($readings);
        [$latest, $ids] = $merged[array_key_last($merged)];
        $counted = ['count' => count($merged), 'latest' => $this->point($latest, $ids)];
        if ($recent === 0) {
            return $counted;
        }

        $measured = array_values(array_filter(
            array_column($merged, 0),
            static fn (LabReading $reading): bool => $reading->at !== null && $reading->isMeasured(),
        ));

        $before = self::before($latest, $readings);

        return [
            ...$counted,
            'recent' => array_map(
                static fn (LabReading $reading): array => ['result_id' => $reading->result->id, 'at' => $reading->at?->toDateTimeString(), 'value' => $reading->value],
                array_slice($measured, -$recent),
            ),
            'previous' => $before === null ? null : ['at' => $before->at?->toDateTimeString(), 'value' => $before->value],
        ];
    }

    /**
     * The measurement a test's latest one moved from, by the rule of withPrevious(): the last
     * reading of an earlier moment, and none where that is a bound. The small trend cannot say
     * it: it leaves bounds out, and holds every value of one moment.
     *
     * @param  non-empty-list<LabReading>  $readings  oldest first
     */
    private static function before(LabReading $latest, array $readings): ?LabReading
    {
        if ($latest->at === null || ! $latest->isMeasured()) {
            return null;
        }
        foreach (array_reverse($readings) as $reading) {
            if ($reading->at !== null && $reading->at->lessThan($latest->at) && ($reading->value !== null || $reading->comparator !== null)) {
                return $reading->isMeasured() ? $reading : null;
            }
        }

        return null;
    }

    /**
     * @param  list<int>  $ids
     * @return array<string, mixed>
     */
    private function point(LabReading $reading, array $ids): array
    {
        $result = $reading->result;
        $precision = $result->collection_datetime !== null ? $result->collected_at_precision : $result->resulted_at_precision;

        return [
            'result_id' => $result->id,
            'result_ids' => $ids,
            'at' => $reading->at?->toDateTimeString(),
            'date_only' => $precision === 'date',
            'value' => $reading->value,
            'comparator' => $reading->comparator,
            'converted' => $reading->converted,
            'range_min' => $reading->rangeMin,
            'range_max' => $reading->rangeMax,
            'range_min_inclusive' => $reading->rangeMin === null ? null : $result->range_min_inclusive,
            'range_max_inclusive' => $reading->rangeMax === null ? null : $result->range_max_inclusive,
            'loinc_code' => $result->loinc_code,
            'source_name' => $result->analyte ?? $result->test_name,
            'source_value' => $result->displayValue(),
            'source_unit' => $result->unit,
            'source_range' => $result->reference_range_text,
            'panel' => $result->test_name,
            'abnormal_flag' => $result->abnormal_flag,
            'resulting_lab' => $result->resulting_lab,
            'review_status' => $result->review_status,
            'matched_by' => $reading->matchedBy,
        ];
    }
}
