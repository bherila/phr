import { Check, FlaskConical, type LucideIcon, Pencil, Pill, Plus, Ruler, Stethoscope, Target } from 'lucide-react'
import { type ReactElement, type ReactNode, useCallback, useEffect, useRef, useState } from 'react'

import { RowActionsMenu } from '@/components/record-list/RowActionsMenu'
import { StatusDot } from '@/components/record-list/StatusDot'
import { Button } from '@/components/ui/button'
import { Textarea } from '@/components/ui/textarea'
import { formatDate } from '@/lib/dateFormat'
import { ConfirmDeleteDialog } from '@/phr/clinical/ConfirmDeleteDialog'
import { ReviewDot } from '@/phr/clinical/ReviewDot'
import { labTrendUrl } from '@/phr/labs/labTests'
import { errorMessage, fetchPhrDetail } from '@/phr/shared'
import { pushPhrLocation } from '@/phr/shell/phrLocation'
import type { PhrDetailPageProps } from '@/phr/shell/phrPages'
import { PhrRecordNotFound } from '@/phr/shell/PhrRecordNotFound'
import { patientPageUrl } from '@/phr/shell/phrRoutes'

import { GoalChart } from './GoalChart'
import { GoalFormDialog } from './GoalFormDialog'
import { GoalPlan } from './GoalPlan'
import { aimText, calendarDay, canLog, deleteGoal, type GoalDetail as Goal, type GoalEvent, GoalResponseSchema, goalStanding, goalsUrl, goalUnit, meetsTarget, numberText, rangeText, readingText, readingValue, targetText, updateGoal } from './goals'
import { ReadingForm, type SavedReading } from './ReadingForm'
import { SavedNotice } from './SavedNotice'

const CARD = 'rounded-lg border border-border bg-card px-4 py-4 sm:px-6'

