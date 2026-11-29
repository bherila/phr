import { AppWindow, History, RotateCcw, Trash2, User } from 'lucide-react'
import type { ReactElement } from 'react'
import { useCallback, useEffect, useState } from 'react'

import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { formatInstant } from '@/lib/dateFormat'
import { errorMessage } from '@/phr/shared'
import type { PhrListPageProps } from '@/phr/shell/phrPages'

import {
  actionLabel,
  type AppChange,
  type AppChangesResponse,
  blockedReason,
  type DeletedRecord,
  type DeletedRecordsResponse,
  listAppChanges,
  listDeletedRecords,
  recordUrl,
  resourceTypeLabel,
  restoreRecord,
} from './historyApi'

type HistoryTab = 'changes' | 'deleted'

const SELECT_CLASS = 'flex h-9 w-full rounded-md border border-input bg-transparent px-2 text-sm shadow-xs max-md:h-11'

function appName(name: string | null): string {
  return name?.trim() || 'Unnamed app'
}

/**
 * A patient's History (#468): what connected apps changed, record by record, and every
 * deleted record, each with a Restore. A restored record comes back pending review.
 */
export default function HistoryPage({ patientId }: PhrListPageProps): ReactElement {
  const [tab, setTab] = useState<HistoryTab>('changes')
  const [notice, setNotice] = useState<string | null>(null)

  return (
    <div className="flex flex-col gap-4">
      <div>
        <h1 className="flex items-center gap-2 text-2xl font-semibold text-foreground">
          <History className="size-6 text-primary" />
          History
        </h1>
        <p className="mt-1 text-sm text-muted-foreground">What connected apps changed, and the records deleted from this patient. A restored record comes back waiting for review.</p>
      </div>
      <div role="tablist" aria-label="History" className="flex shrink-0 gap-2 overflow-x-auto border-b border-border">
        {([['changes', 'Changes by connected apps'], ['deleted', 'Deleted records']] as const).map(([id, label]) => (
          <Button
            key={id}
            type="button"
            role="tab"
            aria-selected={tab === id}
            variant={tab === id ? 'default' : 'ghost'}
            size="sm"
            className="rounded-b-none"
            onClick={() => {
              setTab(id)
              setNotice(null)
            }}
          >
            {label}
          </Button>
        ))}
      </div>
      {notice ? <p role="status" className="rounded-md border border-border bg-muted/40 px-3 py-2 text-sm text-foreground">{notice}</p> : null}
      {tab === 'changes'
        ? <AppChangesSection patientId={patientId} onRestored={setNotice} />
        : <DeletedRecordsSection patientId={patientId} onRestored={setNotice} />}
    </div>
  )
}

interface SectionProps {
  patientId: number
  onRestored: (message: string) => void
}

function restoredMessage(label: string, restoredWith: number): string {
  const extra = restoredWith === 0 ? '' : ` with ${restoredWith} related record${restoredWith === 1 ? '' : 's'}`
  return `${label} restored${extra}. It is waiting for review.`
}

