import { type FormEvent, type ReactElement, useCallback, useEffect, useState } from 'react'

import { RowActionsMenu } from '@/components/record-list/RowActionsMenu'
import { LoadingMessage, SkeletonBlock } from '@/components/record-list/Skeleton'
import { StatusDot, type StatusTone } from '@/components/record-list/StatusDot'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { formatDate } from '@/lib/dateFormat'
import { targetText } from '@/phr/goals/goals'
import { errorMessage } from '@/phr/shared'
import { patientPageUrl } from '@/phr/shell/phrRoutes'

import {
  addDays,
  dismissReminder,
  dueWhen,
  getReminders,
  type Reminder,
  type RemindersResponse,
  restoreReminder,
  snoozeReminder,
} from './reminders'

/** The furthest ahead a snooze may run, as the server allows. */
const MAX_SNOOZE_DAYS = 366

const STATUS_TONE: Record<Reminder['status'], StatusTone> = {
  upcoming: 'neutral',
  due: 'warning',
  overdue: 'danger',
}

function details(reminder: Reminder): string {
  const parts = reminder.kind === 'recheck'
    ? [`For your goal, ${targetText(reminder.goal)}`]
    : [
        `Filled ${formatDate(reminder.fill.filled_on)}`,
        `${reminder.fill.days_supply} days' supply`,
        ...(reminder.fill.pharmacy_name ? [reminder.fill.pharmacy_name] : []),
      ]
  if (reminder.state === 'snoozed' && reminder.snoozed_until) parts.push(`Snoozed until ${formatDate(reminder.snoozed_until)}`)
  if (reminder.state === 'dismissed') parts.push('Dismissed')
  return parts.join(' · ')
}

function dueLabel(reminder: Reminder): string {
  const lead = reminder.kind === 'recheck' ? 'By' : reminder.status === 'overdue' ? 'Ran out' : 'Due'
  return `${lead} ${formatDate(reminder.due_on)} (${dueWhen(reminder)})`
}

function reminderUrl(patientId: number, reminder: Reminder): string {
  return reminder.kind === 'recheck' ? patientPageUrl(patientId, 'goals', reminder.goal.id) : patientPageUrl(patientId, 'medication-fills', reminder.fill.id)
}

interface UpcomingPanelProps {
  patientId: number
  /** How many records wait in Review; null until that is known. */
  pendingReview?: number | null
}

/**
 * The Summary page's to-do list: records waiting for review, then refills coming due and goals to
 * measure again, computed from the record. A person who can edit the patient snoozes one until a
 * date or dismisses it, and can show it again; neither changes the fill, the medication or the goal.
 */
