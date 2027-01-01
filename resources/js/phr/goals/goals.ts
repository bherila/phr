import { z } from 'zod'

import type { StatusTone } from '@/components/record-list/StatusDot'
import { fetchWrapper } from '@/fetchWrapper'
import { formatDate } from '@/lib/dateFormat'
import { displayUnits } from '@/lib/measureUnits'
import { trendRange, trendUnit } from '@/phr/labs/labTrendFormat'
import { reviewStateChanged } from '@/phr/review/reviewSummary'
import { PhrMedicationSchema, PhrReviewStatusSchema } from '@/phr/types'

/**
 * Health goals: a target a person sets for one measurement. The server works out how each is
 * going from the lab results and vitals on every read; this says it in words. PHR suggests no
 * target, and says a number moving away from one as plainly as one moving toward it.
 */
const ReadingSchema = z.object({
  type: z.enum(['lab', 'vital']),
  id: z.number(),
  at: z.string(),
  date_only: z.boolean(),
  value: z.number().nullable(),
  secondary: z.number().nullable(),
  /** Set when `value` is a limit ("<5") and not a measurement. */
  comparator: z.string().nullable(),
  review_status: PhrReviewStatusSchema.nullable(),
})
export type GoalReading = z.infer<typeof ReadingSchema>

export const GOAL_MEASURES = ['lab', 'weight', 'blood_pressure', 'vital'] as const
export type GoalMeasure = (typeof GOAL_MEASURES)[number]
export type GoalDirection = 'under' | 'over' | 'between'
export const RECHECKS = ['week', 'month', '3_months', '6_months', 'year'] as const
export type Recheck = (typeof RECHECKS)[number]

const PairSchema = z.object({ primary: z.number().nullable(), secondary: z.number().nullable() })

const TargetShape = {
  direction: z.enum(['under', 'over', 'between']),
  target_low: z.number().nullable(),
  target_high: z.number().nullable(),
  target_secondary: z.number().nullable(),
}

const ProgressSchema = z.object({
  state: z.enum(['finished', 'paused', 'not_comparable', 'no_readings', 'stale', 'reached', 'on_target', 'not_yet']),
  aim: z.enum(['reach', 'keep']),
  latest: ReadingSchema.nullable(),
  baseline: ReadingSchema.nullable(),
  change: PairSchema.nullable(),
  moving: z.enum(['toward', 'away', 'level']).nullable(),
  gap: PairSchema.nullable(),
  reached_on: z.string().nullable(),
  streak: z.number(),
  reading_count: z.number(),
  recheck_by: z.string().nullable(),
  blocked: z.object({
    type: z.enum(['lab', 'vital']),
    id: z.number(),
    at: z.string(),
    problem: z.enum(['other_unit', 'no_unit', 'not_numeric', 'incomplete', 'limit']),
    written: z.string().nullable(),
    unit: z.string().nullable(),
  }).nullable(),
})

export const GoalSchema = z.object({
  id: z.number(),
  measure: z.enum(GOAL_MEASURES),
  analyte: z.string().nullable(),
  name: z.string(),
  unit: z.string().nullable(),
  ...TargetShape,
  clinician_name: z.string().nullable(),
  set_on: z.string(),
  target_date: z.string().nullable(),
  recheck_every: z.enum(RECHECKS).nullable(),
  status: z.enum(['active', 'paused', 'finished']),
  finished_on: z.string().nullable(),
  visit_note: z.string().nullable(),
  progress: ProgressSchema,
  readings: z.array(ReadingSchema),
})
export type Goal = z.infer<typeof GoalSchema>

const RangeSchema = z.object({
  at: z.string().nullable(),
  range_min: z.number().nullable(),
  range_max: z.number().nullable(),
  range_min_inclusive: z.boolean().nullable(),
  range_max_inclusive: z.boolean().nullable(),
  source_range: z.string().nullable(),
  source_unit: z.string().nullable(),
  converted: z.boolean(),
})
export type GoalRange = z.infer<typeof RangeSchema>

const PlanMedicationSchema = PhrMedicationSchema.pick({
  id: true, name: true, dose: true, dose_unit: true, route: true, frequency: true, as_needed: true, as_needed_reason: true, rate: true, status: true,
})

