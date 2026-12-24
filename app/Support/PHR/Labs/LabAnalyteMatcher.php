<?php

namespace App\Support\PHR\Labs;

/**
 * Which catalog test a lab result is, decided on every read from what the result says and never
 * stored: a better catalog applies to every result at once, and no record is changed by it.
 *
 * A LOINC code decides alone. One the catalog does not hold means the source named a test PHR
 * does not know (a fingerstick glucose, say), so its name is not then tried.
 *
 * Without a code, the name must be one a lab prints for the test, whole, not merely contain it;
 * the unit must be one the test is reported in; and nothing may say the specimen is other than
 * blood. A name two tests share is settled by the unit, and with no unit it is not guessed. A
 * result this leaves unmatched is only ungrouped; a wrong match would draw one line through two
 * different measurements.
 */
final class LabAnalyteMatcher
{
    public const string BY_LOINC = 'loinc';

    public const string BY_NAME = 'name';

    /**
     * Words in a result's or its panel's name that say it is not the ordinary blood test of the
     * same name: another specimen, a timed or fractionated test, or a urine panel that prints a
     * bare "Creatinine" or "Glucose". Read from folded names, so "U/A" is "u a" and a closing
     * ", U" is a last word "u".
     */
    private const string ANOTHER_TEST = '/\b(?:urine|urinary|urinalysis|ua|u a|ur|u(?= \||$)|uacr|upcr|uds|upep|spep|microalbumin|microalb|albumin creatinine|albumin creat|prot(?:ein)? creat(?:inine|u)?|creatu|creatinine clearance|csf|cerebrospinal|spinal|fluid|pleural|peritoneal|dialysate|ascites|synovial|stool|fecal|faecal|semen|saliva|sweat|24 ?h(?:r|rs|our|ours)?|drug|electro(?:phoresis)?|tolerance|tol test|post ?prandial|pp|gtt|ogtt|gestational|ionized|ionised|blood gas(?:es)?|abg|vbg|poc|point of care|fingerstick|meter|cord)\b/';

    /**
     * A time after a dose or a meal ("Glucose, 2 hour"): the sample is one of a timed test.
     */
    private const string TIMED = '/\b(?:\d{1,3}|half|one|two|three|four|five|six) ?(?:h|hr|hrs|hour|hours|min|mins|minute|minutes)\b/';

    /**
     * How long the person fasted, in a name that speaks of fasting: eight hours or more, which no
     * sample after a dose waits. "Glucose, Fasting & 2 Hour" is still a timed test.
     */
    private const string FASTED = '/\b(?:[89]|[12]\d) ?(?:h|hr|hrs|hour|hours)\b/';

    /** A sedimentation rate is read at one hour, so an hour in its name says nothing more. */
    private const string SEDIMENTATION = '/\b(?:esr|sed rate|sedimentation|westergren)\b/';

    /** Said of the blood test itself, and so no part of its name. */
    private const string SPECIMEN = '/ (?:serum|plasma|blood|serum plasma|serum or plasma|s|p)$/';

    /** @var array<string, string>|null */
    private static ?array $byLoinc = null;

    /** @var array<string, list<string>>|null */
    private static ?array $byName = null;

    /** @return array{analyte: string, by: self::BY_*}|null */
    public static function match(?string $loinc, ?string $analyte, ?string $testName, ?string $unit): ?array
    {
        self::index();
        $loinc = trim((string) $loinc);
        if ($loinc !== '') {
            return isset(self::$byLoinc[$loinc]) ? ['analyte' => self::$byLoinc[$loinc], 'by' => self::BY_LOINC] : null;
        }

        $name = self::fold($analyte);
        if ($name === '' || self::isAnotherTest($analyte, $testName)) {
            return null;
        }
        $candidates = self::$byName[$name] ?? self::$byName[(string) preg_replace(self::SPECIMEN, '', $name)] ?? [];
        $folded = LabUnits::fold($unit);
        if ($folded !== LabUnits::NONE) {
            $candidates = array_values(array_filter($candidates, static fn (string $key): bool => isset(LabAnalyteCatalog::ANALYTES[$key]['units'][$folded])));
        }

        return count($candidates) === 1 ? ['analyte' => $candidates[0], 'by' => self::BY_NAME] : null;
    }

    public static function isAnotherTest(?string $analyte, ?string $testName): bool
    {
        $names = self::fold($analyte).' | '.self::fold($testName);
        $timed = preg_match('/\bfast/', $names) === 1 ? (string) preg_replace(self::FASTED, '', $names) : $names;

        return preg_match(self::ANOTHER_TEST, $names) === 1
            || (preg_match(self::TIMED, $timed) === 1 && preg_match(self::SEDIMENTATION, $names) !== 1);
    }

    /**
     * Whether a LOINC code would make a result another test than its own name does. A name that
     * says it is not the ordinary blood test (a tolerance test, urine) disagrees with every code
     * the catalog holds; one the catalog merely does not know says nothing to disagree with.
     */
    public static function codeContradictsName(string $loinc, ?string $analyte, ?string $testName, ?string $unit): bool
    {
        $coded = self::match($loinc, $analyte, $testName, $unit)['analyte'] ?? null;
        if (self::isAnotherTest($analyte, $testName)) {
            return $coded !== null;
        }
        $named = self::match(null, $analyte, $testName, $unit);

        return $named !== null && $named['analyte'] !== $coded;
    }

    /** Lower case, with "%" as a word and every other mark a space, so spellings compare equal. */
    public static function fold(?string $name): string
    {
        $folded = str_replace('%', ' percent ', mb_strtolower((string) $name));

        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $folded));
    }

    private static function index(): void
    {
        if (self::$byLoinc !== null) {
            return;
        }
        $byLoinc = [];
        $byName = [];
        foreach (LabAnalyteCatalog::ANALYTES as $key => $entry) {
            $names = $entry['aliases'];
            foreach ($entry['loinc'] as $code) {
                $byLoinc[$code] = $key;
                $names[] = LabAnalyteCatalog::LOINC_NAMES[$code];
            }
            foreach ($names as $name) {
                $byName[self::fold($name)][$key] = $key;
            }
        }
        self::$byLoinc = $byLoinc;
        self::$byName = array_map(array_values(...), $byName);
    }
}
