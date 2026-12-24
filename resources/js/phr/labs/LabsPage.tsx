import { FlaskConical, Plus } from 'lucide-react'
import type { ComponentProps, FormEvent } from 'react'
import { useCallback, useEffect, useMemo, useState } from 'react'

import { RECORD_ONLY_BELOW_MEDIUM, RECORD_ONLY_BELOW_WIDE, type RecordColumn, RecordTable } from '@/components/record-list/RecordTable'
import { SkeletonBlock } from '@/components/record-list/Skeleton'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { fetchWrapper } from '@/fetchWrapper'
import { formatDate } from '@/lib/dateFormat'
import { displayUnits } from '@/lib/measureUnits'
import { recordChanged, useRecordChanges } from '@/phr/clinical/recordChanges'
import { type PhrReviewDecision, ReviewActions, ShowRejectedToggle } from '@/phr/clinical/review'
import { recordReviewDecision } from '@/phr/clinical/reviewDecision'
import { ReviewDot } from '@/phr/clinical/ReviewDot'
import { reviewStatusBadge, reviewStatusNeedsAttention } from '@/phr/clinical/ui'
import { EhiPendingBanner } from '@/phr/imports/ehi/EhiPendingBanner'
import { formatLabReferenceRange, formatLabValue, isNumericLabValue } from '@/phr/labs/formatLabResult'
import { flagClass, trendUnit, trendValue } from '@/phr/labs/labTrendFormat'
import { useKnownPatientCanManage } from '@/phr/patients/usePhrPatients'
import { reviewStateChanged } from '@/phr/review/reviewSummary'
import { errorMessage, numericPayload } from '@/phr/shared'
import { drillOpener, type PhrListPageProps } from '@/phr/shell/phrPages'
import { openRecordId } from '@/phr/shell/phrRoutes'
import {
  type PhrLabResult,
  type PhrLabResultFormData,
  PhrLabResultFormSchema,
  PhrLabResultResponseSchema,
  PhrLabResultsResponseSchema,
  type PhrLabTests,
  PhrLabTestsResponseSchema,
} from '@/phr/types'

const emptyForm: PhrLabResultFormData = {
  test_name: '',
  analyte: '',
  value: '',
  value_numeric: '',
  unit: '',
  result_datetime: '',
  range_min: '',
  range_max: '',
  abnormal_flag: '',
  notes: '',
  loinc_code: '',
}

interface LabeledInputProps extends Omit<ComponentProps<typeof Input>, 'onChange'> {
  label: string
  onChange: (value: string) => void
}

function LabeledInput({ label, onChange, ...props }: LabeledInputProps) {
  return (
    <label className="grid gap-1 text-sm font-medium text-foreground">
      {label}
      <Input {...props} onChange={(e) => onChange(e.target.value)} />
    </label>
  )
}

interface LabResultGroup {
  key: string
  title: string
  results: PhrLabResult[]
  showPanelColumn: boolean
}

/** A common panel by what it is, whatever each lab calls it; any other by its own name. */
function panelName(result: PhrLabResult): string | null {
  const trimmed = result.panel_group ?? result.test_name?.trim()

  return trimmed ? trimmed : null
}

function groupLabResults(results: PhrLabResult[]): LabResultGroup[] {
  const panelCounts = new Map<string, number>()

  for (const result of results) {
    const name = panelName(result)

    if (name === null) {
      continue
    }

    panelCounts.set(name, (panelCounts.get(name) ?? 0) + 1)
  }

  const groupsByKey = new Map<string, LabResultGroup>()

  for (const result of results) {
    const name = panelName(result)
    const isPanel = name !== null && (panelCounts.get(name) ?? 0) > 1
    const key = isPanel ? `panel:${name}` : 'other'

    let group = groupsByKey.get(key)
    if (group === undefined) {
      group = {
        key,
        title: isPanel ? (name as string) : 'Other',
        results: [],
        showPanelColumn: !isPanel,
      }
      groupsByKey.set(key, group)
    }

    group.results.push(result)
  }

  return Array.from(groupsByKey.values())
}

interface LabResultsTableProps {
  label: string
  loading?: boolean
  results: PhrLabResult[]
  showPanelColumn: boolean
  onDrill: PhrListPageProps['onDrill']
  openRowId: string | null
  canManage: boolean
  reviewingId: number | null
  onReview: (result: PhrLabResult, decision: PhrReviewDecision) => void
}

const HEAD = 'px-3 py-2 font-medium text-muted-foreground'

