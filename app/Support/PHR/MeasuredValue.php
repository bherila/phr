<?php

namespace App\Support\PHR;

/**
 * A measurement's text apart from its unit. Some sources write the unit in the value as well
 * ("140 mmol/L" in mmol/L), and what they wrote is stored as it is, so whatever shows or exports
 * a value beside its unit reads the value through this. `valueWithoutUnit()` in
 * `resources/js/lib/measureUnits.ts` is the same rule for the browser.
 */
final class MeasuredValue
{
    public static function withoutUnit(?string $value, ?string $unit): ?string
    {
        $text = trim((string) $value);
        $unit = trim((string) $unit);
        if ($unit === '' || ! str_ends_with(mb_strtolower($text), mb_strtolower($unit))) {
            return $value;
        }

        $rest = mb_substr($text, 0, -mb_strlen($unit));
        $number = rtrim($rest);
        // A unit of "1" is not the last digit of "2.31": one that starts with a digit is a word of its own.
        if (preg_match('/^\d/', $unit) === 1 && $number === $rest) {
            return $value;
        }

        // Only a number's unit goes: "Trace mg/dL" keeps its words.
        return preg_match('/\d$/', $number) === 1 ? $number : $value;
    }
}
