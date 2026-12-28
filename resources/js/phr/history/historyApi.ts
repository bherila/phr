import { z } from 'zod'

import { fetchWrapper } from '@/fetchWrapper'
import { reviewStateChanged } from '@/phr/review/reviewSummary'
import { patientPageUrl, patientPath, phrViewUrl } from '@/phr/shell/phrRoutes'

/** What a connected app did to one record in one request (#468). */
export const AppChangeSchema = z.object({
  id: z.number(),
  resource_type: z.string(),
  record_id: z.number().nullable(),
  action: z.string(),
  related_resource_type: z.string().nullable(),
  related_record_id: z.number().nullable(),
  client_id: z.string(),
  client_name: z.string().nullable(),
  acting_user_name: z.string().nullable(),
  created_at: z.string().nullable(),
  restorable: z.boolean(),
  version: z.string().nullable(),
})
export type AppChange = z.infer<typeof AppChangeSchema>

export const AppChangesResponseSchema = z.object({
  changes: z.array(AppChangeSchema),
  apps: z.array(z.object({ client_id: z.string(), name: z.string().nullable() })),
  actions: z.array(z.string()),
  next_before_id: z.number().nullable(),
})
export type AppChangesResponse = z.infer<typeof AppChangesResponseSchema>

export const DeletedRecordSchema = z.object({
  resource_type: z.string(),
  id: z.number(),
  label: z.string().nullable(),
  deleted_at: z.string(),
  // When the record is removed for good (#469); null while deleted records are kept indefinitely.
  purge_at: z.string().nullable(),
  deleted_by: z.object({ kind: z.enum(['app', 'person']), name: z.string().nullable(), client_id: z.string().nullable() }),
  version: z.string(),
  health_log_id: z.number().nullable(),
  entries_deleted_with: z.number().nullable(),
  blocked_reason: z.string().nullable(),
})
export type DeletedRecord = z.infer<typeof DeletedRecordSchema>

export const DeletedRecordsResponseSchema = z.object({
  records: z.array(DeletedRecordSchema),
  truncated: z.boolean(),
  limit: z.number(),
  retention_days: z.number(),
})
export type DeletedRecordsResponse = z.infer<typeof DeletedRecordsResponseSchema>

export const RestoreResponseSchema = z.object({
  outcome: z.enum(['restored', 'unchanged']),
  resource_type: z.string(),
  id: z.number(),
  review_status: z.string().nullable().optional(),
  restored_with: z.array(z.object({ resource_type: z.string(), id: z.number() })),
})
export type RestoreResponse = z.infer<typeof RestoreResponseSchema>

/** A person opening the patient's records in PHR (#492); repeats within minutes are one event. */
export const AccessEventSchema = z.object({
  id: z.number(),
  user_id: z.number().nullable(),
  user_name: z.string().nullable(),
  kind: z.string(),
  resource_type: z.string().nullable(),
  resource_id: z.number().nullable(),
  occurred_at: z.string(),
})
export type AccessEvent = z.infer<typeof AccessEventSchema>

export const AccessEventsResponseSchema = z.object({
  events: z.array(AccessEventSchema),
  people: z.array(z.object({ user_id: z.number(), name: z.string().nullable() })),
  kinds: z.array(z.string()),
  next_before_id: z.number().nullable(),
  retention_days: z.number(),
})
export type AccessEventsResponse = z.infer<typeof AccessEventsResponseSchema>

export interface AccessEventFilters {
  userId?: number
  kind?: string
  /** A calendar day (YYYY-MM-DD), from its start where the viewer is. */
  fromDate?: string
  /** A calendar day (YYYY-MM-DD), through its end where the viewer is. */
  toDate?: string
  beforeId?: number
}

/** The instant a local calendar day starts, `days` later, as ISO 8601 for the server. */
function localDayStart(date: string, days = 0): string | null {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(date)
  if (!match) return null
  return new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]) + days).toISOString()
}

export async function listAccessEvents(patientId: number, filters: AccessEventFilters = {}): Promise<AccessEventsResponse> {
  const query = new URLSearchParams()
  if (filters.userId !== undefined) query.set('user_id', String(filters.userId))
  if (filters.kind) query.set('kind', filters.kind)
  const from = filters.fromDate ? localDayStart(filters.fromDate) : null
  if (from) query.set('from', from)
  const to = filters.toDate ? localDayStart(filters.toDate, 1) : null
  if (to) query.set('to', to)
  if (filters.beforeId !== undefined) query.set('before_id', String(filters.beforeId))
  const suffix = query.toString() === '' ? '' : `?${query.toString()}`
  const raw: unknown = await fetchWrapper.get(`/api/phr/patients/${patientId}/access-events${suffix}`)
  return AccessEventsResponseSchema.parse(raw)
}

const KIND_LABELS: Record<string, string> = {
  viewed: 'Viewed',
  downloaded: 'Opened or downloaded',
  exported: 'Exported',
  backed_up: 'Backed up',
}

export function accessKindLabel(kind: string): string {
  return KIND_LABELS[kind] ?? kind
}

export interface AppChangeFilters {
  clientId?: string
  action?: string
  beforeId?: number
}

