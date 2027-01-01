import { Bell, Plus } from 'lucide-react'
import { type ReactElement, useCallback, useEffect, useRef, useState } from 'react'

import { LoadingMessage, SkeletonBlock } from '@/components/record-list/Skeleton'
import { StatusDot } from '@/components/record-list/StatusDot'
import { Button } from '@/components/ui/button'
import { fetchWrapper } from '@/fetchWrapper'
import { formatDate } from '@/lib/dateFormat'
import { ReviewDot } from '@/phr/clinical/ReviewDot'
import { errorMessage } from '@/phr/shared'
import { pushPhrLocation } from '@/phr/shell/phrLocation'
import type { PhrListPageProps } from '@/phr/shell/phrPages'
import { patientPageUrl } from '@/phr/shell/phrRoutes'

import { AddReadingDialog } from './AddReadingDialog'
import { GoalChart } from './GoalChart'
import { choiceKey, GoalFormDialog, offeredChoices } from './GoalFormDialog'
import { aimText, canLog, endedText, getGoalChoices, type Goal, type GoalChoices, GoalsResponseSchema, goalStanding, goalsUrl, goalUnit, readingText, readingValue, setByText, targetText } from './goals'
import { ReadingForm, type SavedReading } from './ReadingForm'
import { SavedNotice } from './SavedNotice'

/** Every goal: those in progress as cards with their number, chart and standing, then the finished ones. */
export function GoalsPage({ patientId }: PhrListPageProps): ReactElement {
  const [data, setData] = useState<{ goals: Goal[], can_manage: boolean } | null>(null)
  const [error, setError] = useState<string | null>(null)
  /** The new goal's form: null while closed, else what it starts with chosen. */
  const [adding, setAdding] = useState<{ startWith: string | null } | null>(null)
  const [logging, setLogging] = useState<number | null>(null)
  const [phoneLogging, setPhoneLogging] = useState(false)
  const [saved, setSaved] = useState<SavedReading | null>(null)
  const generation = useRef(0)

  const load = useCallback(async (): Promise<void> => {
    const mine = ++generation.current
    try {
      const loaded = GoalsResponseSchema.parse(await fetchWrapper.get(goalsUrl(patientId)))
      if (mine !== generation.current) return
      setData(loaded)
      setError(null)
    } catch (caught) {
      if (mine === generation.current) setError(errorMessage(caught))
    }
  }, [patientId])

  useEffect(() => {
    const requests = generation
    setData(null)
    setSaved(null)
    void load()
    return () => { requests.current++ }
  }, [load])

  function logged(reading: SavedReading): void {
    setLogging(null)
    setPhoneLogging(false)
    setSaved(reading)
    void load()
  }

  const canManage = data?.can_manage ?? false
  const current = data?.goals.filter((goal) => goal.status !== 'finished') ?? []
  const finished = data?.goals.filter((goal) => goal.status === 'finished') ?? []
  const loggable = canManage ? current.filter(canLog) : []
  const onTarget = current.filter((goal) => ['on_target', 'reached'].includes(goal.progress.state)).length

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="text-2xl font-semibold text-foreground">Goals</h1>
          {data !== null && (
            <p className="mt-1 max-w-prose text-sm text-muted-foreground">
              {current.length > 0
                ? `${current.length} ${current.length === 1 ? 'goal' : 'goals'}, ${onTarget} on target. New lab results and readings count toward them.`
                : canManage ? 'Pick a number to work on and the target you want. Results you import and readings you add count toward it.' : 'No goals are set.'}
            </p>
          )}
        </div>
        {canManage && current.length > 0 && <Button type="button" className="max-sm:h-11" onClick={() => setAdding({ startWith: null })}><Plus aria-hidden="true" />Add goal</Button>}
      </div>

      {error && (
        <p role="alert" className="text-sm text-destructive">
          Could not load goals: {error} <button type="button" className="font-medium text-primary hover:underline focus-visible:outline-2 focus-visible:outline-ring" onClick={() => void load()}>Try again</button>
        </p>
      )}
      {data === null && error === null && <CardsLoading label="Loading goals" />}

      {saved && <SavedNotice key={saved.vitalId} patientId={patientId} saved={saved} goal={current.find((goal) => goal.id === saved.goalId)} onUndone={() => { setSaved(null); void load() }} onDone={() => setSaved(null)} />}

      {data !== null && current.length === 0 && canManage && <FirstGoal patientId={patientId} onStart={(startWith) => setAdding({ startWith })} />}

      {current.length > 0 && (
        <ul className="space-y-4">
          {current.map((goal) => (
            <li key={goal.id}>
              <GoalCard patientId={patientId} goal={goal} canManage={canManage} logging={logging === goal.id} onLog={(open) => setLogging(open ? goal.id : null)} onLogged={logged} />
            </li>
          ))}
        </ul>
      )}

      {finished.length > 0 && <FinishedGoals patientId={patientId} goals={finished} />}

      {loggable.length > 0 && (
        <div className="sticky bottom-0 -mx-4 border-t border-border bg-card px-4 py-3 sm:hidden">
          <Button type="button" className="h-13 w-full text-base" onClick={() => setPhoneLogging(true)}><Plus aria-hidden="true" />Add reading</Button>
        </div>
      )}
      {phoneLogging && <AddReadingDialog patientId={patientId} goals={loggable} onSaved={logged} onClose={() => setPhoneLogging(false)} />}
      {adding && <GoalFormDialog patientId={patientId} startWith={adding.startWith} onSaved={(goal) => pushPhrLocation(patientPageUrl(patientId, 'goals', goal.id))} onClose={() => setAdding(null)} />}
    </div>
  )
}

