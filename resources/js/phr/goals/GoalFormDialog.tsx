import { type FormEvent, type ReactElement, type ReactNode, useEffect, useId, useMemo, useRef, useState } from 'react'

import { SegmentedControl } from '@/components/SegmentedControl'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { formatDate } from '@/lib/dateFormat'
import { cn } from '@/lib/utils'
import { type FieldErrors, focusFirstInvalid } from '@/phr/clinical/fieldErrors'
import { RecordFormDialog } from '@/phr/clinical/RecordFormDialog'
import { errorMessage } from '@/phr/shared'

import { GoalChart } from './GoalChart'
import {
  calendarDay,
  createGoal,
  getGoalChoices,
  type Goal,
  type GoalChoice,
  type GoalChoices,
  type GoalDetail,
  type GoalDirection,
  goalUnit,
  numberText,
  previewText,
  rangeText,
  readingText,
  type Recheck,
  RECHECK_OPTIONS,
  targetText,
  typedNumber,
  updateGoal,
} from './goals'

const SELECT = 'h-9 w-full rounded-md border border-input bg-background px-2 text-sm text-foreground max-sm:h-11 max-sm:text-base'
/** Measurements shown before the rest are asked for. */
const FIRST_CHOICES = 6
const CUSTOM = 'custom'
const SOMEONE_ELSE = '\u0000other'

interface FormState {
  choice: string | null
  name: string
  unit: string
  direction: GoalDirection
  low: string
  high: string
  secondary: string
  withDoctor: boolean
  clinician: string
  otherClinician: string
  setOn: string
  targetDate: string
  recheck: Recheck | ''
}

type Field = 'choice' | 'name' | 'unit' | 'low' | 'high' | 'secondary' | 'clinician' | 'otherClinician' | 'setOn' | 'targetDate'

/** The server's names for what the form calls something else. */
const SERVER_FIELDS: Record<string, Field> = { measure: 'choice', analyte: 'choice', name: 'name', unit: 'unit', target_low: 'low', target_high: 'high', target_secondary: 'secondary', set_on: 'setOn', target_date: 'targetDate' }

export function choiceKey(choice: Pick<GoalChoice, 'measure' | 'analyte' | 'name'>): string {
  return choice.measure === 'lab' ? `lab:${choice.analyte}` : choice.measure === 'vital' ? `vital:${choice.name}` : choice.measure
}

function unmeasured(measure: 'weight' | 'blood_pressure'): GoalChoice {
  return { measure, analyte: null, name: measure === 'weight' ? 'Weight' : 'Blood pressure', unit: measure === 'weight' ? 'lb' : 'mmHg', latest: null, count: 0, readings: [], range: null, goal_id: null }
}

/** Weight and blood pressure can be logged by hand, so they are offered before the first reading. */
export function offeredChoices(choices: GoalChoices): GoalChoice[] {
  const missing = (['weight', 'blood_pressure'] as const).filter((measure) => !choices.measures.some((choice) => choice.measure === measure)).map(unmeasured)
  return [...choices.measures, ...missing]
}

function defaultRecheck(measure: GoalChoice['measure']): Recheck {
  return measure === 'lab' ? '6_months' : 'week'
}

function initialState(goal: Goal | null, choice: string | null): FormState {
  const typed = (value: number | null | undefined): string => (value === null || value === undefined ? '' : numberText(value))
  return {
    choice: goal === null ? choice : choiceKey(goal),
    name: '',
    unit: goal?.unit ?? '',
    direction: goal?.direction ?? 'under',
    low: typed(goal?.target_low),
    high: typed(goal?.target_high),
    secondary: typed(goal?.target_secondary),
    withDoctor: Boolean(goal?.clinician_name),
    clinician: goal?.clinician_name ?? '',
    otherClinician: '',
    setOn: goal?.set_on ?? calendarDay(),
    targetDate: goal?.target_date ?? '',
    recheck: goal === null ? '' : goal.recheck_every ?? '',
  }
}

type KnownGoal = Goal & { range?: GoalDetail['range'] }

interface GoalFormDialogProps {
  patientId: number
  /** The goal being edited; a new one otherwise. */
  goal?: KnownGoal | null
  /** What a new goal starts with chosen (see choiceKey). */
  startWith?: string | null
  /** A reached goal that the new one takes the place of. */
  replaces?: KnownGoal | null
  /** Start from the reached goal's own target, to keep what was reached. */
  keepTarget?: boolean
  onSaved: (goal: GoalDetail) => void
  onClose: () => void
}

