import { displayUnits } from '@/lib/measureUnits'
import { formatLabReferenceBound, singleBoundComparator } from '@/phr/labs/formatLabResult'
import type { PhrLabTrendPoint } from '@/phr/types'

const FLAG_CLASS: Record<string, string> = {
  H: 'text-orange-600 dark:text-orange-400',
  HH: 'text-red-600 dark:text-red-400 font-bold',
  L: 'text-blue-600 dark:text-blue-400',
  LL: 'text-red-600 dark:text-red-400 font-bold',
  A: 'text-orange-600 dark:text-orange-400',
  AA: 'text-red-600 dark:text-red-400 font-bold',
  C: 'text-red-600 dark:text-red-400 font-bold',
}

export function flagClass(flag: string | null | undefined): string {
  return flag ? (FLAG_CLASS[flag.toUpperCase()] ?? '') : ''
}

/** A test's unit as a person reads it: "10*3/uL" is 10³/µL. A ratio has none. */
export function trendUnit(unit: string | null): string {
  return displayUnits((unit ?? '').replace('10*3', '10³').replace('10*6', '10⁶')).replace('/uL', '/µL')
}

/** What the lab wrote, without the unit some sources write after the number: it is shown beside it. */
function sourceValue(point: PhrLabTrendPoint): string | null {
  const value = point.source_value?.trim() ?? ''
  const unit = point.source_unit?.trim() ?? ''
  if (unit === '' || !value.toLowerCase().endsWith(unit.toLowerCase())) return value || null
  const rest = value.slice(0, -unit.length)
  const number = rest.trimEnd()
  // A unit of "1" is not the last digit of "2.31": one that starts with a digit is a word of its own.
  if (/^\d/.test(unit) && number === rest) return value
  return /\d$/.test(number) ? number : value
}

/** What the lab wrote, in its own unit. */
export function sourceReading(point: PhrLabTrendPoint): string {
  return [sourceValue(point) ?? '—', displayUnits(point.source_unit)].filter(Boolean).join(' ')
}

/** A reading in its test's unit: as the lab wrote it where it needed no conversion. */
export function trendValue(point: PhrLabTrendPoint): string {
  const written = sourceValue(point)
  if (point.value === null) return written ?? '—'
  if (!point.converted && written) return written
  return `${point.comparator ?? ''}${point.value}`
}

/** What the lab reported, where that is not what is shown. */
export function reportedAs(point: PhrLabTrendPoint): string | null {
  return point.converted ? sourceReading(point) : null
}

/**
 * The range in the test's unit, or the lab's own words, with its unit where that is another one.
 * A single bound reads as it does on the result's own page: "<5" and "≤5" are two ranges.
 */
export function trendRange(point: PhrLabTrendPoint): string | null {
  const min = formatLabReferenceBound(point.range_min)
  const max = formatLabReferenceBound(point.range_max)
  if (min !== null && max !== null) return `${min}–${max}`
  if (max !== null) return `${singleBoundComparator('high', point.range_max_inclusive, point.source_range)}${max}`
  if (min !== null) return `${singleBoundComparator('low', point.range_min_inclusive, point.source_range)}${min}`
  if (!point.converted || !point.source_range || !point.source_unit || point.source_range.includes(point.source_unit)) return point.source_range
  return `${point.source_range} ${displayUnits(point.source_unit)}`
}