const EventSchema = z.discriminatedUnion('kind', [
  z.object({ kind: z.literal('set'), on: z.string(), reading: ReadingSchema.nullable() }),
  z.object({ kind: z.literal('reading'), on: z.string(), reading: ReadingSchema, met: z.boolean().nullable(), reached: z.boolean() }),
  z.object({ kind: z.literal('medication'), on: z.string(), id: z.number(), name: z.string() }),
  z.object({ kind: z.literal('visit'), on: z.string(), id: z.number(), name: z.string() }),
  z.object({ kind: z.literal('finished'), on: z.string() }),
])
export type GoalEvent = z.infer<typeof EventSchema>

export const GoalDetailSchema = GoalSchema.extend({
  plan: z.array(z.object({ medication: PlanMedicationSchema.nullable(), text: z.string().nullable() })),
  range: RangeSchema.nullable(),
  events: z.array(EventSchema),
})
export type GoalDetail = z.infer<typeof GoalDetailSchema>

export const GoalsResponseSchema = z.object({ goals: z.array(GoalSchema), can_manage: z.boolean() })
export const GoalResponseSchema = z.object({ goal: GoalDetailSchema, can_manage: z.boolean() })
/** All that undoing a reading needs. */
const WrittenVitalSchema = z.object({ vital: z.object({ id: z.number() }) })
const WrittenGoalSchema = z.object({ goal: GoalDetailSchema })

const ChoiceSchema = z.object({
  measure: z.enum(GOAL_MEASURES),
  analyte: z.string().nullable(),
  name: z.string(),
  unit: z.string().nullable(),
  latest: ReadingSchema.nullable(),
  count: z.number(),
  readings: z.array(ReadingSchema),
  range: RangeSchema.nullable(),
  /** The goal in progress for it, which has to end before another starts. */
  goal_id: z.number().nullable(),
})
export type GoalChoice = z.infer<typeof ChoiceSchema>
export const GoalChoicesSchema = z.object({ measures: z.array(ChoiceSchema), clinicians: z.array(z.string()) })
export type GoalChoices = z.infer<typeof GoalChoicesSchema>

export type GoalTarget = Pick<Goal, 'direction' | 'target_low' | 'target_high' | 'target_secondary'>
/** What the words for a target need: a goal, or one still being typed. */
export type GoalAim = GoalTarget & Pick<Goal, 'measure' | 'unit'>

// ── Requests ──────────────────────────────────────────────────────────────────

export function goalsUrl(patientId: number): string {
  return `/api/phr/patients/${patientId}/goals`
}

export async function getGoalChoices(patientId: number): Promise<GoalChoices> {
  return GoalChoicesSchema.parse(await fetchWrapper.get(`${goalsUrl(patientId)}/choices`))
}

/** A goal the server refused, with what it said of each field. */
export class GoalRefused extends Error {
  constructor(message: string, readonly errors: Record<string, string[]>) {
    super(message)
  }
}

const RefusalSchema = z.object({ message: z.string().min(1).catch('Request failed.'), errors: z.record(z.string(), z.array(z.string())).catch({}) })

async function writtenGoal(response: Response): Promise<GoalDetail> {
  const body: unknown = await response.json().catch(() => null)
  if (!response.ok) {
    const refusal = RefusalSchema.safeParse(body)
    throw refusal.success ? new GoalRefused(refusal.data.message, refusal.data.errors) : new Error(response.statusText || 'Request failed.')
  }
  return WrittenGoalSchema.parse(body).goal
}

export async function createGoal(patientId: number, payload: Record<string, unknown>): Promise<GoalDetail> {
  const goal = await writtenGoal(await fetchWrapper.postRaw(goalsUrl(patientId), payload))
  void reviewStateChanged(patientId)
  return goal
}

/** The write each goal is waiting for. */
const writing = new Map<number, Promise<unknown>>()

/**
 * Changes a goal, after any change to it still on its way: each answers with the whole goal, so
 * an older answer arriving last would show the goal as it no longer is.
 */
export async function updateGoal(patientId: number, goalId: number, payload: Record<string, unknown>): Promise<GoalDetail> {
  const send = async (): Promise<GoalDetail> => writtenGoal(await fetchWrapper.patchRaw(`${goalsUrl(patientId)}/${goalId}`, payload))
  const before = writing.get(goalId)
  const mine = before === undefined ? send() : before.then(send, send)
  writing.set(goalId, mine)
  try {
    const goal = await mine
    // The sidebar counts goals in progress.
    if ('status' in payload) void reviewStateChanged(patientId)
    return goal
  } finally {
    if (writing.get(goalId) === mine) writing.delete(goalId)
  }
}

