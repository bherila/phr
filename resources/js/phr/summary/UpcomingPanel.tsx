import { CalendarClock } from 'lucide-react'
import { type FormEvent, type ReactElement, useCallback, useEffect, useState } from 'react'

import { RowActionsMenu } from '@/components/record-list/RowActionsMenu'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { formatDate } from '@/lib/dateFormat'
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

const STATUS_CLASS: Record<Reminder['status'], string> = {
  upcoming: 'text-muted-foreground',
  due: 'font-medium text-yellow-700 dark:text-yellow-400',
  overdue: 'font-medium text-destructive',
}

function details(reminder: Reminder): string {
  const parts = [
    `Filled ${formatDate(reminder.fill.filled_on)}`,
    `${reminder.fill.days_supply} days' supply`,
  ]
  if (reminder.fill.pharmacy_name) parts.push(reminder.fill.pharmacy_name)
  if (reminder.state === 'snoozed' && reminder.snoozed_until) parts.push(`Snoozed until ${formatDate(reminder.snoozed_until)}`)
  if (reminder.state === 'dismissed') parts.push('Dismissed')
  return parts.join(' · ')
}

/**
 * The Summary page's Upcoming panel: refills coming due, computed from the record. A person who
 * can edit the patient snoozes one until a date or dismisses it, and can show it again; neither
 * changes the fill or the medication.
 */
export function UpcomingPanel({ patientId }: { patientId: number }): ReactElement | null {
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

  if (data === null) {
    return error ? <p className="mb-6 text-sm text-destructive">Upcoming items could not be loaded: {error}</p> : null
  }

  const asOf = data.as_of
  const reminders = data.reminders

  return (
    <section aria-labelledby="phr-upcoming-heading" className="mb-6 rounded-lg border border-border bg-card p-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 id="phr-upcoming-heading" className="flex items-center gap-2 text-sm font-semibold text-card-foreground">
          <CalendarClock className="size-4 text-muted-foreground" aria-hidden="true" />
          Upcoming
        </h2>
        {(data.hidden_count > 0 || showHidden) && (
          <Button type="button" size="sm" variant="ghost" onClick={() => setShowHidden((current) => !current)}>
            {showHidden ? 'Hide snoozed and dismissed' : `Show ${data.hidden_count} snoozed or dismissed`}
          </Button>
        )}
      </div>

      {error && <p className="mt-2 text-sm text-destructive">{error}</p>}

      {reminders.length === 0 ? (
        <p className="mt-2 text-sm text-muted-foreground">
          Nothing coming up. A refill shows here {data.refill_lead_days} days before a fill&apos;s supply runs out.
        </p>
      ) : (
        <ul className="mt-3 divide-y divide-border rounded-md border border-border">
          {reminders.map((reminder) => (
            <li key={reminder.key} className="flex flex-wrap items-center justify-between gap-3 px-3 py-2 text-sm">
              <div className="min-w-0 flex-[1_1_240px]">
                <a href={patientPageUrl(patientId, 'medication-fills', reminder.fill.id)} className="font-medium text-foreground hover:underline">
                  {reminder.title}
                </a>
                <span className={`ml-2 ${STATUS_CLASS[reminder.status]}`}>
                  {reminder.status === 'overdue' ? 'Ran out' : 'Due'} {formatDate(reminder.due_on)} ({dueWhen(reminder)})
                </span>
                <p className="mt-0.5 text-xs text-muted-foreground">{details(reminder)}</p>
              </div>
              {data.can_manage && (reminder.state === 'open' ? (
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
                {snoozing?.title} is hidden until this date, then shows again. The fill and the medication are not changed.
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
