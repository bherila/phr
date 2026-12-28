import { type FormEvent, type ReactElement, useId, useState } from 'react'

import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { formatDate } from '@/lib/dateFormat'
import { cn } from '@/lib/utils'
import { errorMessage } from '@/phr/shared'

import { calendarDay, type Goal, goalUnit, logReading, readingText, typedFor } from './goals'

export interface SavedReading {
  goalId: number
  vitalId: number
  text: string
}

interface ReadingFormProps {
  patientId: number
  goal: Goal
  onSaved: (saved: SavedReading) => void
  onCancel?: () => void
  /** Large fields, for a phone's own screen. */
  large?: boolean
}

/** One reading for a goal: its number, or a blood pressure's two, taken now unless another day is chosen. */
export function ReadingForm({ patientId, goal, onSaved, onCancel, large = false }: ReadingFormProps): ReactElement {
  const id = useId()
  const [first, setFirst] = useState('')
  const [second, setSecond] = useState('')
  const [day, setDay] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const pair = goal.measure === 'blood_pressure'
  const unit = goalUnit(goal)
  const { latest } = goal.progress

  async function save(event: FormEvent<HTMLFormElement>): Promise<void> {
    event.preventDefault()
    const value = typedFor(goal.measure, first)
    const secondary = pair ? typedFor(goal.measure, second) : null
    if (value === null || (pair && secondary === null)) {
      setError(pair ? 'Enter both numbers.' : 'Enter a number.')
      return
    }
    if (secondary !== null && secondary >= value) {
      setError('The top number is the larger one.')
      return
    }
    const today = calendarDay()
    if (day !== null && (day === '' || day > today)) {
      setError('Choose the day it was taken, not one to come.')
      return
    }
    setBusy(true)
    setError(null)
    try {
      const reading = { value, secondary, day: day === null || day === today ? null : day }
      const vitalId = await logReading(patientId, goal, reading)
      onSaved({ goalId: goal.id, vitalId, text: readingText(goal, { type: 'vital', id: vitalId, at: '', date_only: true, value, secondary, comparator: null, review_status: null }) })
    } catch (caught) {
      setError(errorMessage(caught))
      setBusy(false)
    }
  }

  const field = (suffix: string, label: string, value: string, change: (value: string) => void, focus: boolean): ReactElement => (
    <div className={cn('grid gap-1', large && 'flex-1 gap-2')}>
      <label htmlFor={`${id}-${suffix}`} className={cn('font-medium text-foreground', large ? 'text-base' : 'text-sm')}>{label}</label>
      <Input
        id={`${id}-${suffix}`}
        inputMode="decimal"
        autoComplete="off"
        autoFocus={focus}
        value={value}
        onChange={(event) => change(event.target.value)}
        className={large ? 'h-16 text-3xl font-semibold md:text-3xl' : 'w-24 max-sm:h-11'}
        {...(error ? { 'aria-invalid': true, 'aria-describedby': `${id}-error` } : {})}
      />
    </div>
  )

  return (
    <form noValidate onSubmit={(event) => void save(event)} aria-label={`Add a ${goal.name} reading`} className={cn('grid', large ? 'gap-6' : 'gap-3')}>
      <div className="flex flex-wrap items-end gap-3">
        {pair
          ? <>{field('first', 'Top number', first, setFirst, true)}{field('second', 'Bottom number', second, setSecond, false)}</>
          : field('first', `${goal.name}${unit ? ` in ${unit}` : ''}`, first, setFirst, true)}
      </div>
      {large && latest && <p className="text-base text-muted-foreground">Last time {readingText(goal, latest)}, on {formatDate(latest.at)}</p>}
      {day === null ? (
        <div className={cn('flex items-center gap-2 text-sm', large && 'justify-between text-base')}>
          <span className="text-muted-foreground">Taken now</span>
          <Button type="button" size="sm" variant="ghost" className="text-primary max-sm:h-11" onClick={() => setDay(calendarDay())}>Another day</Button>
        </div>
      ) : (
        <div className="grid gap-1">
          <label htmlFor={`${id}-day`} className="text-sm font-medium text-foreground">Day it was taken</label>
          <Input id={`${id}-day`} type="date" max={calendarDay()} value={day} onChange={(event) => setDay(event.target.value)} className="w-44 max-sm:h-11" />
        </div>
      )}
      {error && <p id={`${id}-error`} role="alert" className="text-sm text-destructive">{error}</p>}
      <div className="flex gap-2">
        <Button type="submit" size={large ? 'lg' : 'sm'} disabled={busy} className={large ? 'h-13 flex-1 text-base' : 'max-sm:h-11'}>{busy ? 'Saving…' : 'Save'}</Button>
        {onCancel && <Button type="button" size={large ? 'lg' : 'sm'} variant="outline" disabled={busy} className={large ? 'h-13 text-base' : 'max-sm:h-11'} onClick={onCancel}>Cancel</Button>}
      </div>
    </form>
  )
}