/** One goal: where it stands, its readings against the target, what happened along the way, the plan and the next visit's note. */
export function GoalDetail({ patientId, recordId }: PhrDetailPageProps): ReactElement {
  const [data, setData] = useState<{ goal: Goal, can_manage: boolean } | null>(null)
  const [notFound, setNotFound] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [actionError, setActionError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [form, setForm] = useState<'edit' | 'keep' | 'target' | null>(null)
  const [logging, setLogging] = useState(false)
  const [deleting, setDeleting] = useState(false)
  const [saved, setSaved] = useState<SavedReading | null>(null)
  const generation = useRef(0)

  const load = useCallback(async (): Promise<void> => {
    const mine = ++generation.current
    try {
      const result = await fetchPhrDetail(`${goalsUrl(patientId)}/${recordId}`, GoalResponseSchema)
      if (mine !== generation.current) return
      setNotFound(result.notFound)
      setData(result.data)
      setError(null)
    } catch (caught) {
      if (mine === generation.current) setError(errorMessage(caught))
    }
  }, [patientId, recordId])

  useEffect(() => {
    const requests = generation
    setData(null)
    setNotFound(false)
    setSaved(null)
    void load()
    return () => { requests.current++ }
  }, [load])

  if (notFound) return <PhrRecordNotFound />
  if (data === null) {
    return error
      ? <p role="alert" className="text-sm text-destructive">Could not load this goal: {error} <button type="button" className="font-medium text-primary hover:underline focus-visible:outline-2 focus-visible:outline-ring" onClick={() => void load()}>Try again</button></p>
      : <p className="text-sm text-muted-foreground">Loading goal…</p>
  }

  const { goal, can_manage: canManage } = data
  const { progress } = goal
  const standing = goalStanding(goal)

  /** Shows a goal as a write answered it; a load still on its way is older. */
  function show(changed: Goal): void {
    generation.current++
    setData({ goal: changed, can_manage: true })
  }

  async function change(payload: Record<string, unknown>): Promise<void> {
    setBusy(true)
    setActionError(null)
    try {
      show(await updateGoal(patientId, goal.id, payload))
    } catch (caught) {
      setActionError(errorMessage(caught))
    } finally {
      setBusy(false)
    }
  }

  async function remove(): Promise<void> {
    setBusy(true)
    setActionError(null)
    try {
      await deleteGoal(patientId, goal.id)
      pushPhrLocation(patientPageUrl(patientId, 'goals'))
    } catch (caught) {
      setActionError(errorMessage(caught))
      setBusy(false)
    }
  }

  const finish = (): void => void change({ status: 'finished', finished_on: calendarDay() })
  const active = goal.status === 'active'

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="min-w-0">
          <h1 className="text-2xl font-semibold wrap-anywhere text-foreground">{goal.name}</h1>
          <p className="mt-1 text-base text-foreground">{aimText(goal)}</p>
        </div>
        {canManage && (
          <div className="flex items-center gap-2">
            {goal.status !== 'finished' && <Button type="button" variant="outline" className="max-sm:h-11" onClick={() => setForm('edit')}><Pencil aria-hidden="true" />Edit goal</Button>}
            {active && <Button type="button" variant="outline" className="max-sm:h-11" disabled={busy} onClick={finish}><Check aria-hidden="true" />Finish goal</Button>}
            {!active && <Button type="button" variant="outline" className="max-sm:h-11" disabled={busy} onClick={() => void change({ status: 'active' })}>{goal.status === 'paused' ? 'Resume goal' : 'Reopen goal'}</Button>}
            <RowActionsMenu
              label={goal.name}
              disabled={busy}
              triggerClassName="max-sm:size-11"
              actions={[
                ...(active ? [{ label: 'Pause goal', onSelect: () => void change({ status: 'paused' }) }] : []),
                ...(goal.status === 'paused' ? [{ label: 'Finish goal', onSelect: finish }] : []),
                { label: 'Delete goal…', destructive: true, onSelect: () => { setActionError(null); setDeleting(true) } },
              ]}
            />
          </div>
        )}
      </div>

      {(actionError ?? error) !== null && !deleting && <p role="alert" className="text-sm text-destructive">{actionError ?? error}</p>}
      {saved && <SavedNotice key={saved.vitalId} patientId={patientId} saved={saved} goal={goal} onUndone={() => { setSaved(null); void load() }} onDone={() => setSaved(null)} />}

      <div className="flex flex-wrap items-start gap-4">
        <div className="min-w-0 flex-[5_1_440px] space-y-4 max-sm:basis-full">
          <section aria-label="Progress" className={`${CARD} space-y-4`}>
            <div className="flex flex-wrap items-baseline gap-x-5 gap-y-1">
              {progress.latest && (
                <p className="flex flex-wrap items-baseline gap-x-2 text-4xl [&>[role=img]]:self-center leading-tight font-semibold text-foreground">
                  {readingValue(progress.latest)} <span className="text-sm font-normal text-muted-foreground">{goalUnit(goal)} on {formatDate(progress.latest.at)}</span>
                  <ReviewDot status={progress.latest.review_status ?? undefined} />
                </p>
              )}
              <p className="text-sm font-medium text-foreground"><StatusDot tone={standing.tone} label={standing.label} /></p>
              {standing.detail && <p className="text-sm text-muted-foreground">{standing.detail}</p>}
            </div>
            <GoalChart goal={goal} readings={goal.readings} height={260} setOn={goal.set_on} interactive />
            <div className="flex flex-wrap items-center gap-4 text-sm">
              {goal.measure === 'lab' && goal.analyte
                ? <a className="font-medium text-primary hover:underline" href={labTrendUrl(patientId, goal.analyte)}>All {goal.name} results</a>
                : <a className="font-medium text-primary hover:underline" href={patientPageUrl(patientId, 'vitals')}>All vitals</a>}
              {canManage && canLog(goal) && !logging && <Button type="button" size="sm" variant="outline" className="max-sm:h-11" onClick={() => setLogging(true)}><Plus aria-hidden="true" />Add reading</Button>}
            </div>
            {logging && <ReadingForm patientId={patientId} goal={goal} onSaved={(reading) => { setLogging(false); setSaved(reading); void load() }} onCancel={() => setLogging(false)} />}
          </section>

          {canManage && progress.state === 'reached' && (
            <section aria-labelledby="goal-next" className={`${CARD} space-y-3`}>
              <h2 id="goal-next" className="text-base font-semibold text-foreground">You reached it. What next?</h2>
              <div className="grid gap-2 sm:grid-cols-3">
                <NextStep label="Keep it going" detail="Track whether you stay there" onClick={() => setForm('keep')} />
                <NextStep label="Set a new target" detail="Start again from here" onClick={() => setForm('target')} />
                <NextStep label="Finish this goal" detail="It moves to finished goals" disabled={busy} onClick={finish} />
              </div>
            </section>
          )}

          <section aria-labelledby="goal-events" className="overflow-hidden rounded-lg border border-border bg-card">
            <div className="px-4 py-3 sm:px-6">
              <h2 id="goal-events" className="text-base font-semibold text-foreground">Along the way</h2>
              <p className="text-sm text-muted-foreground">What else the record shows since the goal was set</p>
            </div>
            <ol>
              {goal.events.map((event, index) => <EventRow key={index} patientId={patientId} goal={goal} event={event} />)}
            </ol>
          </section>
        </div>

        <div className="min-w-0 flex-[2_1_280px] space-y-4 max-sm:basis-full">
          <GoalPlan patientId={patientId} goal={goal} canManage={canManage} onChanged={show} />
          <section aria-labelledby="goal-details" className={`${CARD} space-y-3 text-sm`}>
            <h2 id="goal-details" className="text-base font-semibold text-foreground">Details</h2>
            <dl>
              <Fact label="Set on">{formatDate(goal.set_on)}</Fact>
              <Fact label="Started at">{progress.baseline ? `${readingValue(progress.baseline)} on ${formatDate(progress.baseline.at)}` : 'No reading yet'}</Fact>
              <Fact label="Set with">{goal.clinician_name ?? 'My own goal'}</Fact>
              {goal.range && <Fact label="Range on last report">{rangeText(goal.range, goalUnit(goal)) ?? 'None printed'}</Fact>}
              {goal.status !== 'finished' && <Fact label="Recheck by">{progress.recheck_by ? formatDate(progress.recheck_by) : 'No reminder'}</Fact>}
              <Fact label="Target date">{goal.target_date ? formatDate(goal.target_date) : 'None'}</Fact>
              {goal.finished_on && <Fact label="Finished on">{formatDate(goal.finished_on)}</Fact>}
            </dl>
          </section>
          {(canManage || goal.visit_note) && <VisitNote key={goal.id} goal={goal} canManage={canManage} onSave={async (note) => show(await updateGoal(patientId, goal.id, { visit_note: note }))} />}
        </div>
      </div>

      {form === 'edit' && <GoalFormDialog patientId={patientId} goal={goal} onSaved={(changed) => { setForm(null); show(changed) }} onClose={() => setForm(null)} />}
      {(form === 'keep' || form === 'target') && (
        <GoalFormDialog patientId={patientId} replaces={goal} keepTarget={form === 'keep'} startWith={null} onSaved={(created) => { setForm(null); pushPhrLocation(patientPageUrl(patientId, 'goals', created.id)) }} onClose={() => setForm(null)} />
      )}
      <ConfirmDeleteDialog
        open={deleting}
        title="Delete this goal?"
        description={`${goal.name}, ${targetText(goal)}, with its plan and note. This can’t be undone. The readings stay in the record.`}
        busy={busy}
        error={actionError}
        onConfirm={() => void remove()}
        onCancel={() => { setDeleting(false); setActionError(null) }}
      />
    </div>
  )
}