export async function listAppChanges(patientId: number, filters: AppChangeFilters = {}): Promise<AppChangesResponse> {
  const query = new URLSearchParams()
  if (filters.clientId) query.set('client_id', filters.clientId)
  if (filters.action) query.set('action', filters.action)
  if (filters.beforeId !== undefined) query.set('before_id', String(filters.beforeId))
  const suffix = query.toString() === '' ? '' : `?${query.toString()}`
  const raw: unknown = await fetchWrapper.get(`/api/phr/patients/${patientId}/app-changes${suffix}`)
  return AppChangesResponseSchema.parse(raw)
}

export async function listDeletedRecords(patientId: number): Promise<DeletedRecordsResponse> {
  const raw: unknown = await fetchWrapper.get(`/api/phr/patients/${patientId}/deleted-records`)
  return DeletedRecordsResponseSchema.parse(raw)
}

/**
 * Bring a deleted record back. It returns pending review, so the patient's review counts
 * change: they are marked stale here, wherever the restore was started.
 */
export async function restoreRecord(patientId: number, resourceType: string, recordId: number, version: string | null): Promise<RestoreResponse> {
  const raw: unknown = await fetchWrapper.post(
    `/api/phr/patients/${patientId}/deleted-records/${encodeURIComponent(resourceType)}/${recordId}/restore`,
    version === null ? {} : { expected_version: version },
  )
  void reviewStateChanged(patientId)
  return RestoreResponseSchema.parse(raw)
}

const TYPE_LABELS: Record<string, [string, string]> = {
  allergies: ['Allergy', 'Allergies'],
  conditions: ['Condition', 'Conditions'],
  documents: ['Document', 'Documents'],
  eobs: ['EOB', 'EOBs'],
  episodes: ['Episode', 'Episodes'],
  goals: ['Goal', 'Goals'],
  'health-log-entries': ['Health log entry', 'Health log entries'],
  'health-logs': ['Health log', 'Health logs'],
  immunizations: ['Immunization', 'Immunizations'],
  'import-results': ['Import proposal', 'Import proposals'],
  'lab-results': ['Lab result', 'Lab results'],
  'medication-fills': ['Prescription fill', 'Prescription fills'],
  'medication-transitions': ['Medication transition', 'Medication transitions'],
  medications: ['Medication', 'Medications'],
  'office-visits': ['Visit', 'Visits'],
  procedures: ['Procedure', 'Procedures'],
  vitals: ['Vital', 'Vitals'],
  // What a person can open that is not a record of its own (#492).
  patient: ['Patient profile', 'Patient profile'],
  search: ['Search', 'Search'],
  review: ['Review', 'Review'],
  'dicom-studies': ['Imaging study', 'Imaging studies'],
  'dicom-series': ['Imaging series', 'Imaging series'],
  'respiratory-events': ['Respiratory events', 'Respiratory events'],
  reminders: ['Upcoming items', 'Upcoming items'],
  exports: ['Export', 'Exports'],
  'native-backups': ['Native backup', 'Native backups'],
}

export function resourceTypeLabel(type: string, plural = false): string {
  const labels = TYPE_LABELS[type]
  return labels ? labels[plural ? 1 : 0] : type
}

const ACTION_LABELS: Record<string, string> = {
  created: 'Added',
  updated: 'Changed',
  deleted: 'Deleted',
  restored: 'Restored',
  retracted: 'Withdrawn by its source',
  linked: 'Linked',
  unlinked: 'Unlinked',
  reviewed: 'Review decision',
  import_accepted: 'Import accepted',
  import_rejected: 'Import rejected',
}

export function actionLabel(action: string): string {
  return ACTION_LABELS[action] ?? action
}

/** Where a record of this type opens in PHR, when it has a place of its own. */
export function recordUrl(patientId: number, type: string, recordId: number | null): string | null {
  if (recordId === null) return null
  switch (type) {
    case 'allergies': return patientPageUrl(patientId, 'allergies', recordId)
    case 'goals': return patientPageUrl(patientId, 'goals', recordId)
    case 'conditions': return patientPageUrl(patientId, 'conditions', recordId)
    case 'immunizations': return patientPageUrl(patientId, 'immunizations', recordId)
    case 'procedures': return patientPageUrl(patientId, 'procedures', recordId)
    case 'medications': return patientPageUrl(patientId, 'medications', recordId)
    case 'medication-fills': return patientPageUrl(patientId, 'medication-fills', recordId)
    case 'office-visits': return patientPageUrl(patientId, 'office-visits', recordId)
    case 'vitals': return patientPageUrl(patientId, 'vitals', recordId)
    case 'documents': return patientPageUrl(patientId, 'documents', recordId)
    case 'episodes': return phrViewUrl({ kind: 'patient', patientId, page: 'office-visits', detail: { module: 'episode-detail', id: String(recordId) } })
    case 'lab-results': return patientPageUrl(patientId, 'labs')
    case 'medication-transitions': return patientPageUrl(patientId, 'office-visits')
    case 'health-logs':
    case 'health-log-entries': return patientPageUrl(patientId, 'health-log')
    case 'eobs': return `${patientPath(patientId)}/eobs/${recordId}`
    case 'import-results': return `/phr/imports?patient_id=${patientId}`
    default: return null
  }
}

const BLOCKED_REASONS: Record<string, string> = {
  parent_deleted: 'Its health log is deleted. Restore the log to bring it back.',
  purged: 'It was deleted longer ago than deleted records are kept, and is being removed for good.',
}

export function blockedReason(reason: string | null): string | null {
  return reason === null ? null : (BLOCKED_REASONS[reason] ?? 'This record cannot be restored.')
}