function AppChangesSection({ patientId, onRestored }: SectionProps): ReactElement {
  const [clientId, setClientId] = useState('')
  const [action, setAction] = useState('')
  const [result, setResult] = useState<AppChangesResponse | null>(null)
  const [changes, setChanges] = useState<AppChange[]>([])
  const [error, setError] = useState<string | null>(null)
  const [loading, setLoading] = useState(true)
  const [restoring, setRestoring] = useState<number | null>(null)

  const load = useCallback(async (beforeId?: number) => {
    setLoading(true)
    setError(null)
    try {
      const next = await listAppChanges(patientId, {
        ...(clientId ? { clientId } : {}),
        ...(action ? { action } : {}),
        ...(beforeId !== undefined ? { beforeId } : {}),
      })
      setResult(next)
      setChanges((current) => (beforeId === undefined ? next.changes : [...current, ...next.changes]))
    } catch (caught) {
      setError(errorMessage(caught))
    } finally {
      setLoading(false)
    }
  }, [patientId, clientId, action])

  useEffect(() => {
    void load()
  }, [load])

  async function restore(change: AppChange): Promise<void> {
    if (change.record_id === null) return
    setRestoring(change.id)
    setError(null)
    try {
      const restored = await restoreRecord(patientId, change.resource_type, change.record_id, change.version)
      onRestored(restoredMessage(resourceTypeLabel(change.resource_type), restored.restored_with.length))
      await load()
    } catch (caught) {
      setError(errorMessage(caught))
    } finally {
      setRestoring(null)
    }
  }

  return (
    <section aria-label="Changes by connected apps" className="flex flex-col gap-3">
      <div className="flex flex-wrap gap-3">
        <label className="flex min-w-48 flex-col gap-1 text-sm text-foreground">
          App
          <select aria-label="Filter by app" className={SELECT_CLASS} value={clientId} onChange={(event) => setClientId(event.target.value)}>
            <option value="">All apps</option>
            {(result?.apps ?? []).map((app) => <option key={app.client_id} value={app.client_id}>{appName(app.name)}</option>)}
          </select>
        </label>
        <label className="flex min-w-48 flex-col gap-1 text-sm text-foreground">
          Action
          <select aria-label="Filter by action" className={SELECT_CLASS} value={action} onChange={(event) => setAction(event.target.value)}>
            <option value="">All actions</option>
            {(result?.actions ?? []).map((candidate) => <option key={candidate} value={candidate}>{actionLabel(candidate)}</option>)}
          </select>
        </label>
      </div>
      {error ? <p role="alert" className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">{error}</p> : null}
      {!loading && changes.length === 0 && !error
        ? <p className="text-sm text-muted-foreground">No connected app has changed this patient&apos;s records{clientId || action ? ' with these filters' : ''}.</p>
        : null}
      <ul className="flex flex-col gap-2" aria-label="Connected app changes">
        {changes.map((change) => {
          const url = change.action === 'deleted' && change.restorable ? null : recordUrl(patientId, change.resource_type, change.record_id)
          const label = `${resourceTypeLabel(change.resource_type)}${change.record_id === null ? '' : ` #${change.record_id}`}`
          return (
            <li key={change.id} className="flex flex-wrap items-center gap-3 rounded-lg border border-border bg-card px-4 py-3">
              <AppWindow className="size-4 shrink-0 text-muted-foreground" />
              <div className="min-w-0 flex-1">
                <p className="text-sm text-card-foreground">
                  <Badge variant="outline" className="mr-2">{actionLabel(change.action)}</Badge>
                  {url ? <a className="font-medium text-primary underline-offset-4 hover:underline" href={url}>{label}</a> : <span className="font-medium">{label}</span>}
                  {change.related_resource_type && change.related_record_id !== null
                    ? <span className="text-muted-foreground"> · {resourceTypeLabel(change.related_resource_type)} #{change.related_record_id}</span>
                    : null}
                </p>
                <p className="text-xs text-muted-foreground">
                  {appName(change.client_name)}
                  {change.acting_user_name ? ` for ${change.acting_user_name}` : ''}
                  {change.created_at ? ` · ${formatInstant(change.created_at)}` : ''}
                </p>
              </div>
              {change.restorable
                ? (
                    <Button type="button" size="sm" variant="outline" disabled={restoring !== null} onClick={() => void restore(change)} aria-label={`Restore ${label}`}>
                      <RotateCcw className="size-4" />
                      Restore
                    </Button>
                  )
                : null}
            </li>
          )
        })}
      </ul>
      {result?.next_before_id
        ? <Button type="button" variant="ghost" size="sm" className="self-start" disabled={loading} onClick={() => void load(result.next_before_id ?? undefined)}>Show older changes</Button>
        : null}
    </section>
  )
}

function DeletedRecordsSection({ patientId, onRestored }: SectionProps): ReactElement {
  const [result, setResult] = useState<DeletedRecordsResponse | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [loading, setLoading] = useState(true)
  const [restoring, setRestoring] = useState<string | null>(null)

  const load = useCallback(async () => {
    setLoading(true)
    setError(null)
    try {
      setResult(await listDeletedRecords(patientId))
    } catch (caught) {
      setError(errorMessage(caught))
    } finally {
      setLoading(false)
    }
  }, [patientId])

  useEffect(() => {
    void load()
  }, [load])

  async function restore(record: DeletedRecord): Promise<void> {
    const key = `${record.resource_type}:${record.id}`
    setRestoring(key)
    setError(null)
    try {
      const restored = await restoreRecord(patientId, record.resource_type, record.id, record.version)
      onRestored(restoredMessage(record.label ?? resourceTypeLabel(record.resource_type), restored.restored_with.length))
      await load()
    } catch (caught) {
      setError(errorMessage(caught))
    } finally {
      setRestoring(null)
    }
  }

  const records = result?.records ?? []

  return (
    <section aria-label="Deleted records" className="flex flex-col gap-3">
      {error ? <p role="alert" className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">{error}</p> : null}
      {result ? <p className="text-xs text-muted-foreground">{retentionNote(result.retention_days)}</p> : null}
      {!loading && records.length === 0 && !error ? <p className="text-sm text-muted-foreground">Nothing has been deleted from this patient.</p> : null}
      <ul className="flex flex-col gap-2" aria-label="Deleted records list">
        {records.map((record) => {
          const key = `${record.resource_type}:${record.id}`
          const blocked = blockedReason(record.blocked_reason)
          const title = record.label ?? `${resourceTypeLabel(record.resource_type)} #${record.id}`
          return (
            <li key={key} className="flex flex-wrap items-center gap-3 rounded-lg border border-border bg-card px-4 py-3">
              <Trash2 className="size-4 shrink-0 text-muted-foreground" />
              <div className="min-w-0 flex-1">
                <p className="text-sm text-card-foreground">
                  <Badge variant="outline" className="mr-2">{resourceTypeLabel(record.resource_type)}</Badge>
                  <span className="font-medium">{title}</span>
                </p>
                <p className="flex items-center gap-1 text-xs text-muted-foreground">
                  {record.deleted_by.kind === 'app' ? <AppWindow className="size-3" /> : <User className="size-3" />}
                  Deleted {formatInstant(record.deleted_at)} by {record.deleted_by.kind === 'app' ? appName(record.deleted_by.name) : 'a person in PHR'}
                  {record.entries_deleted_with ? ` · with ${record.entries_deleted_with} entr${record.entries_deleted_with === 1 ? 'y' : 'ies'}` : ''}
                </p>
                {record.purge_at && blocked === null ? <p className="text-xs text-muted-foreground">Removed for good {formatInstant(record.purge_at)} unless restored</p> : null}
                {blocked ? <p className="text-xs text-muted-foreground">{blocked}</p> : null}
              </div>
              <Button
                type="button"
                size="sm"
                variant="outline"
                disabled={blocked !== null || restoring !== null}
                onClick={() => void restore(record)}
                aria-label={`Restore ${title}`}
              >
                <RotateCcw className="size-4" />
                Restore
              </Button>
            </li>
          )
        })}
      </ul>
      {result?.truncated ? <p className="text-xs text-muted-foreground">Showing the {result.limit} most recently deleted records.</p> : null}
    </section>
  )
}

/** How long a deleted record can still be restored (#469). */
function retentionNote(days: number): string {
  return days > 0
    ? `Deleted records are kept for ${days} day${days === 1 ? '' : 's'}, then removed for good with their files.`
    : 'Deleted records are kept until you restore them.'
}