function LabResultsTable({ label, loading = false, results, showPanelColumn, onDrill, openRowId, canManage, reviewingId, onReview }: LabResultsTableProps) {
  const columns: RecordColumn<PhrLabResult>[] = [
    {
      id: 'analyte',
      header: 'Analyte',
      headerClassName: HEAD,
      className: 'px-3 py-2 font-medium text-foreground',
      cell: (result) => (
        <div className="flex min-w-0 items-start gap-2 wrap-anywhere">
          <span className={`shrink-0 pt-1.5 ${RECORD_ONLY_BELOW_WIDE}`}><ReviewDot status={result.review_status} /></span>
          <div className="min-w-0">
            <div>{result.analyte ?? '—'}</div>
            {showPanelColumn && result.test_name && <div className={`mt-0.5 text-xs font-normal text-muted-foreground ${RECORD_ONLY_BELOW_WIDE}`}>{result.test_name}</div>}
            <div className={`mt-0.5 flex flex-wrap gap-x-2 text-xs font-normal text-muted-foreground ${RECORD_ONLY_BELOW_MEDIUM}`}>
              <span className={flagClass(result.abnormal_flag)}>{formatLabValue(result) ?? '—'} {displayUnits(result.unit)} {result.abnormal_flag !== 'N' ? result.abnormal_flag : ''}</span>
              <span>{formatDate(result.result_datetime ?? result.collection_datetime) || 'No date'}</span>
            </div>
          </div>
        </div>
      ),
    },
    ...(showPanelColumn ? [{
      id: 'panel',
      showFrom: 'wide' as const,
      header: 'Panel',
      headerClassName: HEAD,
      className: 'px-3 py-2 text-muted-foreground',
      cell: (result: PhrLabResult) => result.test_name ?? '—',
    }] : []),
    {
      id: 'value',
      showFrom: 'medium',
      header: 'Value',
      headerClassName: HEAD,
      numeric: isNumericLabValue,
      className: 'px-3 py-2 wrap-anywhere',
      cell: (result) => (
        <span className={flagClass(result.abnormal_flag)}>
          {formatLabValue(result) ?? '—'}
          {result.unit && <span className="ml-1 text-xs text-muted-foreground">{displayUnits(result.unit)}</span>}
        </span>
      ),
    },
    { id: 'range', header: 'Range', showFrom: 'wide', headerClassName: HEAD, className: 'px-3 py-2 text-muted-foreground', cell: (result) => formatLabReferenceRange(result) ?? '—' },
    {
      id: 'flag',
      showFrom: 'medium',
      header: 'Flag',
      headerClassName: `${HEAD} text-center`,
      fit: true,
      className: 'px-3 py-2 text-center font-semibold',
      cell: (result) => <span className={flagClass(result.abnormal_flag)}>{result.abnormal_flag && result.abnormal_flag !== 'N' ? result.abnormal_flag : ''}</span>,
    },
    {
      id: 'date',
      showFrom: 'medium',
      header: 'Date',
      fit: true,
      headerClassName: HEAD,
      className: 'px-3 py-2 text-muted-foreground',
      cell: (result) => formatDate(result.result_datetime ?? result.collection_datetime) || '—',
    },
    {
      id: 'review',
      showFrom: 'wide',
      header: 'Review',
      showWhenAnyRow: (result) => reviewStatusNeedsAttention(result.review_status),
      fit: true,
      headerClassName: HEAD,
      className: 'px-3 py-2',
      cell: (result) => (
        <div className="flex items-center gap-2">
          {reviewStatusBadge(result.review_status)}
          {canManage && (
            <ReviewActions
              status={result.review_status}
              label={result.analyte ?? result.test_name ?? 'lab result'}
              busy={reviewingId === result.id}
              onReview={(decision) => onReview(result, decision)}
            />
          )}
        </div>
      ),
    },
  ]

  return (
    <RecordTable
      label={label}
      loading={loading}
      rows={results}
      rowId={(result) => String(result.id)}
      columns={columns}
      openRowId={openRowId}
      onOpen={drillOpener(onDrill, (result: PhrLabResult) => ({ id: 'lab-panel-detail', instance: String(result.id) }))}
      tableClassName="w-full text-sm"
      headClassName="border-b border-border bg-muted/40"
      rowClassName="border-b border-border last:border-0 hover:bg-muted/20"
    />
  )
}

interface AddLabFormProps {
  patientId: number
  onAdded: (result: PhrLabResult) => void
}

