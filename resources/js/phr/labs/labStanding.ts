import { valueWithoutUnit } from '@/lib/measureUnits'
import { formatLabReferenceBound } from '@/phr/labs/formatLabResult'
import type { PhrLabTrendPoint } from '@/phr/types'

/** What decides whether a result is out of range: the lab's own flag, or its stated range. */
export interface LabStandingFacts {
  flag: string | null | undefined
  value: number | null
  /** Set when `value` is a bound ("<5") and not a measurement. */
  comparator: string | null | undefined
  min: number | null
  max: number | null
  minInclusive: boolean | null | undefined
  maxInclusive: boolean | null | undefined
}

export interface LabStanding {
  /** `unknown` when the lab gave neither a flag nor a range the value can be read against. */
  state: 'in' | 'out' | 'unknown'
  critical: boolean
  /** "Above 5.6", "Low", "Abnormal", "In range"; empty when unknown. */
  label: string
}

type Side = 'above' | 'below' | null

const NORMAL_FLAGS = new Set(['N', 'NORMAL', 'WNL', 'WITHIN NORMAL LIMITS', 'IN RANGE', 'NONE', '(NONE)'])
const CRITICAL = /^(HH|LL|AA|C)$|CRITICAL|PANIC/
/** Bounds this far out stand for "no bound" in some exports (see formatLabReferenceBound). */
const NO_BOUND = new Set(['∞', '-∞'])

function flagSide(flag: string): Side {
  if (/^H{1,2}$|HIGH|ABOVE/.test(flag)) return 'above'
  if (/^L{1,2}$|LOW/.test(flag)) return 'below'
  return null
}

/** "<" or "≤": the value is an upper limit of what was measured. */
function isUpperLimit(comparator: string): boolean {
  return /^[<≤]/.test(comparator)
}

function includesItsBound(comparator: string): boolean {
  return /[=≤≥]/.test(comparator)
}

/** Which side of the stated range the value is on, or null when inside it or when that is not known. */
function rangeSide({ value, comparator, min, max, minInclusive, maxInclusive }: LabStandingFacts): Side {
  if (value === null) return null
  // "<5" is below a range that starts at 5; "≤5" is not, for it may be 5 itself, unless the
  // source said that 5 is out. Neither says anything about a range that starts at 2.
  if (comparator) {
    const mayEqual = includesItsBound(comparator)
    if (isUpperLimit(comparator)) return min !== null && (value < min || (value === min && (!mayEqual || minInclusive === false))) ? 'below' : null
    return max !== null && (value > max || (value === max && (!mayEqual || maxInclusive === false))) ? 'above' : null
  }
  // A value on the bound is out only where the source said that the bound itself is.
  if (max !== null && (value > max || (value === max && maxInclusive === false))) return 'above'
  if (min !== null && (value < min || (value === min && minInclusive === false))) return 'below'
  return null
}

/** Whether every value the result can stand for is inside the stated range, as "<5" is of "<10". */
function insideRange(facts: LabStandingFacts): boolean {
  const { value, comparator, min, max, minInclusive, maxInclusive } = facts
  if (value === null || rangeSide(facts) !== null) return false
  if (!comparator) return min !== null || max !== null
  // "≤10" may be 10 itself, which a range of "<10" leaves out.
  const mayEqual = includesItsBound(comparator)
  return isUpperLimit(comparator)
    ? min === null && max !== null && (value < max || (value === max && !(mayEqual && maxInclusive === false)))
    : max === null && min !== null && (value > min || (value === min && !(mayEqual && minInclusive === false)))
}

/**
 * Whether a result is out of range, and how to say so: the lab flagged it, or its value is
 * outside the range the lab printed beside it, whatever the flag says. "In range" over such a
 * value would be false, and would fold it out of sight.
 */
