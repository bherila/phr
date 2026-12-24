<?php

namespace App\Support\PHR\Labs;

/**
 * One spelling for each lab unit, so "x10E3/uL", "10*3/uL", "K/uL" and "Thousand/uL" are
 * the same unit. Only spellings: converting between units needs the analyte (a mole of
 * glucose is not a mole of cholesterol), so the factors are in {@see LabAnalyteCatalog}.
 *
 * Case is folded except where it carries the meaning: nothing here reads "M" as milli.
 */
final class LabUnits
{
    /** A result with no unit at all. */
    public const string NONE = '';

    private const array SPELLINGS = [
        'percent' => '%',
        'pct' => '%',
        'iu/l' => 'u/l',
        'units/l' => 'u/l',
        'unit/l' => 'u/l',
        'mu/l' => 'miu/l',
        'uu/ml' => 'uiu/ml',
        'mil/ul' => '10*6/ul',
        'mill/ul' => '10*6/ul',
        'million/ul' => '10*6/ul',
        'millions/ul' => '10*6/ul',
        'm/ul' => '10*6/ul',
        '10*12/l' => '10*6/ul',
        't/l' => '10*6/ul',
        'k/ul' => '10*3/ul',
        'th/ul' => '10*3/ul',
        'thou/ul' => '10*3/ul',
        'thousand/ul' => '10*3/ul',
        'thousands/ul' => '10*3/ul',
        '10*9/l' => '10*3/ul',
        'bil/l' => '10*3/ul',
        '/ul' => 'cells/ul',
        '10*6/l' => 'cells/ul',
        '#/ul' => 'cells/ul',
        'cell/ul' => 'cells/ul',
        'gm/dl' => 'g/dl',
        'gram/dl' => 'g/dl',
        'grams/dl' => 'g/dl',
        'gm/l' => 'g/l',
        'mm/h' => 'mm/hr',
        'mm/hour' => 'mm/hr',
        'mm/1h' => 'mm/hr',
        'sec' => 's',
        'secs' => 's',
        'second' => 's',
        'seconds' => 's',
        'ratio' => self::NONE,
        'calc' => self::NONE,
        'index' => self::NONE,
    ];

    public static function fold(?string $unit): string
    {
        if ($unit === null) {
            return self::NONE;
        }
        $folded = mb_strtolower(trim($unit));
        $folded = strtr($folded, ['µ' => 'u', 'μ' => 'u', '³' => '3', '⁶' => '6', '⁹' => '9', '²' => '2', '×' => 'x', '^' => '*', '[' => '', ']' => '']);
        $folded = (string) preg_replace('/\s+/', '', $folded);
        // Quest prints how a value was obtained in its unit column: "mg/dL (calc)".
        $folded = (string) preg_replace('/(?<=.)\(calc\)$/', '', $folded);
        // A UCUM annotation says what is counted, not the unit; an area's is the eGFR's.
        $folded = (string) preg_replace('/\{(?!1\.73)[^}]*\}/', '', $folded);
        $folded = trim($folded, '()');
        // Cubic millimetres and "mcL" are microlitres; "mcg" and "mcmol" are ug and umol.
        $folded = (string) preg_replace(['/mcl$/', '#/(?:mm3|cumm|cmm)$#', '/^mc(?=g|mol|iu)/'], ['ul', '/ul', 'u'], $folded);
        // x10E3/uL, 10^3/uL, x10(3)/uL, 10*3/uL, and "103/uL", which lost its superscript.
        $folded = (string) preg_replace('#^x?10(?:[*e]|\*\*)?\(?0?(3|6|9|12)\)?/(ul|l)$#', '10*$1/$2', $folded);
        // Milli- or microlitres of filtrate per minute, corrected to 1.73 m2 of surface.
        if (preg_match('#^ml/min/.*1[.,]73#', $folded) === 1) {
            return 'ml/min/1.73m2';
        }

        return self::SPELLINGS[$folded] ?? $folded;
    }
}