export async function deleteGoal(patientId: number, goalId: number): Promise<void> {
  await fetchWrapper.delete(`${goalsUrl(patientId)}/${goalId}`, {})
  void reviewStateChanged(patientId)
}

export interface NewReading {
  value: number
  secondary: number | null
  /** The day it was taken, when that was not just now. */
  day: string | null
}

/** A reading is a vital like any other: it is in Vitals, and stays if the goal goes. */
export async function logReading(patientId: number, goal: Pick<Goal, 'measure' | 'name' | 'unit'>, reading: NewReading): Promise<number> {
  const raw: unknown = await fetchWrapper.post(`/api/phr/patients/${patientId}/vitals`, {
    vital_name: goal.name,
    value_numeric: reading.value,
    ...(reading.secondary === null ? {} : { value_numeric_secondary: reading.secondary, secondary_unit: goal.unit }),
    unit: goal.unit,
    ...(reading.day === null ? { observed_at: localMinute(new Date()) } : { vital_date: reading.day }),
  })
  void reviewStateChanged(patientId)
  return WrittenVitalSchema.parse(raw).vital.id
}

export async function undoReading(patientId: number, vitalId: number): Promise<void> {
  await fetchWrapper.delete(`/api/phr/patients/${patientId}/vitals/${vitalId}`, {})
  void reviewStateChanged(patientId)
}

// ── Dates and numbers ─────────────────────────────────────────────────────────