function CardsLoading({ label }: { label: string }): ReactElement {
  return (
    <div className="space-y-4">
      <LoadingMessage>{label}</LoadingMessage>
      <SkeletonBlock className="h-36 w-full" />
      <SkeletonBlock className="h-36 w-full" />
    </div>
  )
}

function GoalCard({ patientId, goal, canManage, logging, onLog, onLogged }: { patientId: number, goal: Goal, canManage: boolean, logging: boolean, onLog: (open: boolean) => void, onLogged: (saved: SavedReading) => void }): ReactElement {
  const { progress } = goal
  const standing = goalStanding(goal)
  const value = progress.latest && (
    <p className="flex flex-wrap items-baseline gap-x-2 text-3xl [&>[role=img]]:self-center leading-tight font-semibold text-foreground">
      {readingValue(progress.latest)} <span className="text-sm font-normal text-muted-foreground">{goalUnit(goal)}</span>
      <ReviewDot status={progress.latest.review_status ?? undefined} />
    </p>
  )
  return (
    <article aria-label={goal.name} className="flex flex-wrap items-center gap-x-6 gap-y-3 rounded-lg border border-border bg-card px-4 py-4 sm:px-6 sm:py-5">
      <div className="min-w-0 flex-[1_1_120px] space-y-1 sm:basis-[180px]">
        <h2 className="text-lg font-semibold wrap-anywhere text-foreground"><a className="text-foreground hover:underline focus-visible:outline-2 focus-visible:outline-ring" href={patientPageUrl(patientId, 'goals', goal.id)}>{goal.name}</a></h2>
        <p className="text-sm text-foreground">{aimText(goal)}</p>
        <p className="text-xs text-muted-foreground max-sm:hidden">{setByText(goal)}</p>
      </div>
      {/* A phone has the number beside the name, the chart under both. */}
      {value && <div className="self-start sm:hidden">{value}</div>}
      <GoalChart goal={goal} readings={goal.readings} height={120} className="flex-[2_1_260px] max-sm:basis-full" />
      <div className="flex-[0_1_220px] max-sm:basis-full space-y-1 text-sm">
        {value && <div className="max-sm:hidden">{value}</div>}
        <p className="font-medium text-foreground"><StatusDot tone={standing.tone} label={standing.label} /></p>
        {standing.detail && <p className="text-muted-foreground">{standing.detail}</p>}
        {progress.recheck_by && goal.measure === 'lab' && <p className="flex items-center gap-1.5 text-muted-foreground"><Bell className="size-3.5" aria-hidden="true" />Recheck by {formatDate(progress.recheck_by)}</p>}
        {canManage && canLog(goal) && !logging && (
          <Button type="button" size="sm" variant="outline" className="mt-2 max-sm:hidden" aria-label={`Add a ${goal.name} reading`} onClick={() => onLog(true)}><Plus aria-hidden="true" />Add reading</Button>
        )}
        {logging && <div className="pt-2"><ReadingForm patientId={patientId} goal={goal} onSaved={onLogged} onCancel={() => onLog(false)} /></div>}
      </div>
    </article>
  )
}