function AddLabForm({ patientId, onAdded }: AddLabFormProps) {
  const [form, setForm] = useState<PhrLabResultFormData>(emptyForm)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [open, setOpen] = useState(false)

  async function handleSubmit(e: FormEvent<HTMLFormElement>): Promise<void> {
    e.preventDefault()
    setError(null)
    const parsed = PhrLabResultFormSchema.safeParse(form)
    if (!parsed.success) {
      setError(parsed.error.issues[0]?.message ?? 'Invalid input.')
      return
    }
    setBusy(true)
    try {
      const raw: unknown = await fetchWrapper.post(
        `/api/phr/patients/${patientId}/lab-results`,
        numericPayload(parsed.data, ['value_numeric', 'range_min', 'range_max']),
      )
      onAdded(PhrLabResultResponseSchema.parse(raw).lab_result)
      void reviewStateChanged(patientId)
      setForm(emptyForm)
      setOpen(false)
    } catch (err) {
      setError(errorMessage(err))
    } finally {
      setBusy(false)
    }
  }

  if (!open) {
    return (
      <Button size="sm" variant="outline" onClick={() => setOpen(true)}>
        <Plus className="size-4" />
        Add Lab Result
      </Button>
    )
  }

  return (
    <div className="rounded-lg border border-border bg-card p-4">
      <h3 className="mb-3 text-sm font-semibold text-card-foreground">Add Lab Result</h3>
      <form onSubmit={(e) => void handleSubmit(e)}>
        <div className="grid gap-3 sm:grid-cols-2">
          <LabeledInput label="Panel / Test Name" value={form.test_name ?? ''} onChange={(v) => setForm({ ...form, test_name: v })} />
          <LabeledInput label="Analyte *" value={form.analyte} onChange={(v) => setForm({ ...form, analyte: v })} required />
          <LabeledInput label="Value" value={form.value ?? ''} onChange={(v) => setForm({ ...form, value: v })} />
          <LabeledInput label="Value (Numeric)" inputMode="decimal" value={form.value_numeric ?? ''} onChange={(v) => setForm({ ...form, value_numeric: v })} />
          <LabeledInput label="Unit" value={form.unit ?? ''} onChange={(v) => setForm({ ...form, unit: v })} />
          <LabeledInput label="Result Date/Time" type="datetime-local" value={form.result_datetime ?? ''} onChange={(v) => setForm({ ...form, result_datetime: v })} />
          <LabeledInput label="Range Min" inputMode="decimal" value={form.range_min ?? ''} onChange={(v) => setForm({ ...form, range_min: v })} />
          <LabeledInput label="Range Max" inputMode="decimal" value={form.range_max ?? ''} onChange={(v) => setForm({ ...form, range_max: v })} />
          <LabeledInput label="LOINC Code (if the report prints one)" value={form.loinc_code ?? ''} onChange={(v) => setForm({ ...form, loinc_code: v })} />
          <LabeledInput label="Abnormal Flag (H/L/HH/LL/C)" value={form.abnormal_flag ?? ''} onChange={(v) => setForm({ ...form, abnormal_flag: v })} />
        </div>
        {error && <p className="mt-2 text-sm text-destructive">{error}</p>}
        <div className="mt-4 flex gap-2">
          <Button type="submit" size="sm" disabled={busy}>
            {busy ? 'Adding…' : 'Add'}
          </Button>
          <Button type="button" variant="outline" size="sm" onClick={() => setOpen(false)} disabled={busy}>
            Cancel
          </Button>
        </div>
      </form>
    </div>
  )
}

/**
 * The way in to trends: the common panels the patient has results in, and every test, which PHR
 * keeps together across labs. A test it does not recognize is listed too, by its own name.
 */
