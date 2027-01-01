<?php

namespace App\Services\PHR\Import;

use App\Models\PhrPatientVital;
use App\Support\PHR\PhrClinicalNote;

/**
 * What a FHIR Observation (or one of its components) states as its value, in the text,
 * number and unit PHR stores. R4 lets a value be any of several types (value[x]); each is
 * read here, and one PHR does not know leaves the value blank rather than guessed at.
 */
final class PhrFhirObservationValue
{
    /** The value and vital_value columns' width. */
    private const int MAX_TEXT = 255;

    private const string SYSTOLIC = '8480-6';

    private const string DIASTOLIC = '8462-4';

    /**
     * The value of an Observation or a component: its text (a quantity with its unit, as
     * the source wrote it), its number where it is one, its amount (the number with any
     * comparator, without the unit) and its unit. A limit is not a measurement: "<5" is
     * kept as written, and has no number of its own. Nor is a date, even one of only a year.
     *
     * @param  array<array-key, mixed>  $holder
     * @return array{text: string|null, number: int|float|string|null, amount: string|null, unit: string|null, is_text: bool}
     */
    public static function of(array $holder): array
    {
        $quantity = $holder['valueQuantity'] ?? null;
        if (is_array($quantity) && $quantity !== []) {
            $comparator = self::comparator($quantity);
            $number = self::number($quantity);

            return [
                'text' => self::quantity($quantity), 'number' => $comparator === '' ? $number : null,
                'amount' => $number === null ? null : $comparator.$number, 'unit' => self::unit($quantity), 'is_text' => false,
            ];
        }
        if (is_int($holder['valueInteger'] ?? null)) {
            return ['text' => (string) $holder['valueInteger'], 'number' => $holder['valueInteger'], 'amount' => (string) $holder['valueInteger'], 'unit' => null, 'is_text' => false];
        }
        if (is_array($holder['valueRange'] ?? null)) {
            return self::range($holder['valueRange']);
        }

        $text = match (true) {
            is_scalar($holder['valueString'] ?? null) => (string) $holder['valueString'],
            is_array($holder['valueCodeableConcept'] ?? null) => self::concept($holder['valueCodeableConcept']),
            is_array($holder['valueRatio'] ?? null) => self::ratio($holder['valueRatio']),
            is_bool($holder['valueBoolean'] ?? null) => $holder['valueBoolean'] ? 'Yes' : 'No',
            is_string($holder['valueDateTime'] ?? null) => $holder['valueDateTime'],
            is_string($holder['valueTime'] ?? null) => $holder['valueTime'],
            default => null,
        };

        return ['text' => $text, 'number' => null, 'amount' => null, 'unit' => null, 'is_text' => $text !== null && $text === ($holder['valueDateTime'] ?? null)];
    }

    /**
     * An Observation with no value of its own that states its results as components: each
     * one's name and value, in order ("Flow rate: 2 L/min; Concentration: 28 %").
     *
     * @param  array<array-key, mixed>  $observation
     */
    public static function componentsText(array $observation): ?string
    {
        $parts = [];
        foreach (self::components($observation) as $component) {
            $text = self::of($component)['text'];
            $name = self::concept($component['code'] ?? null);
            if ($text !== null && $text !== '') {
                $parts[] = $name === null ? $text : $name.': '.$text;
            }
        }
        if ($parts === []) {
            return null;
        }
        $joined = implode('; ', $parts);

        return mb_strlen($joined) > self::MAX_TEXT ? mb_substr($joined, 0, self::MAX_TEXT - 1).'…' : $joined;
    }