/**
 * Sets a goal, or changes one: what to measure (from the record, or named by hand), the target,
 * whose it is, by when, and how often to measure again. The panel beside it says the goal back
 * with today's number. PHR never fills in a target.
 */
export function GoalFormDialog({ patientId, goal = null, startWith = null, replaces = null, keepTarget = false, onSaved, onClose }: GoalFormDialogProps): ReactElement {
  const id = useId()
  const formRef = useRef<HTMLFormElement>(null)
  const [choices, setChoices] = useState<GoalChoices | null>(null)
  const [form, setForm] = useState<FormState>(() => {
    if (replaces === null) return initialState(goal, startWith)
    const from = initialState(replaces, null)
    return { ...from, ...(keepTarget ? {} : { low: '', high: '', secondary: '' }), setOn: calendarDay(), targetDate: '' }
  })
  const [showAll, setShowAll] = useState(false)
  const [search, setSearch] = useState('')
  const [errors, setErrors] = useState<FieldErrors<Record<Field, string>>>({})
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [touchedRecheck, setTouchedRecheck] = useState(replaces !== null)

  useEffect(() => {
    let current = true
    getGoalChoices(patientId).then(
      (loaded) => { if (current) setChoices(loaded) },
      // The doctors' names are a convenience when editing; a new goal cannot start without the rest.
      (caught) => { if (current && goal === null) setError(errorMessage(caught)) },
    )
    return () => { current = false }
  }, [patientId, goal])

  useEffect(() => { focusFirstInvalid(formRef.current) }, [errors])

  const offered = useMemo(() => (choices === null ? [] : offeredChoices(choices)), [choices])
  const chosen: GoalChoice | null = useMemo(() => {
    const known = goal ?? replaces
    if (known !== null) {
      return { measure: known.measure, analyte: known.analyte, name: known.name, unit: known.unit, latest: known.progress.latest, count: known.progress.reading_count, readings: known.readings, range: known.range ?? null, goal_id: known.id }
    }
    if (form.choice === CUSTOM) return { ...unmeasured('weight'), measure: 'vital', name: form.name.trim(), unit: form.unit.trim() || null }
    return offered.find((choice) => choiceKey(choice) === form.choice) ?? null
  }, [goal, replaces, form.choice, form.name, form.unit, offered])

  const measure = chosen?.measure ?? null
  const pair = measure === 'blood_pressure'
  // A weight not logged yet, or logged without a unit, can be in either.
  const pickUnit = goal === null && measure === 'weight' && (chosen?.latest === null || chosen?.unit === null)
  const unitText = chosen === null ? '' : goalUnit({ measure: chosen.measure, unit: pickUnit ? form.unit || 'lb' : chosen.unit })
  const recheck = touchedRecheck || goal !== null || measure === null ? form.recheck : defaultRecheck(measure)
  const direction = pair ? 'under' : form.direction
  const numbers = { low: typedNumber(form.low), high: typedNumber(form.high), secondary: typedNumber(form.secondary) }
  const complete = (direction === 'under' || numbers.low !== null) && (direction === 'over' || numbers.high !== null) && (!pair || numbers.secondary !== null)
    && (direction !== 'between' || (numbers.low ?? 0) < (numbers.high ?? 0))
  const aim = chosen === null ? null : {
    measure: chosen.measure,
    unit: pickUnit ? form.unit || 'lb' : chosen.unit,
    direction,
    target_low: direction === 'under' ? null : numbers.low,
    target_high: direction === 'over' ? null : numbers.high,
    target_secondary: pair ? numbers.secondary : null,
  }

  function set(changes: Partial<FormState>): void {
    setForm((current) => ({ ...current, ...changes }))
  }

  function choose(choice: string): void {
    if (choice === form.choice) return
    // Numbers typed for one measurement mean nothing for another.
    set({ choice, direction: 'under', low: '', high: '', secondary: '', unit: '' })
    setErrors({})
  }

  function problems(): FieldErrors<Record<Field, string>> {
    const found: FieldErrors<Record<Field, string>> = {}
    if (chosen === null) return { choice: 'Choose what you want to work on.' }
    if (form.choice === CUSTOM && goal === null && form.name.trim() === '') found.name = 'Name what you want to measure.'
    const needed = 'Enter a number, like 100.'
    if (direction !== 'under' && numbers.low === null) found.low = needed
    if (direction !== 'over' && numbers.high === null) found.high = needed
    if (pair && numbers.secondary === null) found.secondary = needed
    if (direction === 'between' && numbers.low !== null && numbers.high !== null && numbers.low >= numbers.high) found.high = 'The higher number comes second.'
    if (pair && numbers.high !== null && numbers.secondary !== null && numbers.secondary >= numbers.high) found.secondary = 'The bottom number is lower than the top one.'
    if (form.withDoctor && form.clinician === '' && form.otherClinician.trim() === '') found.clinician = 'Choose who set it with you.'
    if (form.withDoctor && form.clinician === SOMEONE_ELSE && form.otherClinician.trim() === '') found.otherClinician = 'Enter a name.'
    if (form.setOn === '' || form.setOn > calendarDay()) found.setOn = 'Choose the day it was set, not one to come.'
    if (form.targetDate !== '' && form.targetDate < form.setOn) found.targetDate = 'The target date is after the day the goal was set.'
    return found
  }

  async function submit(event: FormEvent<HTMLFormElement>): Promise<void> {
    event.preventDefault()
    setError(null)
    const found = problems()
    setErrors(found)
    if (Object.keys(found).length > 0 || chosen === null || aim === null) return
    const { measure: chosenMeasure, unit, ...target } = aim
    const shared = {
      ...target,
      clinician_name: !form.withDoctor ? null : form.clinician === SOMEONE_ELSE || form.clinician === '' ? form.otherClinician.trim() : form.clinician,
      set_on: form.setOn,
      target_date: form.targetDate || null,
      recheck_every: recheck || null,
    }
    setBusy(true)
    try {
      onSaved(goal !== null
        ? await updateGoal(patientId, goal.id, shared)
        : await createGoal(patientId, {
            ...shared,
            measure: chosenMeasure,
            analyte: chosen.analyte,
            name: chosen.name,
            unit,
            ...(replaces === null ? {} : { replaces_goal_id: replaces.id }),
          }))
    } catch (caught) {
      const refused = caught !== null && typeof caught === 'object' && 'errors' in caught ? (caught as { errors: Record<string, string[]> }).errors : {}
      const placed: FieldErrors<Record<Field, string>> = {}
      for (const [name, messages] of Object.entries(refused)) {
        const field = SERVER_FIELDS[name]
        if (field && messages[0]) placed[field] = messages[0]
      }
      if (Object.keys(placed).length > 0) setErrors(placed)
      else setError(errorMessage(caught))
      setBusy(false)
    }
  }

  const invalid = (field: Field): Record<string, unknown> => (errors[field] ? { 'aria-invalid': true, 'aria-describedby': `${id}-${field}-error` } : {})
  const message = (field: Field): ReactNode => errors[field] && <p id={`${id}-${field}-error`} className="text-xs text-destructive">{errors[field]}</p>
  const numberField = (field: 'low' | 'high' | 'secondary', label: string): ReactElement => (
    <div className="grid gap-1">
      <label htmlFor={`${id}-${field}`} className="text-sm font-medium text-foreground">{label}</label>
      <div className="flex items-center gap-2">
        <Input id={`${id}-${field}`} inputMode="decimal" autoComplete="off" value={form[field]} onChange={(event) => set({ [field]: event.target.value })} className="w-28 max-sm:h-11" {...invalid(field)} />
        <span className="text-sm text-muted-foreground">{unitText}</span>
      </div>
      {message(field)}
    </div>
  )

  const needle = search.trim().toLowerCase()
  const matching = needle === '' ? offered : offered.filter((choice) => choice.name.toLowerCase().includes(needle))
  const listed = showAll ? matching : offered.filter((choice) => choice.goal_id === null).filter((choice, index) => index < FIRST_CHOICES || choiceKey(choice) === form.choice)
  const range = chosen?.range ? rangeText(chosen.range, unitText) : null
  const clinicians = [...new Set([...(goal?.clinician_name ? [goal.clinician_name] : []), ...(choices?.clinicians ?? [])])]

  return (
    <RecordFormDialog
      title={goal !== null ? `Edit goal: ${goal.name}` : replaces !== null ? `${keepTarget ? 'Keep it up' : 'New target'}: ${replaces.name}` : 'Add a goal'}
      description="What to work on, the target, whose target it is, and when to measure again."
      submitLabel={goal !== null ? 'Save goal' : 'Add goal'}
      busy={busy}
      error={error}
      onSubmit={(event) => void submit(event)}
      onClose={onClose}
      formRef={formRef}
      wide
    >
      <div className="grid gap-6 md:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <div className="grid content-start gap-6">
          {goal === null && replaces === null && (
            <fieldset className="grid gap-2">
              <legend className="mb-2 text-sm font-semibold text-foreground">What do you want to work on?</legend>
              {showAll && <Input type="search" aria-label="Find a measurement" placeholder="Find a measurement" value={search} onChange={(event) => setSearch(event.target.value)} className="max-sm:h-11" />}
              {choices === null && error === null && <p className="text-sm text-muted-foreground">Looking at what your record measures…</p>}
              <div role="group" aria-label="Measurement" className={cn('grid grid-cols-[repeat(auto-fill,minmax(150px,1fr))] gap-2', showAll && 'max-h-64 overflow-y-auto p-0.5')}>
                {listed.map((choice) => (
                  <ChoiceButton
                    key={choiceKey(choice)}
                    label={choice.name}
                    detail={choice.goal_id !== null ? 'You have this goal' : choice.latest ? `Now ${readingText(choice, choice.latest)}` : 'No readings yet'}
                    pressed={form.choice === choiceKey(choice)}
                    disabled={choice.goal_id !== null}
                    onClick={() => choose(choiceKey(choice))}
                  />
                ))}
                {choices !== null && needle === '' && <ChoiceButton label="Something else" detail="Log it yourself" pressed={form.choice === CUSTOM} onClick={() => choose(CUSTOM)} />}
              </div>
              {showAll && matching.length === 0 && <p className="text-sm text-muted-foreground">Nothing in the record matches.</p>}
              {!showAll && offered.length > listed.length && (
                <div><Button type="button" size="sm" variant="ghost" className="text-primary max-sm:h-11" onClick={() => setShowAll(true)}>Show all {offered.length} measurements</Button></div>
              )}
              {message('choice')}
              {form.choice === CUSTOM && (
                <div className="grid gap-3 sm:grid-cols-2">
                  <div className="grid content-start gap-1">
                    <label htmlFor={`${id}-name`} className="text-sm font-medium text-foreground">Name</label>
                    <Input id={`${id}-name`} maxLength={120} placeholder="Resting heart rate" value={form.name} onChange={(event) => set({ name: event.target.value })} className="max-sm:h-11" {...invalid('name')} />
                    {message('name')}
                  </div>
                  <div className="grid content-start gap-1">
                    <label htmlFor={`${id}-unit`} className="text-sm font-medium text-foreground">Unit <span className="font-normal text-muted-foreground">(optional)</span></label>
                    <Input id={`${id}-unit`} maxLength={50} placeholder="bpm" value={form.unit} onChange={(event) => set({ unit: event.target.value })} className="max-sm:h-11" {...invalid('unit')} />
                    {message('unit')}
                  </div>
                </div>
              )}
            </fieldset>
          )}

          {chosen !== null && (
            <>
              <fieldset className="grid gap-3">
                <legend className="mb-2 text-sm font-semibold text-foreground">Target</legend>
                {pickUnit && (
                  <div className="flex"><SegmentedControl label="Weight unit" options={[{ value: 'lb', label: 'Pounds' }, { value: 'kg', label: 'Kilograms' }]} value={form.unit || 'lb'} onChange={(unit) => set({ unit })} /></div>
                )}
                {!pair && (
                  <div className="flex">
                    <SegmentedControl
                      label="Direction"
                      options={measure === 'weight'
                        ? [{ value: 'under', label: 'Down to' }, { value: 'over', label: 'Up to' }, { value: 'between', label: 'Between' }]
                        : [{ value: 'under', label: 'Under' }, { value: 'over', label: 'Over' }, { value: 'between', label: 'Between' }]}
                      value={form.direction}
                      onChange={(next) => set({ direction: next, ...(next === 'under' ? { high: form.high || form.low } : next === 'over' ? { low: form.low || form.high } : {}) })}
                    />
                  </div>
                )}
                <div className="flex flex-wrap items-start gap-4">
                  {pair ? <>{numberField('high', 'Top number under')}{numberField('secondary', 'Bottom number under')}</> : (
                    <>
                      {direction !== 'under' && numberField('low', direction === 'between' ? 'From' : 'Target')}
                      {direction !== 'over' && numberField('high', direction === 'between' ? 'To' : 'Target')}
                    </>
                  )}
                </div>
                {range && <p className="text-sm text-muted-foreground">The range on your last report is {range}.</p>}
              </fieldset>

              <fieldset className="grid gap-3">
                <legend className="mb-2 text-sm font-semibold text-foreground">Whose target is it?</legend>
                <div className="flex">
                  <SegmentedControl label="Whose target" options={[{ value: 'own', label: 'My own' }, { value: 'doctor', label: 'Set with a doctor' }]} value={form.withDoctor ? 'doctor' : 'own'} onChange={(value) => set({ withDoctor: value === 'doctor' })} />
                </div>
                {form.withDoctor && (
                  <div className="grid gap-3 sm:grid-cols-2">
                    {clinicians.length > 0 && (
                      <div className="grid content-start gap-1">
                        <label htmlFor={`${id}-clinician`} className="text-sm font-medium text-foreground">Doctor</label>
                        <select id={`${id}-clinician`} className={SELECT} value={form.clinician} onChange={(event) => set({ clinician: event.target.value })} {...invalid('clinician')}>
                          <option value="">Choose…</option>
                          {clinicians.map((name) => <option key={name} value={name}>{name}</option>)}
                          <option value={SOMEONE_ELSE}>Someone else</option>
                        </select>
                        {message('clinician')}
                      </div>
                    )}
                    {(form.clinician === SOMEONE_ELSE || clinicians.length === 0) && (
                      <div className="grid content-start gap-1">
                        <label htmlFor={`${id}-other`} className="text-sm font-medium text-foreground">Doctor’s name</label>
                        <Input id={`${id}-other`} maxLength={255} value={form.otherClinician} onChange={(event) => set({ otherClinician: event.target.value })} className="max-sm:h-11" {...invalid(clinicians.length === 0 ? 'clinician' : 'otherClinician')} />
                        {message('otherClinician')}
                        {clinicians.length === 0 && message('clinician')}
                      </div>
                    )}
                  </div>
                )}
              </fieldset>

              <div className="grid gap-3 sm:grid-cols-2">
                <div className="grid content-start gap-1">
                  <label htmlFor={`${id}-set`} className="text-sm font-medium text-foreground">Set on</label>
                  <Input id={`${id}-set`} type="date" max={calendarDay()} value={form.setOn} onChange={(event) => set({ setOn: event.target.value })} className="max-sm:h-11" {...invalid('setOn')} />
                  {message('setOn')}
                </div>
                <div className="grid content-start gap-1">
                  <label htmlFor={`${id}-by`} className="text-sm font-medium text-foreground">Reach it by <span className="font-normal text-muted-foreground">(optional)</span></label>
                  <Input id={`${id}-by`} type="date" value={form.targetDate} onChange={(event) => set({ targetDate: event.target.value })} className="max-sm:h-11" {...invalid('targetDate')} />
                  {message('targetDate')}
                </div>
                <div className="grid content-start gap-1">
                  <label htmlFor={`${id}-recheck`} className="text-sm font-medium text-foreground">Remind me to measure again</label>
                  <select id={`${id}-recheck`} className={SELECT} value={recheck} onChange={(event) => { setTouchedRecheck(true); set({ recheck: event.target.value as Recheck | '' }) }}>
                    {RECHECK_OPTIONS.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
                  </select>
                </div>
              </div>
            </>
          )}
        </div>

        <section aria-label="Your goal" className="grid content-start gap-3 rounded-lg border border-border bg-muted/30 p-4 text-sm">
          <h3 className="font-semibold text-muted-foreground">Your goal</h3>
          {chosen === null || aim === null ? <p className="text-muted-foreground">Choose what to work on first.</p> : (
            <>
              <p className="text-lg font-semibold text-foreground wrap-anywhere">{chosen.name || 'Something else'}{complete ? ` ${targetText(aim)}` : ''}</p>
              {chosen.readings.length > 0 && <GoalChart goal={{ ...(complete ? aim : { ...aim, target_low: null, target_high: null, target_secondary: null }), name: chosen.name }} readings={chosen.readings} />}
              {chosen.latest && <p className="text-foreground">Now {readingText(chosen, chosen.latest)}, {formatDate(chosen.latest.at)}</p>}
              <p className="font-medium text-foreground">{complete ? previewText(aim, chosen.latest) : 'Enter a target to see how far it is.'}</p>
            </>
          )}
          <p className="border-t border-border pt-3 text-muted-foreground">PHR doesn’t suggest targets. Ask your doctor what’s right for you.</p>
        </section>
      </div>
    </RecordFormDialog>
  )
}

function ChoiceButton({ label, detail, pressed, disabled = false, onClick }: { label: string, detail: string, pressed: boolean, disabled?: boolean, onClick: () => void }): ReactElement {
  return (
    <button
      type="button"
      aria-pressed={pressed}
      disabled={disabled}
      onClick={onClick}
      className={cn(
        'min-h-14 rounded-lg border px-3 py-2 text-left transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-60',
        pressed ? 'border-primary bg-accent' : 'border-border bg-card enabled:hover:bg-muted/50',
      )}
    >
      <span className="block text-sm font-semibold text-foreground wrap-anywhere">{label}</span>
      <span className="block text-xs text-muted-foreground wrap-anywhere">{detail}</span>
    </button>
  )
}
