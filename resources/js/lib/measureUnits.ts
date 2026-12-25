const MICROGRAM = 'µg'

/** ug, mcg or the Greek-mu spelling, after a number ("50 mcg", "1-2ug/mL"). */
const AFTER_A_NUMBER = /(?<=\d\s?)(?:mcg|ug|μg)(?![A-Za-z])/gi
/** The same as a whole unit, or the top of a ratio ("mcg", "ug/dL"). */
const AS_A_UNIT = /^\s*(?:mcg|ug|μg)\s*$|(?<![A-Za-z])(?:mcg|ug|μg)(?=\/)/gi

/**
 * Micrograms as this app writes them for a person to read, in any text that may hold a measure.
 * Display only: stored values, API responses and exports keep what they have, because `ug` is the
 * code C-CDA and FHIR exchange. A word that merely looks like it ("UG Medical") is left alone.
 */
export function displayUnits(text: string): string
export function displayUnits(text: string | null | undefined): string | null | undefined
export function displayUnits(text: string | null | undefined): string | null | undefined {
  if (!text) return text
  return text.replace(AFTER_A_NUMBER, MICROGRAM).replace(AS_A_UNIT, MICROGRAM)
}

/**
 * A measurement's text apart from its unit. Some sources write the unit in the value as well
 * ("140 mmol/L" in mmol/L); whatever shows a value beside its unit reads the value through this.
 * `App\Support\PHR\MeasuredValue` is the same rule on the server.
 */
export function valueWithoutUnit(value: string | null, unit: string | null | undefined): string | null {
  const text = value?.trim() ?? ''
  const word = unit?.trim() ?? ''
  if (word === '' || !text.toLowerCase().endsWith(word.toLowerCase())) return value
  const rest = text.slice(0, -word.length)
  const number = rest.trimEnd()
  // A unit of "1" is not the last digit of "2.31": one that starts with a digit is a word of its own.
  if (/^\d/.test(word) && number === rest) return value
  // Only a number's unit goes: "Trace mg/dL" keeps its words.
  return /\d$/.test(number) ? number : value
}
