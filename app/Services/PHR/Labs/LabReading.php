<?php

namespace App\Services\PHR\Labs;

use App\Models\PhrLabResult;
use App\Services\PHR\Import\ValueCoercion;
use App\Support\PHR\Labs\LabAnalyteCatalog;
use App\Support\PHR\Labs\LabAnalyteMatcher;
use App\Support\PHR\Labs\LabUnits;
use Carbon\CarbonInterface;

/**
 * One lab result as it stands in a series: which test it is, when it was drawn, and its value
 * and range in the series' unit. The source's own name, value and unit stay beside them.
 *
 * `value` is null when the result cannot be put on the series' scale, and `problem` says why.
 * A bound ("<5") has its number as `value` and says so in `comparator`: it can be drawn, but
 * it is not a measurement to compare with one.
 */
final readonly class LabReading
{
    /** The result is words, or a number nothing states. */
    public const string NOT_NUMERIC = 'not_numeric';

    /** The source gave no unit, so its number could be in any of the test's units. */
    public const string NO_UNIT = 'no_unit';

    /** The unit is one the test is not known to be reported in. */
    public const string OTHER_UNIT = 'other_unit';

    /** Neither when it was drawn nor when it was resulted is known, so it has no place in time. */
    public const string NO_DATE = 'no_date';

    /**
     * @param  string  $series  the catalog key, or a key of the result's own name and unit
     * @param  LabAnalyteMatcher::BY_*|null  $matchedBy  null when the catalog does not know the test
     * @param  float|null  $exact  `value` before a conversion rounded it, to tell two measurements apart
     * @param  self::NOT_NUMERIC|self::NO_UNIT|self::OTHER_UNIT|null  $problem
     */
    private function __construct(
        public PhrLabResult $result,
        public string $series,
        public ?string $analyte,
        public ?string $matchedBy,
        public ?CarbonInterface $at,
        public ?float $value,
        public ?float $exact,
        public ?string $comparator,
        public ?string $problem,
        public ?float $rangeMin,
        public ?float $rangeMax,
        public bool $converted,
    ) {}

    public static function of(PhrLabResult $result): self
    {
        $match = LabAnalyteMatcher::match($result->loinc_code, $result->analyte ?? $result->test_name, $result->test_name, $result->unit);
        $analyte = $match['analyte'] ?? null;
        [$number, $comparator] = self::number($result);
        // A test the catalog does not know is only ever compared in the very unit it states. With
        // none stated its numbers could be in any, a percentage in one and a count in the next.
        $convert = static fn (?float $value, ?string $unit): ?float => match (true) {
            $value === null => null,
            $analyte !== null => LabAnalyteCatalog::convert($analyte, $value, $unit),
            default => trim((string) $unit) === '' ? null : $value,
        };
        $value = $convert($number, $result->unit);
        $folded = LabUnits::fold($result->unit);
        $rangeUnit = $result->range_unit ?? $result->unit;
        $ranged = $analyte !== null || LabUnits::fold($rangeUnit) === $folded;

        return new self(
            result: $result,
            series: $analyte ?? self::ownSeries($result->loinc_code, $result->analyte ?? $result->test_name, $result->test_name, $result->unit),
            analyte: $analyte,
            matchedBy: $match['by'] ?? null,
            // When the sample was taken is when the body held this much of it.
            at: $result->collection_datetime ?? $result->result_datetime,
            value: $value,
            exact: $value === null || $number === null || $analyte === null ? $value : LabAnalyteCatalog::convertExactly($analyte, $number, $result->unit),
            comparator: $comparator,
            problem: match (true) {
                $value !== null => null,
                $number === null => self::NOT_NUMERIC,
                $folded === LabUnits::NONE => self::NO_UNIT,
                default => self::OTHER_UNIT,
            },
            rangeMin: $ranged ? $convert(self::decimal($result->range_min), $rangeUnit) : null,
            rangeMax: $ranged ? $convert(self::decimal($result->range_max), $rangeUnit) : null,
            converted: $number !== null && $value !== null && $value !== $number,
        );
    }

    /** Whether this is a measurement that can be compared with another of the same series. */
    public function isMeasured(): bool
    {
        return $this->value !== null && $this->comparator === null;
    }

    /**
     * The series of a test the catalog does not know: results with the same code, name and unit,
     * and never a blood test with one of another specimen.
     */
    public static function ownSeries(?string $loinc, ?string $name, ?string $panel, ?string $unit): string
    {
        return 'own:'.implode('|', [
            trim((string) $loinc),
            LabAnalyteMatcher::fold($name),
            LabUnits::fold($unit),
            LabAnalyteMatcher::isAnotherTest($name, $panel) ? LabAnalyteMatcher::fold($panel) : '',
        ]);
    }

    /**
     * The result's number and the inequality it was stated with. The inequality may be only in
     * the text ("<5 mg/dL" beside a value_numeric of 5), so the text is read even when there is a
     * number. A number that is only the text with its comma dropped ("5,4" stored as 54) is one an
     * earlier import misread, and is not used.
     *
     * @return array{0: float|null, 1: string|null}
     */
    public static function number(PhrLabResult $result): array
    {
        $text = trim((string) $result->value);
        $stated = null;
        if (preg_match('/^(<|>|≤|≥)\s*(=|or\s*=|or\s+equal\s+to)?\s*(?=[+-]?[\d.])/u', $text, $parts) === 1) {
            $stated = strtr($parts[1], ['≤' => '<=', '≥' => '>=']);
            $stated .= isset($parts[2]) && strlen($stated) === 1 ? '=' : '';
            // The number the limit is, up to its unit. "1.0E+01" is all number; the "E3" of a
            // "5E3/uL" is the unit's.
            $text = substr($text, strlen($parts[0]));
            $text = preg_match('/^[+-]?[\d.,]*\d(?:e(?:[+-]\d+|\d+(?![\w\/])))?/i', $text, $literal) === 1 ? $literal[0] : $text;
        }
        $read = self::decimal(ValueCoercion::numeric($text));
        $number = self::decimal($result->value_numeric);
        if ($read === null && $number !== null && str_contains($text, ',') && self::decimal(str_replace(',', '', $text)) === $number) {
            $number = null;
        }
        $number ??= $read;
        $comparator = trim((string) $result->value_comparator) ?: $stated;

        return [$number, $number === null ? null : $comparator];
    }

    private static function decimal(?string $value): ?float
    {
        return $value !== null && is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }
}