function NextStep({ label, detail, disabled = false, onClick }: { label: string, detail: string, disabled?: boolean, onClick: () => void }): ReactElement {
  return (
    <button type="button" disabled={disabled} onClick={onClick} className="min-h-16 rounded-lg border border-border bg-card px-4 py-2 text-left text-sm transition-colors hover:bg-muted/50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-60">
      <span className="block font-semibold text-foreground">{label}</span>
      <span className="block text-muted-foreground">{detail}</span>
    </button>
  )
}

function Fact({ label, children }: { label: string, children: ReactNode }): ReactElement {
  return (
    <div className="flex justify-between gap-4 border-t border-border py-2">
      <dt className="text-muted-foreground">{label}</dt>
      <dd className="text-right font-medium wrap-anywhere text-foreground">{children}</dd>
    </div>
  )
}

/** "Down 20", against the reading the goal started from. */
function sinceStart(goal: Goal, value: number | null): string | null {
  // A limit ("<5") is not a number to count from.
  const start = goal.progress.baseline?.comparator == null ? goal.progress.baseline?.value ?? null : null
  if (value === null || start === null || goal.measure === 'blood_pressure' || value === start) return null
  return `${value < start ? 'Down' : 'Up'} ${numberText(Math.abs(value - start))}`
}

function EventRow({ patientId, goal, event }: { patientId: number, goal: Goal, event: GoalEvent }): ReactElement {
  const row = ((): { icon: LucideIcon, title: ReactNode, detail: string | null } => {
    switch (event.kind) {
      case 'set': return { icon: Target, title: event.reading ? `Goal set at ${readingText(goal, event.reading)}` : 'Goal set', detail: goal.clinician_name ? `With ${goal.clinician_name}` : null }
      case 'finished': return { icon: Check, title: 'Goal finished', detail: null }
      case 'medication': return { icon: Pill, title: <a className="text-foreground hover:underline" href={patientPageUrl(patientId, 'medications', event.id)}>Started {event.name}</a>, detail: null }
      case 'visit': return { icon: Stethoscope, title: <a className="text-foreground hover:underline" href={patientPageUrl(patientId, 'office-visits', event.id)}>{event.name}</a>, detail: goal.clinician_name ? `With ${goal.clinician_name}` : null }
      case 'reading': return {
        icon: event.reading.type === 'lab' ? FlaskConical : Ruler,
        title: readingText(goal, event.reading),
        detail: [event.reached ? 'Target reached' : event.met ?? meetsTarget(goal, event.reading) ? 'On target' : null, event.reading.comparator === null ? sinceStart(goal, event.reading.value) : null].filter(Boolean).join('. ') || null,
      }
    }
  })()
  const Icon = row.icon
  return (
    <li className="flex gap-4 border-t border-border px-4 py-3 text-sm sm:px-6">
      <span className="w-24 shrink-0 whitespace-nowrap text-muted-foreground">{formatDate(event.on)}</span>
      <Icon className="mt-0.5 size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
      <span className="min-w-0">
        <span className="block font-medium wrap-anywhere text-foreground">{row.title}</span>
        {row.detail && <span className="block text-muted-foreground">{row.detail}</span>}
      </span>
    </li>
  )
}