/** This device's calendar day, as records write one. */
export function calendarDay(date = new Date()): string {
  return [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'), String(date.getDate()).padStart(2, '0')].join('-')
}

/** This device's time to the minute, without a zone: how a reading's time is kept. */
function localMinute(date: Date): string {
  return `${calendarDay(date)}T${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`
}

/** A typed number, zero included, or null for anything else ("", "12a", "-4"). A decimal comma is read as a point. */
export function typedNumber(text: string): number | null {
  const plain = text.trim().replace(/^(\d*),(\d{1,2})$/, '$1.$2')
  return /^(\d+(\.\d*)?|\.\d+)$/.test(plain) ? Number(plain) : null
}

/** The same for one measurement: nobody weighs 0, or has a blood pressure of it. */
export function typedFor(measure: GoalMeasure | null, text: string): number | null {
  const value = typedNumber(text)
  return value === 0 && (measure === 'weight' || measure === 'blood_pressure') ? null : value
}

export function numberText(value: number): string {
  return String(Number(value.toFixed(4)))
}

/** A goal's unit as a person reads it; a ratio has none. */
export function goalUnit(goal: Pick<Goal, 'measure' | 'unit'>): string {
  return goal.measure === 'lab' ? trendUnit(goal.unit) : displayUnits(goal.unit ?? '')
}

/** A number with its unit: "118 mg/dL", and "5.7%" with no space. */
function withUnit(text: string, unit: string): string {
  return unit === '' ? text : unit.startsWith('%') ? `${text}${unit}` : `${text} ${unit}`
}

/** The range a report printed, with the goal's unit unless it is in the lab's own words. */
export function rangeText(range: GoalRange, unit: string): string | null {
  const text = trendRange(range)
  return text === null || (range.range_min === null && range.range_max === null) ? text : withUnit(text, unit)
}

/** "118", "126/78", "<5". */
export function readingValue(reading: Pick<GoalReading, 'value' | 'secondary' | 'comparator'>): string {
  if (reading.value === null) return '—'
  const first = `${reading.comparator ?? ''}${numberText(reading.value)}`
  return reading.secondary === null ? first : `${first}/${numberText(reading.secondary)}`
}

/** "118 mg/dL", "122/76 mmHg". */
export function readingText(goal: Pick<Goal, 'measure' | 'unit'>, reading: GoalReading): string {
  return withUnit(readingValue(reading), goalUnit(goal))
}

// ── Words ─────────────────────────────────────────────────────────────────────

/** The target's numbers alone: "160", "130/80", "70 to 100". */
export function targetNumbers(target: GoalTarget): string {
  const low = target.target_low === null ? '' : numberText(target.target_low)
  const high = target.target_high === null ? '' : numberText(target.target_high)
  if (target.direction === 'between') return `${low} to ${high}`
  if (target.direction === 'over') return low
  return target.target_secondary === null ? high : `${high}/${numberText(target.target_secondary)}`
}

/** "under 100 mg/dL", "160 lb or less", "between 70 and 100 mg/dL". A weight is a number to get to, so it counts itself. */
export function targetText(goal: GoalAim): string {
  const unit = goal.measure === 'blood_pressure' ? '' : goalUnit(goal)
  if (goal.direction === 'between') return withUnit(`between ${numberText(goal.target_low ?? 0)} and ${numberText(goal.target_high ?? 0)}`, unit)
  const numbers = withUnit(targetNumbers(goal), unit)
  if (goal.measure === 'weight') return `${numbers} or ${goal.direction === 'under' ? 'less' : 'more'}`
  return `${goal.direction} ${numbers}`
}

/** The sentence a goal is known by: "Get under 100 mg/dL", "Get to 160 lb by 2027-06-01", "Stay under 130/80". */
export function aimText(goal: Goal): string {
  if (goal.progress.aim === 'keep') return `Stay ${goal.measure === 'weight' && goal.direction !== 'between' ? 'at ' : ''}${targetText(goal)}`
  const get = goal.measure === 'weight' && goal.direction !== 'between'
    ? `Get to ${withUnit(targetNumbers(goal), goalUnit(goal))}`
    : `Get ${targetText(goal)}`
  return goal.target_date ? `${get} by ${formatDate(goal.target_date)}` : get
}

export function setByText(goal: Pick<Goal, 'clinician_name' | 'set_on'>): string {
  return goal.clinician_name ? `Set with ${goal.clinician_name} on ${formatDate(goal.set_on)}` : `Personal goal, set ${formatDate(goal.set_on)}`
}

const RECHECK_TEXT: Record<Recheck, string> = {
  week: 'Every week',
  month: 'Every month',
  '3_months': 'Every 3 months',
  '6_months': 'Every 6 months',
  year: 'Every year',
}
export const RECHECK_OPTIONS: { value: Recheck | '', label: string }[] = [
  { value: '', label: 'No reminder' },
  ...RECHECKS.map((value) => ({ value, label: RECHECK_TEXT[value] })),
]

/** How far a pair of numbers still has to go: "18 to go", or each number of a blood pressure that is over. */
function gapText(goal: Pick<Goal, 'measure'>, gap: { primary: number | null, secondary: number | null } | null): string {
  if (goal.measure === 'blood_pressure' || gap?.primary == null || gap.primary === 0) return 'Not there yet'
  return `${numberText(gap.primary)} to go`
}

function changeText(progress: Goal['progress']): string {
  const { change, latest, baseline } = progress
  if (change === null || change.primary === null) {
    return latest !== null && baseline !== null && latest.type === baseline.type && latest.id === baseline.id ? 'This is the starting point' : ''
  }
  const one = (value: number): string => (value === 0 ? 'no change' : `${value < 0 ? 'down' : 'up'} ${numberText(Math.abs(value))}`)
  const text = change.secondary === null
    ? one(change.primary)
    : change.primary === 0 && change.secondary === 0 ? one(0) : `top ${one(change.primary)}, bottom ${one(change.secondary)}`
  return `${text.charAt(0).toUpperCase()}${text.slice(1)} since the goal was set`
}

function blockedText(goal: Goal): string {
  const { blocked } = goal.progress
  if (blocked === null) return ''
  const latest = blocked.type === 'lab' ? 'Latest result' : 'Latest reading'
  switch (blocked.problem) {
    case 'other_unit': return `${latest} is in ${displayUnits(blocked.unit) || 'another unit'}, the goal is in ${goalUnit(goal) || 'no unit'}`
    case 'no_unit': return `${latest} has no unit`
    case 'incomplete': return `${latest} does not give both numbers`
    case 'limit': return `${latest} is only a limit, ${withUnit(blocked.written ?? '', goalUnit(goal))}`
    case 'not_numeric': return blocked.written ? `${latest} is “${blocked.written}”, not a number` : `${latest} is not a number`
  }
}

export interface GoalStanding {
  tone: StatusTone
  label: string
  detail: string
}

/** What a goal's readings say now, as a status and a line under it. */
export function goalStanding(goal: Goal): GoalStanding {
  const { progress } = goal
  switch (progress.state) {
    case 'finished': return { tone: progress.reached_on ? 'success' : 'neutral', label: 'Finished', detail: endedText(goal) }
    case 'paused': return { tone: 'neutral', label: 'Paused', detail: 'Readings are still saved' }
    case 'not_comparable': return { tone: 'neutral', label: 'Can’t compare', detail: blockedText(goal) }
    case 'no_readings': return { tone: 'neutral', label: 'No readings yet', detail: 'Your first reading is the starting point' }
    case 'stale': return { tone: 'neutral', label: `No reading since ${formatDate(progress.latest?.at)}`, detail: changeText(progress) || (goal.measure === 'lab' ? 'The next result you add will count' : 'Add a reading') }
    case 'reached': return { tone: 'success', label: `Reached on ${formatDate(progress.reached_on)}`, detail: 'Finish it, keep it going, or set a new target' }
    case 'on_target': return { tone: 'success', label: 'On target', detail: progress.streak > 1 ? `Last ${progress.streak} readings ${targetText(goal)}` : `Latest reading ${targetText(goal)}` }
    case 'not_yet': return { tone: 'primary', label: gapText(goal, progress.gap), detail: changeText(progress) }
  }
}

/** How a finished goal ended: "Reached 174 lb on 2026-07-17", "Ended at 168 lb". */
export function endedText(goal: Goal): string {
  const { reached_on: reachedOn, latest } = goal.progress
  if (reachedOn !== null) {
    const reading = goal.readings.find((candidate) => candidate.at.startsWith(reachedOn) && meetsTarget(goal, candidate))
    return `Reached ${reading ? `${readingText(goal, reading)} ` : ''}on ${formatDate(reachedOn)}`
  }
  if (latest === null) return 'Ended with no readings'
  return `Ended at ${readingText(goal, latest)}`
}

/**
 * Whether a measurement meets a target, for a goal still being typed. The server's
 * PhrGoalProgress::meets() is the rule for every saved one; a limit is left to it (null).
 */
export function meetsTarget(goal: GoalAim, reading: Pick<GoalReading, 'value' | 'secondary' | 'comparator'>): boolean | null {
  if (reading.value === null || reading.comparator !== null) return null
  const under = (value: number, target: number | null, counts: boolean): boolean => target === null || (counts ? value <= target : value < target)
  if (goal.measure === 'blood_pressure') {
    if (reading.secondary === null) return null
    return under(reading.value, goal.target_high, false) && under(reading.secondary, goal.target_secondary, false)
  }
  const counts = goal.measure === 'weight' || goal.direction === 'between'
  return under(reading.value, goal.target_high, counts) && under(-reading.value, goal.target_low === null ? null : -goal.target_low, counts)
}

/** How far a goal still being typed is from the newest number. */
export function previewText(goal: GoalAim, latest: GoalReading | null): string {
  if (latest === null || latest.value === null) return 'Your first reading is the starting point.'
  const met = meetsTarget(goal, latest)
  if (met === null) return 'The latest result is a limit, so the next one will tell.'
  if (met) return 'You’re already there. This goal will show whether you stay there.'
  if (goal.measure === 'blood_pressure') return 'Not there yet. Both numbers count.'
  const over = goal.target_high !== null && latest.value >= goal.target_high ? latest.value - goal.target_high : (goal.target_low ?? latest.value) - latest.value
  return over > 0 ? `${numberText(over)} to go` : 'Not there yet'
}

/** What a reading just saved means for its goal: said once, and one reading never as a verdict. */
export function savedText(goal: Goal): string {
  const { state, gap } = goal.progress
  if (state === 'reached') return `You reached your goal, ${targetText(goal)}.`
  if (state === 'on_target') return `That is ${targetText(goal)}.`
  if (state !== 'not_yet') return ''
  if (goal.measure === 'blood_pressure' || gap?.primary == null || gap.primary === 0) return `Not ${targetText(goal)}. One reading is only one reading.`
  return `${withUnit(numberText(gap.primary), goalUnit(goal))} to go to your goal, ${targetText(goal)}.`
}

/** Goals a person can log a reading for here: a lab result arrives with its report. */
export function canLog(goal: Goal): boolean {
  return goal.measure !== 'lab' && goal.status !== 'finished'
}