function LabTrends({ patientId, onDrill, version }: { patientId: number, onDrill: NonNullable<PhrListPageProps['onDrill']>, version: number }) {
  const [data, setData] = useState<PhrLabTests | null>(null)

  useEffect(() => {
    let active = true
    // Without it the page is still whole, so a failure only leaves this out.
    fetchWrapper.get(`/api/phr/patients/${patientId}/lab-trends`).then(
      (raw: unknown) => { if (active) setData(PhrLabTestsResponseSchema.parse(raw)) },
    ).catch(() => { if (active) setData(null) })
    return () => { active = false }
  }, [patientId, version])

  if (!data || data.tests.length + data.unmatched.length === 0) return null

  const label = (name: string, unit: string | null, count: number, latest: PhrLabTests['tests'][number]['latest']): string =>
    `${name}: ${[trendValue(latest), latest.value === null ? '' : trendUnit(unit)].filter(Boolean).join(' ')} (${count})`

  return (
    <section aria-label="Lab trends" className="mb-6 flex flex-wrap items-center gap-2 rounded-lg border border-border bg-card p-3">
      <h2 className="mr-1 text-sm font-semibold text-foreground">Over time</h2>
      {data.panels.map((panel) => (
        <Button key={panel.key} type="button" size="sm" variant="outline" title={panel.title} onClick={() => onDrill({ id: 'lab-panel-history', instance: panel.key })}>{panel.name}</Button>
      ))}
      <select
        aria-label="See one test over time"
        className="h-8 min-w-0 max-w-full rounded-md border border-input bg-background px-2 text-sm text-foreground"
        value=""
        onChange={(event) => { if (event.target.value) onDrill({ id: 'lab-trend', instance: event.target.value }) }}
      >
        <option value="">One test…</option>
        {data.tests.length > 0 && (
          <optgroup label="Same test from every lab">
            {data.tests.map((test) => <option key={test.key} value={test.key}>{label(test.name, test.unit, test.count, test.latest)}</option>)}
          </optgroup>
        )}
        {data.unmatched.length > 0 && (
          <optgroup label="Not recognized, by exact name">
            {data.unmatched.map((test) => <option key={test.latest.result_id} value={String(test.latest.result_id)}>{label(test.name, test.unit, test.count, test.latest)}</option>)}
          </optgroup>
        )}
      </select>
    </section>
  )
}