export function UpcomingPanel({ patientId, pendingReview = null }: UpcomingPanelProps): ReactElement {
  const [data, setData] = useState<RemindersResponse | null>(null)
  const [showHidden, setShowHidden] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [busyKey, setBusyKey] = useState<string | null>(null)
  const [snoozing, setSnoozing] = useState<Reminder | null>(null)
  const [until, setUntil] = useState('')

  const load = useCallback(async () => {
    try {
      setData(await getReminders(patientId, showHidden))
      setError(null)
    } catch (caught) {
      setError(errorMessage(caught))
    }
  }, [patientId, showHidden])

  useEffect(() => {
    void load()
  }, [load])

  async function act(reminder: Reminder, action: () => Promise<Reminder>): Promise<void> {
    setBusyKey(reminder.key)
    setError(null)
    try {
      await action()
      await load()
    } catch (caught) {
      setError(errorMessage(caught))
    } finally {
      setBusyKey(null)
    }
  }

  function openSnooze(reminder: Reminder, asOf: string): void {
    setUntil(addDays(asOf, 7))
    setSnoozing(reminder)
  }

  async function submitSnooze(event: FormEvent<HTMLFormElement>): Promise<void> {
    event.preventDefault()
    const reminder = snoozing
    if (reminder === null || until === '') return
    setSnoozing(null)
    await act(reminder, () => snoozeReminder(patientId, reminder.key, until))
  }

  const asOf = data?.as_of ?? ''
  const reminders = data?.reminders ?? []
  const review = pendingReview ?? 0
  // Until the review count is known, all that can be said is that nothing else is.
  const nothing = pendingReview === null ? 'No refills or rechecks coming up.' : 'Nothing coming up.'

  return (
    <section aria-labelledby="phr-upcoming-heading" aria-busy={data === null && error === null} className="rounded-lg border border-border bg-card">
      <div className="flex min-h-12 flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-2">
        <h2 id="phr-upcoming-heading" className="text-base font-semibold text-card-foreground">To do</h2>
        {data !== null && (data.hidden_count > 0 || showHidden) && (
          <Button type="button" size="sm" variant="ghost" onClick={() => setShowHidden((current) => !current)}>
            {showHidden ? 'Hide snoozed and dismissed' : `Show ${data.hidden_count} snoozed or dismissed`}
          </Button>
        )}
      </div>

      {error && <p role="alert" className="px-4 pt-3 text-sm text-destructive">{data === null ? `What is due could not be loaded: ${error}` : error}</p>}

      {data === null && error === null && (
        <div className="px-4 py-3 text-sm">
          <LoadingMessage>Loading what is due</LoadingMessage>
          <SkeletonBlock className="w-1/2" />
        </div>
      )}
      {data !== null && review === 0 && reminders.length === 0 && (
        <p className="px-4 py-3 text-sm text-muted-foreground">
          {nothing} A refill shows here {data.refill_lead_days} days before a fill&apos;s supply runs out.
        </p>
      )}
      {(review > 0 || reminders.length > 0) && (
        <ul className="divide-y divide-border">
          {review > 0 && (
            <li className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm">
              <div className="min-w-0 flex-[1_1_240px]">
                <p className="font-medium text-foreground">{review === 1 ? '1 record is' : `${review} records are`} waiting for review</p>
                <p className="mt-0.5 text-xs text-muted-foreground">Check them, then approve what belongs in the record.</p>
              </div>
              <Button size="sm" className="max-sm:h-11" asChild><a href={patientPageUrl(patientId, 'review')}>Review</a></Button>
            </li>
          )}
          {reminders.map((reminder) => (
            <li key={reminder.key} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm">
              <div className="min-w-0 flex-[1_1_240px]">
                <div className="flex flex-wrap items-center gap-x-2">
                  <a href={reminderUrl(patientId, reminder)} className="font-medium text-foreground hover:underline">
                    {reminder.title}
                  </a>
                  <StatusDot
                    // Measuring again is the person's own plan: late is not a warning.
                    tone={reminder.kind === 'recheck' ? 'neutral' : STATUS_TONE[reminder.status]}
                    label={dueLabel(reminder)}
                  />
                </div>
                <p className="mt-0.5 text-xs text-muted-foreground">{details(reminder)}</p>
              </div>
              {data?.can_manage && (reminder.state === 'open' ? (
                <RowActionsMenu
                  label={reminder.title}
                  disabled={busyKey === reminder.key}
                  actions={[
                    { label: 'Snooze for a week', onSelect: () => void act(reminder, () => snoozeReminder(patientId, reminder.key, addDays(asOf, 7))) },
                    { label: 'Snooze until…', onSelect: () => openSnooze(reminder, asOf) },
                    { label: 'Dismiss', onSelect: () => void act(reminder, () => dismissReminder(patientId, reminder.key)) },
                  ]}
                />
              ) : (
                <Button type="button" size="sm" variant="outline" disabled={busyKey === reminder.key} onClick={() => void act(reminder, () => restoreReminder(patientId, reminder.key))}>
                  Show again
                </Button>
              ))}
            </li>
          ))}
        </ul>
      )}

      <Dialog open={snoozing !== null} onOpenChange={(open) => { if (!open) setSnoozing(null) }}>
        <DialogContent>
          <form onSubmit={(event) => void submitSnooze(event)}>
            <DialogHeader>
              <DialogTitle>Snooze until</DialogTitle>
              <DialogDescription>
                {snoozing?.title} is hidden until this date, then shows again. {snoozing?.kind === 'recheck' ? 'The goal is not changed.' : 'The fill and the medication are not changed.'}
              </DialogDescription>
            </DialogHeader>
            <label className="mt-4 grid gap-1 text-sm font-medium text-foreground">
              Date
              <Input
                type="date"
                required
                min={addDays(asOf, 1)}
                max={addDays(asOf, MAX_SNOOZE_DAYS)}
                value={until}
                onChange={(event) => setUntil(event.target.value)}
              />
            </label>
            <DialogFooter className="mt-4">
              <Button type="button" variant="outline" onClick={() => setSnoozing(null)}>Cancel</Button>
              <Button type="submit" disabled={until === ''}>Snooze</Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </section>
  )
}