/** Questions for the next visit: free text, saved with the goal when asked to. */
function VisitNote({ goal, canManage, onSave }: { goal: Goal, canManage: boolean, onSave: (note: string | null) => Promise<void> }): ReactElement {
  const [text, setText] = useState(goal.visit_note ?? '')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const changed = text.trim() !== (goal.visit_note ?? '')

  async function save(): Promise<void> {
    setBusy(true)
    setError(null)
    try {
      await onSave(text.trim() || null)
      // What was typed while it was being saved stays, still to be saved.
      setText((current) => (current === text ? text.trim() : current))
    } catch (caught) {
      setError(errorMessage(caught))
    } finally {
      setBusy(false)
    }
  }

  return (
    <section aria-labelledby="goal-note" className={`${CARD} space-y-3 text-sm`}>
      <h2 id="goal-note" className="text-base font-semibold text-foreground">For my next visit</h2>
      {canManage ? (
        <>
          <Textarea aria-labelledby="goal-note" rows={3} maxLength={5000} placeholder="Questions to ask" value={text} onChange={(event) => setText(event.target.value)} />
          {error && <p role="alert" className="text-destructive">{error}</p>}
          {changed && <Button type="button" size="sm" className="max-sm:h-11" disabled={busy} onClick={() => void save()}>{busy ? 'Saving…' : 'Save note'}</Button>}
        </>
      ) : <p className="whitespace-pre-line text-foreground">{goal.visit_note}</p>}
    </section>
  )
}

export default GoalDetail
