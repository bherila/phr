import { displayUnits } from '@/lib/measureUnits'
import { formatLabReferenceBound } from '@/phr/labs/formatLabResult'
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

/** A reading in its test's unit: as the lab wrote it where it needed no conversion. */
export function trendValue(point: PhrLabTrendPoint): string {
  if (point.value === null) return point.source_value ?? '—'
  if (!point.converted && point.source_value) return point.source_value
  return `${point.comparator ?? ''}${point.value}`
}

/** What the lab reported, where that is not what is shown. */
export function reportedAs(point: PhrLabTrendPoint): string | null {
  if (!point.converted) return null
  return [point.source_value, displayUnits(point.source_unit)].filter(Boolean).join(' ')
}

/** The range in the test's unit, or the lab's own words, with its unit where that is another one. */
export function trendRange(point: PhrLabTrendPoint): string | null {
  const min = formatLabReferenceBound(point.range_min)
  const max = formatLabReferenceBound(point.range_max)
  if (min !== null && max !== null) return `${min}–${max}`
  if (max !== null) return `up to ${max}`
  if (min !== null) return `from ${min}`
  if (!point.converted || !point.source_range || !point.source_unit || point.source_range.includes(point.source_unit)) return point.source_range
  return `${point.source_range} ${displayUnits(point.source_unit)}`
}