export default function LabsPage({ patientId, onDrill, openRecord }: PhrListPageProps) {
  const [results, setResults] = useState<PhrLabResult[]>([])
  const knownCanManage = useKnownPatientCanManage(patientId)
  const [canManage, setCanManage] = useState(knownCanManage)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [search, setSearch] = useState('')
  const [flagFilter, setFlagFilter] = useState<'all' | 'abnormal'>('all')
  const [sortDir, setSortDir] = useState<'desc' | 'asc'>('desc')
  const [showRejected, setShowRejected] = useState(false)
  const [reviewingId, setReviewingId] = useState<number | null>(null)
  /** Counts what may have changed the trends: a load, an added result, a review. */
  const [loads, setLoads] = useState(0)

  const load = useCallback(async () => {
    setBusy(true)
    setError(null)
    try {
      const rawLabs = await fetchWrapper.get(
        showRejected
          ? `/api/phr/patients/${patientId}/lab-results?include_rejected=1`
          : `/api/phr/patients/${patientId}/lab-results`,
      )
      const parsed = PhrLabResultsResponseSchema.parse(rawLabs)
      setResults(parsed.lab_results)
      setLoads((count) => count + 1)
      setCanManage(parsed.can_manage)
    } catch (err) {
      setError(errorMessage(err))
    } finally {
      setBusy(false)
    }
  }, [patientId, showRejected])

  useEffect(() => {
    void load()
  }, [load])
  useRecordChanges('lab-results', patientId, 'detail', () => void load())

  async function reviewResult(result: PhrLabResult, decision: PhrReviewDecision): Promise<void> {
    setReviewingId(result.id)
    setError(null)
    try {
      const raw: unknown = await recordReviewDecision(`/api/phr/patients/${patientId}/lab-results/${result.id}`, decision)
      const updated = PhrLabResultResponseSchema.parse(raw).lab_result
      recordChanged({ resource: 'lab-results', patientId, recordId: result.id, origin: 'list' })
      setLoads((count) => count + 1)
      if (decision === 'rejected' && !showRejected) {
        setResults((prev) => prev.filter((r) => r.id !== updated.id))
      } else {
        setResults((prev) => prev.map((r) => (r.id === updated.id ? updated : r)))
      }
    } catch (err) {
      setError(errorMessage(err))
    } finally {
      setReviewingId(null)
    }
  }

  const filtered = useMemo(() => {
    let list = results
    if (flagFilter === 'abnormal') {
      list = list.filter((r) => r.abnormal_flag && r.abnormal_flag !== 'N')
    }
    if (search.trim()) {
      const q = search.toLowerCase()
      list = list.filter(
        (r) =>
          r.analyte?.toLowerCase().includes(q) ||
          r.test_name?.toLowerCase().includes(q),
      )
    }
    list = [...list].sort((a, b) => {
      const da = a.result_datetime ?? a.collection_datetime ?? ''
      const db = b.result_datetime ?? b.collection_datetime ?? ''
      return sortDir === 'desc' ? db.localeCompare(da) : da.localeCompare(db)
    })
    return list
  }, [results, search, flagFilter, sortDir])

  const groupedResults = useMemo(() => groupLabResults(filtered), [filtered])

  const abnormalCount = useMemo(
    () => results.filter((r) => r.abnormal_flag && r.abnormal_flag !== 'N').length,
    [results],
  )

  return (
    <div>
      <div className="mb-6 flex items-center justify-between gap-4">
        <div>
          <h1 className="flex items-center gap-2 text-2xl font-semibold text-foreground">
            <FlaskConical className="size-6 text-primary" />
            Labs
          </h1>
          {results.length > 0 && (
            <p className="mt-1 text-sm text-muted-foreground">
              {results.length} result{results.length === 1 ? '' : 's'}
              {abnormalCount > 0 && (
                <span className="ml-2 text-orange-600 dark:text-orange-400">
                  · {abnormalCount} abnormal
                </span>
              )}
            </p>
          )}
        </div>
      </div>

      <EhiPendingBanner patientId={patientId} mapping="lab_result" className="mb-4" />

      {onDrill && loads > 0 && <LabTrends patientId={patientId} onDrill={onDrill} version={loads} />}

      {error && (
        <div className="mb-4 rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">
          {error}
        </div>
      )}

      {canManage && (
        <div className="mb-6">
          <AddLabForm patientId={patientId} onAdded={(r) => { setResults((prev) => [r, ...prev]); setLoads((count) => count + 1) }} />
        </div>
      )}

      <div className="mb-4 flex flex-wrap gap-3">
        <Input
          placeholder="Search analyte or panel…"
          aria-label="Search analyte or panel"
          data-record-list-filter=""
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          className="max-w-xs"
        />
        <div className="flex items-center gap-2">
          <Button
            variant={flagFilter === 'all' ? 'default' : 'outline'}
            size="sm"
            onClick={() => setFlagFilter('all')}
          >
            All
          </Button>
          <Button
            variant={flagFilter === 'abnormal' ? 'default' : 'outline'}
            size="sm"
            onClick={() => setFlagFilter('abnormal')}
          >
            Abnormal only
          </Button>
          <ShowRejectedToggle showRejected={showRejected} onChange={setShowRejected} disabled={busy} />
        </div>
        <Button
          variant="ghost"
          size="sm"
          onClick={() => setSortDir((d) => (d === 'desc' ? 'asc' : 'desc'))}
        >
          Date {sortDir === 'desc' ? '↓' : '↑'}
        </Button>
      </div>

      {busy && results.length === 0 && (
        <section aria-label="Lab results" className="overflow-hidden rounded-lg border border-border bg-card">
          <div className="border-b border-border bg-muted/30 px-3 py-2"><SkeletonBlock className="w-48 text-sm" /></div>
          <LabResultsTable
            label="Lab results"
            loading
            results={[]}
            showPanelColumn
            onDrill={onDrill}
            openRowId={null}
            canManage={canManage}
            reviewingId={null}
            onReview={() => undefined}
          />
        </section>
      )}

      {!busy && filtered.length === 0 && (
        <div className="rounded-lg border border-dashed border-border py-12 text-center text-sm text-muted-foreground">
          {results.length === 0 ? 'No lab results recorded.' : 'No results match the current filter.'}
        </div>
      )}

      {filtered.length > 0 && (
        <div className="space-y-4">
          {groupedResults.map((group) => (
            <section
              key={group.key}
              aria-label={`${group.title} lab results`}
              className="overflow-hidden rounded-lg border border-border bg-card"
            >
              <div className="flex items-center justify-between gap-3 border-b border-border bg-muted/30 px-3 py-2">
                <h2 className="text-sm font-semibold text-foreground">{group.title}</h2>
                <span className="text-xs text-muted-foreground">
                  {group.results.length} result{group.results.length === 1 ? '' : 's'}
                </span>
              </div>
              <LabResultsTable
                label={group.title}
                results={group.results}
                showPanelColumn={group.showPanelColumn}
                onDrill={onDrill}
                openRowId={openRecordId(openRecord, 'lab-panel-detail')}
                canManage={canManage}
                reviewingId={reviewingId}
                onReview={(result, decision) => void reviewResult(result, decision)}
              />
            </section>
          ))}
        </div>
      )}
    </div>
  )
}
