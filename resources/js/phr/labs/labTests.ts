import { type LabStanding, pointStanding } from '@/phr/labs/labStanding'
import { trendUnit, trendValue } from '@/phr/labs/labTrendFormat'
import { phrViewUrl } from '@/phr/shell/phrRoutes'
import type { PhrLabTests, PhrLabTrendPoint } from '@/phr/types'

type LabTest = PhrLabTests['tests'][number] | PhrLabTests['unmatched'][number]
type RecentPoint = NonNullable<LabTest['recent']>[number]

/** One test, whichever labs ran it, by its latest result. */
export interface LatestLab {
  /** Opens its trend: the test's own key, or a result's id for a test PHR does not recognize. */
  trend: string
  name: string
  unit: string
  value: string
  latest: PhrLabTrendPoint
  count: number
  standing: LabStanding
  /** The newest measurements, oldest first, for a small trend. */
  recent: RecentPoint[]
  /** The measurement before the latest result, when that is itself a measurement. */
  previous: { value: number, at: string | null } | null
}

function latestLab(trend: string, { name, unit, count, latest, recent = [], previous = null }: LabTest): LatestLab {
  return {
    trend,
    name,
    unit: latest.value === null ? '' : trendUnit(unit),
    value: trendValue(latest),
    latest,
    count,
    standing: pointStanding(latest),
    recent,
    previous,
  }
}

/** Every test by its latest result: the tests PHR recognizes, in panel order, then the others. */
export function latestLabs(data: PhrLabTests): LatestLab[] {
  return [
    ...data.tests.map((test) => latestLab(test.key, test)),
    ...data.unmatched.map((test) => latestLab(String(test.latest.result_id), test)),
  ]
}

export function outOfRange(labs: LatestLab[]): LatestLab[] {
  return labs.filter((lab) => lab.standing.state === 'out')
}

export function labTrendUrl(patientId: number, trend: string): string {
  return phrViewUrl({ kind: 'patient', patientId, page: 'labs', detail: { module: 'lab-trend', id: trend } })
}

/** Newest first; undated last. */
export function byNewest(a: string | null, b: string | null): number {
  return (b ?? '').localeCompare(a ?? '')
}
