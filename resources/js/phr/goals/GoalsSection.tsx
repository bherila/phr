import type { ReactElement } from 'react'

import { StatusDot } from '@/components/record-list/StatusDot'
import { Sparkline } from '@/phr/labs/LabGlance'
import { NumberCard } from '@/phr/labs/NumberCard'
import { patientPageUrl } from '@/phr/shell/phrRoutes'
import type { Section } from '@/phr/summary/useSection'

import { aimText, type Goal, GoalsResponseSchema, goalStanding, goalUnit, readingValue } from './goals'

const MAX_CARDS = 6

function GoalCard({ patientId, goal }: { patientId: number, goal: Goal }): ReactElement {
  const { latest } = goal.progress
  const standing = goalStanding(goal)
  // A limit ("<90") has no place on the line. A blood pressure's two targets make no single band.
  const band = goal.measure === 'blood_pressure' ? { min: null, max: null } : { min: goal.target_low, max: goal.target_high }
  return (
    <NumberCard
      href={patientPageUrl(patientId, 'goals', goal.id)}
      title={goal.name}
      value={latest ? readingValue(latest) : '—'}
      unit={latest ? goalUnit(goal) : null}
      date={latest?.at ?? null}
      reviewStatus={latest?.review_status ?? undefined}
      status={<StatusDot tone={standing.tone} label={standing.label} />}
      chart={<Sparkline points={goal.readings.filter((reading) => reading.comparator === null)} {...band} className="max-w-28 shrink" />}
      footer={aimText(goal)}
    />
  )
}

/** The Summary page's goals in progress. With none it takes no room: the sidebar has the page. */
export function GoalsSection({ patientId, goals }: { patientId: number, goals: Section<ReturnType<typeof GoalsResponseSchema.parse>> }): ReactElement | null {
  if (goals.state === 'loading') return null
  if (goals.state === 'failed') {
    return (
      <p role="alert" className="text-sm text-foreground">
        Could not load goals. <button type="button" className="font-medium text-primary hover:underline focus-visible:outline-2 focus-visible:outline-ring" onClick={goals.retry}>Try again</button>
      </p>
    )
  }
  const current = goals.data.goals.filter((goal) => goal.status !== 'finished')
  if (current.length === 0) return null
  return (
    <section aria-labelledby="summary-goals">
      <div className="mb-3 flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
        <h2 id="summary-goals" className="text-base font-semibold text-foreground">Goals</h2>
        <a href={patientPageUrl(patientId, 'goals')} className="text-sm font-medium text-primary hover:underline focus-visible:outline-2 focus-visible:outline-ring">All goals</a>
      </div>
      <ul className="grid gap-3 @[560px]:grid-cols-2 @[960px]:grid-cols-3">
        {current.slice(0, MAX_CARDS).map((goal) => <li key={goal.id} className="grid min-w-0"><GoalCard patientId={patientId} goal={goal} /></li>)}
      </ul>
    </section>
  )
}