    /**
     * A two-part vital sign. A blood pressure states its numbers as a systolic and a
     * diastolic component; PHR's own export states the first as the value and the second as
     * a component named "<vital> secondary", with the reading as text where the first is not
     * a number. A part that is only a limit (">200") is kept in the text and has no number.
     * Parts
     * in different units each state their own. Null for a vital that is neither.
     *
     * @param  array<array-key, mixed>  $observation
     * @return array{vital_value: string, value_numeric: int|float|string|null, value_numeric_secondary: int|float|string|null, unit: string|null, secondary_unit: string|null}|null
     */
    public static function pair(array $observation): ?array
    {
        $own = self::of($observation);
        $first = $second = null;
        foreach (self::components($observation) as $component) {
            $value = self::of($component);
            if ($value['amount'] === null) {
                continue;
            }
            $name = mb_strtolower((string) self::concept($component['code'] ?? null));
            if ($name === mb_strtolower(self::concept($observation['code'] ?? null).' secondary')) {
                $second ??= $value;
            } elseif ($own['amount'] !== null) {
                continue;
            } elseif (self::isCode($component, self::SYSTOLIC) || str_contains($name, 'systolic')) {
                $first ??= $value;
            } elseif (self::isCode($component, self::DIASTOLIC) || str_contains($name, 'diastolic')) {
                $second ??= $value;
            }
        }
        if ($first === null && $second === null) {
            return null;
        }
        $first ??= $own['amount'] === null ? null : $own;
        $ownUnits = $first !== null && $second !== null && PhrPatientVital::unitsDiffer($first['unit'], $second['unit']);

        return [
            'vital_value' => match (true) {
                $first === null && $own['text'] !== null && $own['text'] !== 'Diastolic '.$second['text'] => $own['text'],
                $second === null => 'Systolic '.$first['amount'],
                $first === null => 'Diastolic '.$second['amount'],
                $ownUnits => "{$first['amount']} {$first['unit']} / {$second['amount']} {$second['unit']}",
                default => $first['amount'].'/'.$second['amount'],
            },
            'value_numeric' => $first['number'] ?? null,
            'value_numeric_secondary' => $second['number'] ?? null,
            'unit' => $first['unit'] ?? $second['unit'] ?? null,
            'secondary_unit' => $second['unit'] ?? null,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $observation
     * @return list<array<array-key, mixed>>
     */
    private static function components(array $observation): array
    {
        return array_values(array_filter(is_array($observation['component'] ?? null) ? $observation['component'] : [], is_array(...)));
    }

    /** @param  array<array-key, mixed>  $component */
    private static function isCode(array $component, string $loinc): bool
    {
        $codings = data_get($component, 'code.coding');
        foreach (is_array($codings) ? $codings : [] as $coding) {
            if (is_array($coding) && ($coding['code'] ?? null) === $loinc && in_array($coding['system'] ?? null, [PhrClinicalNote::LOINC_SYSTEM, 'urn:oid:'.PhrClinicalNote::LOINC_OID], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A coded value's words: its text, else the first of its codings that has some. A bare
     * code is given as a code, so that a SNOMED number is never read as a measurement.
     */
    private static function concept(mixed $concept): ?string
    {
        if (! is_array($concept)) {
            return null;
        }
        $codings = array_filter(is_array($concept['coding'] ?? null) ? $concept['coding'] : [], is_array(...));
        foreach ([$concept['text'] ?? null, ...array_column($codings, 'display')] as $text) {
            if (is_scalar($text) && trim((string) $text) !== '') {
                return trim((string) $text);
            }
        }
        foreach (array_column($codings, 'code') as $code) {
            if (is_scalar($code) && trim((string) $code) !== '') {
                return is_numeric($code) ? 'Code '.$code : trim((string) $code);
            }
        }

        return null;
    }

    /**
     * A ratio as it is written: a titer as "1:128", one of amounts as "30 mg / 1 g".
     *
     * @param  array<array-key, mixed>  $ratio
     */
    private static function ratio(array $ratio): ?string
    {
        $sides = [];
        $units = false;
        foreach (['numerator', 'denominator'] as $side) {
            $quantity = is_array($ratio[$side] ?? null) ? $ratio[$side] : [];
            $text = self::quantity($quantity, unitless: ['1']);
            if ($text === null) {
                return null;
            }
            $units = $units || ! in_array(self::unit($quantity), [null, '1'], true);
            $sides[] = $text;
        }

        return implode($units ? ' / ' : ':', $sides);
    }

    /**
     * A range's two ends, or the one it has: both ends are within it.
     *
     * @param  array<array-key, mixed>  $range
     * @return array{text: string|null, number: null, amount: null, unit: string|null, is_text: bool}
     */
    private static function range(array $range): array
    {
        $low = is_array($range['low'] ?? null) ? $range['low'] : [];
        $high = is_array($range['high'] ?? null) ? $range['high'] : [];
        [$from, $to] = [self::number($low), self::number($high)];
        $unit = self::unit($low) ?? self::unit($high);
        $text = match (true) {
            $from !== null && $to !== null => $from.'-'.$to,
            $from !== null => '>='.$from,
            $to !== null => '<='.$to,
            default => null,
        };

        return ['text' => $text === null ? null : trim($text.' '.$unit), 'number' => null, 'amount' => null, 'unit' => $text === null ? null : $unit, 'is_text' => false];
    }

    /**
     * @param  array<array-key, mixed>  $quantity
     * @param  list<string>  $unitless  units that say there is none
     */
    private static function quantity(array $quantity, array $unitless = []): ?string
    {
        $number = self::number($quantity);
        if ($number === null) {
            return null;
        }
        $unit = self::unit($quantity);

        return trim(self::comparator($quantity).$number.' '.(in_array($unit, $unitless, true) ? '' : $unit));
    }

    /** @param  array<array-key, mixed>  $quantity */
    private static function comparator(array $quantity): string
    {
        $comparator = $quantity['comparator'] ?? null;

        return in_array($comparator, ['<', '<=', '>=', '>'], true) ? $comparator : '';
    }

    /** @param  array<array-key, mixed>  $quantity */
    private static function number(array $quantity): int|float|string|null
    {
        $value = $quantity['value'] ?? null;

        return is_int($value) || is_float($value) || (is_string($value) && trim($value) !== '') ? $value : null;
    }

    /** @param  array<array-key, mixed>  $quantity */
    private static function unit(array $quantity): ?string
    {
        $unit = $quantity['unit'] ?? $quantity['code'] ?? null;

        return is_scalar($unit) && trim((string) $unit) !== '' ? (string) $unit : null;
    }
}