/** With no goal yet: what the record already measures, each a place to start. */
function FirstGoal({ patientId, onStart }: { patientId: number, onStart: (startWith: string | null) => void }): ReactElement {
  const [choices, setChoices] = useState<GoalChoices | null>(null)
  const [error, setError] = useState<string | null>(null)
  useEffect(() => {
    let current = true
    getGoalChoices(patientId).then(
      (loaded) => { if (current) setChoices(loaded) },
      (caught) => { if (current) setError(errorMessage(caught)) },
    )
    return () => { current = false }
  }, [patientId])

  const measured = (choices === null ? [] : offeredChoices(choices)).filter((choice) => choice.latest !== null).slice(0, 8)
  return (
    <div className="max-w-3xl space-y-4">
      {error && <p role="alert" className="text-sm text-destructive">Could not read what the record measures: {error}</p>}
      {choices === null && error === null && <CardsLoading label="Looking at what the record measures" />}
      {measured.length > 0 && (
        <section aria-labelledby="goals-measured" className="overflow-hidden rounded-lg border border-border bg-card">
          <h2 id="goals-measured" className="px-4 py-3 text-base font-semibold text-foreground sm:px-6">Already in your record</h2>
          <ul>
            {measured.map((choice) => (
              <li key={choiceKey(choice)} className="flex min-h-16 items-center justify-between gap-4 border-t border-border px-4 py-2 sm:px-6">
                <div className="min-w-0">
                  <p className="text-sm font-semibold wrap-anywhere text-foreground">{choice.name}</p>
                  <p className="text-sm text-muted-foreground">
                    {choice.latest && `${readingText(choice, choice.latest)} on ${formatDate(choice.latest.at)}, `}
                    {choice.count} {choice.measure === 'lab' ? (choice.count === 1 ? 'result' : 'results') : choice.count === 1 ? 'reading' : 'readings'}
                  </p>
                </div>
                <Button type="button" size="sm" variant="outline" className="max-sm:h-11" aria-label={`Set a goal for ${choice.name}`} onClick={() => onStart(choiceKey(choice))}>Set a goal</Button>
              </li>
            ))}
          </ul>
        </section>
      )}
      <Button type="button" variant={measured.length > 0 ? 'outline' : 'default'} className="max-sm:h-11" onClick={() => onStart(null)}><Plus aria-hidden="true" />{measured.length > 0 ? 'Something else' : 'Add goal'}</Button>
    </div>
  )
}

function FinishedGoals({ patientId, goals }: { patientId: number, goals: Goal[] }): ReactElement {
  return (
    <section aria-labelledby="goals-finished" className="overflow-hidden rounded-lg border border-border bg-card">
      <h2 id="goals-finished" className="px-4 py-3 text-base font-semibold text-foreground sm:px-6">Finished goals</h2>
      <ul>
        {goals.map((goal) => (
          <li key={goal.id} className="flex flex-wrap items-center justify-between gap-x-6 gap-y-1 border-t border-border px-4 py-3 text-sm sm:px-6">
            <a href={patientPageUrl(patientId, 'goals', goal.id)} className="flex-[1_1_200px] font-medium wrap-anywhere text-foreground hover:underline focus-visible:outline-2 focus-visible:outline-ring">{goal.name}, {targetText(goal)}</a>
            <span className="flex-[1_1_200px]"><StatusDot tone={goalStanding(goal).tone} label={endedText(goal)} /></span>
            <span className="text-muted-foreground">{formatDate(goal.set_on)} to {formatDate(goal.finished_on)}</span>
          </li>
        ))}
      </ul>
    </section>
  )
}

export default GoalsPage