export function labStanding(facts: LabStandingFacts): LabStanding {
  const flag = facts.flag?.trim().toUpperCase() ?? ''
  const flagged = flag !== '' && !NORMAL_FLAGS.has(flag)
  const measured = rangeSide(facts)
  if (!flagged && measured === null) {
    return flag !== '' || insideRange(facts) ? { state: 'in', critical: false, label: 'In range' } : { state: 'unknown', critical: false, label: '' }
  }

  const side = flagged ? flagSide(flag) ?? measured : measured
  const critical = CRITICAL.test(flag)
  const bound = side === null || side !== measured ? null : formatLabReferenceBound(side === 'above' ? facts.max : facts.min)
  const words = bound !== null && !NO_BOUND.has(bound)
    ? `${side === 'above' ? 'Above' : 'Below'} ${bound}`
    : side === 'above' ? 'High' : side === 'below' ? 'Low' : /^(A|AA|ABNORMAL|C)$/.test(flag) ? 'Abnormal' : `Flagged ${facts.flag?.trim() ?? ''}`
  return { state: 'out', critical, label: critical ? `${words}, critical` : words }
}

export function pointStanding(point: PhrLabTrendPoint): LabStanding {
  return labStanding({
    flag: point.abnormal_flag,
    value: point.value,
    comparator: point.comparator,
    min: point.range_min,
    max: point.range_max,
    minInclusive: point.range_min_inclusive,
    maxInclusive: point.range_max_inclusive,
  })
}

/** A lab result as it is stored: its numbers are text, and its value may only be in words. */
export interface StoredLabResult {
  value: string | null
  value_numeric: string | null
  value_comparator?: string | null | undefined
  unit: string | null
  range_min: string | null
  range_max: string | null
  range_min_inclusive?: boolean | null | undefined
  range_max_inclusive?: boolean | null | undefined
  range_unit: string | null
  abnormal_flag: string | null
}

function decimal(value: string | null | undefined): number | null {
  const text = value?.trim() ?? ''
  const number = /^[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?$/i.test(text) ? Number(text) : NaN
  return Number.isFinite(number) ? number : null
}

const WRITTEN_BOUND = /^\s*([<>≤≥])\s*(=|or\s*=|or\s+equal\s+to)?\s*(?=[+-]?[\d.])(.*)$/
/** Commas that group thousands: "1,234". One anywhere else may be a decimal comma. */
const GROUPED = /^[+-]?[1-9]\d{0,2}(?:,\d{2,3})*,\d{3}(?:\.\d*)?$/

/**
 * The number of a stored result, with the inequality it was written with, if any: as the server
 * reads it for the trends (LabReading::number), so that both say the same of one result. "5,4"
 * stored as 54 was misread by an earlier import, and is no number here either.
 */
function storedNumber(result: StoredLabResult): { value: number | null, comparator: string | null } {
  const text = valueWithoutUnit(result.value, result.unit) ?? ''
  const bound = WRITTEN_BOUND.exec(text)
  const written = (bound ? bound[3] ?? '' : text).trim()
  const digits = written.replaceAll(',', '')
  const read = decimal(GROUPED.test(written) ? digits : written)
  const stored = decimal(result.value_numeric)
  const misread = read === null && stored !== null && written.includes(',') && decimal(digits) === stored
  const value = misread ? null : stored ?? read
  if (value === null) return { value, comparator: null }
  const symbol = bound?.[1]?.replace('≤', '<=').replace('≥', '>=') ?? null
  return { value, comparator: result.value_comparator || (symbol?.length === 1 && bound?.[2] ? `${symbol}=` : symbol) }
}

export function resultStanding(result: StoredLabResult): LabStanding {
  // A range in another unit than the value's cannot be compared with it here.
  const comparable = !result.range_unit || !result.unit || result.range_unit.trim().toLowerCase() === result.unit.trim().toLowerCase()
  return labStanding({
    flag: result.abnormal_flag,
    ...storedNumber(result),
    min: comparable ? decimal(result.range_min) : null,
    max: comparable ? decimal(result.range_max) : null,
    minInclusive: result.range_min_inclusive,
    maxInclusive: result.range_max_inclusive,
  })
}

function rounded(value: number): string {
  return String(Number(value.toPrecision(6)))
}

/** How a measurement moved from the one before it: "Up from 5.7". */
export function changeFrom(current: number, before: number): string {
  const words = current > before ? 'Up from' : current < before ? 'Down from' : 'Same as'
  return `${words} ${rounded(before)}`
}
