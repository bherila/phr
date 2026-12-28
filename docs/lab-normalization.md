# Lab normalization

Laboratories name and measure the same test differently: "Sodium" in mmol/L, "Na" in mEq/L,
"GLUCOSE, SERUM" in mmol/L. PHR recognizes the common blood tests, so their results share one
trend and one row of a panel. Nothing a source wrote is changed.

## How a result is recognized

`App\Support\PHR\Labs\LabAnalyteCatalog` holds the tests: for each, its LOINC codes, the names
labs print, the unit PHR compares it in, and the factors from the other units it is reported in.
`LabAnalyteMatcher` decides which one a result is:

1. **A LOINC code decides alone.** `phr_lab_results.loinc_code` holds the code a source stated or
   a person set. A code the catalog does not hold leaves the result unrecognized; its name is not
   then tried, since the source has said it is something else (a fingerstick glucose, say).
2. **Otherwise the whole name must be one a lab prints for the test**, ignoring case and
   punctuation, and the unit must be one the test is reported in. "Neutrophils" in % and in
   10\*3/uL are two tests, and with no unit it is neither.
3. **Nothing may name another specimen or another kind of test**: urine, CSF, a tolerance test,
   ionized calcium, or a time after a dose ("Glucose, 2 hour"). The panel's name counts, because
   a urinalysis prints a bare "Glucose".

An uncertain result is left unrecognized, never guessed: a wrong match would draw one line
through two different measurements. Unrecognized results are still trended with those of exactly
the same name, code and unit.

The match is computed on every read and not stored. There is nothing to backfill, a catalog
change applies to every result at once, and no record's version moves.

## Correcting it

- **In the browser**, an unrecognized test's trend page offers the tests it could be and sets the
  LOINC code on all of the results shown, or on none: if one has since become another test, was
  rejected or was deleted, the page says so and nothing is changed. A lab result's own panel
  shows its code, to change or clear.
- **Through the API or MCP**, set `loinc_code` with `lab_results.upsert` or `.update`. As with any
  agent write, the result goes back to review.

Changing a result's analyte clears its code, unless the same edit sets one. A code cleared on its
own stays cleared: importing the source again does not put it back.

## Where codes come from

| Source | LOINC code |
|---|---|
| C-CDA | the observation code or a translation in the LOINC code system |
| FHIR | a `code.coding` whose system is exactly `http://loinc.org` or `urn:oid:2.16.840.1.113883.6.1` |
| MyChart EHI export | none: Epic exports its own component id, kept as `analyte_code` |
| AI extraction, or an agent | only when the document prints one |

Importing a document again adds codes to results read before codes were kept, without reopening
their review, unless the code names another test than the result's own name does (an ordinary
glucose, on a result from a tolerance test). A FHIR result's
panel is now the name of the `DiagnosticReport` (or the grouping Observation) that lists it; a
result imported before that keeps the name it has, and so does one imported again from a bundle
that leaves the report out.

## Trends and panels

`App\Services\PHR\Labs\PhrLabTrends` serves the Labs page, the arrows in a lab panel, and
`lab_trends.list`, `lab_trends.get` and `lab_panels.get`.

- Rejected, retracted, deleted, canceled and entered-in-error results are left out. Results
  waiting for review are included and marked.
- A reading is dated by collection, or by result time where collection is unknown.
- "<5" is a limit, not a measurement: it is drawn as an open circle and never compared, and the
  result after it has no arrow, even where the limit's unit is unknown. A FHIR value's `comparator` is kept in the value's
  text, and an export states it again with the number and unit.
- A comma is read only where it groups thousands. "5,4" is listed as not a number, never as 54.
- A result with no unit, an unknown unit, words or no date is listed beside the chart with the
  reason. The one exception is a test known to have no unit, such as an INR.
- The same test, time and value from two sources is one reading that names both records. Values are
  compared before a conversion rounds them.
- A point says whether its range includes each bound, so "<5" and "<=5" are told apart; null means
  the source did not say.
- The browser's list of tests carries each test's newest comparable points and its range, which
  Labs and Summary draw. How a value stands against its range is decided by the interface shell's
  one rule (see [Labs](ui-shell.md#labs)).
- `limit` keeps the newest points and the newest of `not_comparable`, and a total counts each.
- A panel (CBC, BMP, CMP, lipids) is its tests, not its order: a CMP's sodium is in the BMP grid.
  Two different values at one time show the later record and say there is another.
- eGFR is one test whichever equation the lab used, and its trend says so.

## Adding a test

Add an entry to `LabAnalyteCatalog::ANALYTES` and each code's long common name to `LOINC_NAMES`.
Check every code against LOINC; never write one from memory. Unit keys are as `LabUnits::fold()`
writes them. `LabAnalyteMatcherTest` checks that each name reaches its test and that no code names
two.

This material contains content from LOINC (http://loinc.org). LOINC is copyright © Regenstrief
Institute, Inc. and the Logical Observation Identifiers Names and Codes (LOINC) Committee and is
available at no cost under the license at http://loinc.org/license. LOINC® is a registered United
States trademark of Regenstrief Institute, Inc.
