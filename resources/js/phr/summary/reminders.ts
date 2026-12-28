import { z } from 'zod'

import { fetchWrapper } from '@/fetchWrapper'
import { GoalSchema } from '@/phr/goals/goals'

/**
 * The Upcoming items of a patient (#491), computed by the server from the record on every read:
 * a refill, when an active medication's most recent fill states a days' supply, and a recheck,
 * when a goal in progress asked to be measured again. A person who can edit the patient snoozes an item until a date or dismisses it; that is kept per
 * patient and never changes the record.
 */
const sharedFields = {
  key: z.string(),
  title: z.string(),
  due_on: z.string(),
  remind_on: z.string(),
  due_in_days: z.number(),
  status: z.enum(['upcoming', 'due', 'overdue']),
  state: z.enum(['open', 'snoozed', 'dismissed']),
  snoozed_until: z.string().nullable(),
}

const RefillSchema = z.object({
  ...sharedFields,
  kind: z.literal('refill'),
  medication: z.object({ id: z.number(), name: z.string() }),
  fill: z.object({ id: z.number(), filled_on: z.string(), days_supply: z.number(), pharmacy_name: z.string().nullable() }),
})

const RecheckSchema = z.object({
  ...sharedFields,
  kind: z.literal('recheck'),
  goal: GoalSchema.pick({ id: true, name: true, measure: true, unit: true, direction: true, target_low: true, target_high: true, target_secondary: true }),
})

export const ReminderSchema = z.discriminatedUnion('kind', [RefillSchema, RecheckSchema])
export type Reminder = z.infer<typeof ReminderSchema>

const RemindersResponseSchema = z.object({
  reminders: z.array(ReminderSchema),
  hidden_count: z.number(),
  as_of: z.string(),
  refill_lead_days: z.number(),
  can_manage: z.boolean(),
})
export type RemindersResponse = z.infer<typeof RemindersResponseSchema>

const ReminderResponseSchema = z.object({ reminder: ReminderSchema })

function remindersUrl(patientId: number): string {
  return `/api/phr/patients/${patientId}/reminders`
}

function reminderUrl(patientId: number, key: string): string {
  return `${remindersUrl(patientId)}/${encodeURIComponent(key)}`
}

export async function getReminders(patientId: number, includeHidden = false): Promise<RemindersResponse> {
  const url = includeHidden ? `${remindersUrl(patientId)}?include_hidden=1` : remindersUrl(patientId)
  return RemindersResponseSchema.parse(await fetchWrapper.get(url))
}

export async function snoozeReminder(patientId: number, key: string, until: string): Promise<Reminder> {
  return ReminderResponseSchema.parse(await fetchWrapper.put(reminderUrl(patientId, key), { status: 'snoozed', snoozed_until: until })).reminder
}

export async function dismissReminder(patientId: number, key: string): Promise<Reminder> {
  return ReminderResponseSchema.parse(await fetchWrapper.put(reminderUrl(patientId, key), { status: 'dismissed' })).reminder
}

/** Shows a snoozed or dismissed item again. */
export async function restoreReminder(patientId: number, key: string): Promise<Reminder> {
  return ReminderResponseSchema.parse(await fetchWrapper.delete(reminderUrl(patientId, key), {})).reminder
}

/** A calendar date `days` after `date` (both YYYY-MM-DD), counted in UTC so no timezone moves it. */
export function addDays(date: string, days: number): string {
  const [year, month, day] = date.split('-').map(Number)
  const shifted = new Date(Date.UTC(year ?? 1970, (month ?? 1) - 1, day ?? 1) + days * 86_400_000)
  return shifted.toISOString().slice(0, 10)
}

/** When the item is due, in words: "in 5 days", "today", "3 days ago". */
export function dueWhen(reminder: Reminder): string {
  const days = reminder.due_in_days
  if (days === 0) return 'today'
  if (days === 1) return 'tomorrow'
  if (days === -1) return 'yesterday'
  return days > 0 ? `in ${days} days` : `${-days} days ago`
}
