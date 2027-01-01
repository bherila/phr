import { FlaskConical, Plus } from 'lucide-react'
import { useCallback, useEffect, useMemo, useRef, useState } from 'react'

import { SkeletonBlock } from '@/components/record-list/Skeleton'
import { SegmentedControl } from '@/components/SegmentedControl'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { fetchWrapper } from '@/fetchWrapper'
import { recordChanged, useRecordChanges } from '@/phr/clinical/recordChanges'
import { type PhrReviewDecision, ShowRejectedToggle } from '@/phr/clinical/review'
import { recordReviewDecision } from '@/phr/clinical/reviewDecision'
import { EhiPendingBanner } from '@/phr/imports/ehi/EhiPendingBanner'
import { AddLabDialog } from '@/phr/labs/AddLabDialog'
import { LabReports } from '@/phr/labs/LabReports'
import { LabResultsTable } from '@/phr/labs/LabResultsTable'
import { resultStanding } from '@/phr/labs/labStanding'
import { latestLabs, outOfRange } from '@/phr/labs/labTests'
import { LatestLabs, LatestLabsTable } from '@/phr/labs/LatestLabs'
import { useKnownPatientCanManage } from '@/phr/patients/usePhrPatients'
import { errorMessage } from '@/phr/shared'
import { replacePhrLocation } from '@/phr/shell/phrLocation'
import type { PhrListPageProps } from '@/phr/shell/phrPages'
import { openRecordId } from '@/phr/shell/phrRoutes'
import {
  type PhrLabResult,
  PhrLabResultResponseSchema,
  PhrLabResultsResponseSchema,
  type PhrLabTests,
  PhrLabTestsResponseSchema,
} from '@/phr/types'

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

/** How the page shows the same results: each test once, by the report it came on, or all of them. */
const VIEWS = [
  { value: 'latest', label: 'Latest' },
  { value: 'reports', label: 'By report' },
  { value: 'every', label: 'Every result' },
] as const
type LabView = typeof VIEWS[number]['value']

/** The view a link asked for, or the one Back returns to. */
function initialView(): LabView {
  const asked = new URLSearchParams(window.location.search).get('view')
  return VIEWS.find((view) => view.value === asked)?.value ?? 'latest'
}

function matches(query: string, ...names: (string | null | undefined)[]): boolean {
  const wanted = query.trim().toLowerCase()
  return wanted === '' || names.some((name) => name?.toLowerCase().includes(wanted))
}

export default function LabsPage({ patientId, onDrill, openRecord }: PhrListPageProps) {
  const [results, setResults] = useState<PhrLabResult[]>([])
  /** Each test's latest result: null until it loads, or where it could not. */
  const [tests, setTests] = useState<PhrLabTests | null>(null)
  const [testsFailed, setTestsFailed] = useState(false)
  const knownCanManage = useKnownPatientCanManage(patientId)
  const [canManage, setCanManage] = useState(knownCanManage)
  const [busy, setBusy] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [chosenView, setChosenView] = useState<LabView>(initialView)
  const [search, setSearch] = useState('')
  const [onlyOut, setOnlyOut] = useState(false)
  const [sortDir, setSortDir] = useState<'desc' | 'asc'>('desc')
  const [showRejected, setShowRejected] = useState(false)
  const [reviewingId, setReviewingId] = useState<number | null>(null)
  const [adding, setAdding] = useState(false)

  const latestLoad = useRef(0)
  const loadTests = useCallback(async () => {
    // Only the last request asked for counts: one from before a change may answer after it.
    const load = ++latestLoad.current
    try {
      const loaded = PhrLabTestsResponseSchema.parse(await fetchWrapper.get(`/api/phr/patients/${patientId}/lab-trends`))
      if (load !== latestLoad.current) return
      setTests(loaded)
      setTestsFailed(false)
    } catch {
      if (load !== latestLoad.current) return
      // Every result is still on the page, so it is shown instead.
      setTests(null)
      setTestsFailed(true)
    }
  }, [patientId])

  const loadResults = useCallback(async () => {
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
      setCanManage(parsed.can_manage)
    } catch (err) {
      setError(errorMessage(err))
    } finally {
      setBusy(false)
    }
  }, [patientId, showRejected])

  useEffect(() => { void loadResults() }, [loadResults])
  useEffect(() => { void loadTests() }, [loadTests])
  useRecordChanges('lab-results', patientId, 'detail', () => { void loadResults(); void loadTests() })

  async function reviewResult(result: PhrLabResult, decision: PhrReviewDecision): Promise<void> {
    setReviewingId(result.id)
    setError(null)
    try {
      const raw: unknown = await recordReviewDecision(`/api/phr/patients/${patientId}/lab-results/${result.id}`, decision)
      const updated = PhrLabResultResponseSchema.parse(raw).lab_result
      recordChanged({ resource: 'lab-results', patientId, recordId: result.id, origin: 'list' })
      void loadTests()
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

  // The address says which view is shown, so a reload or a shared link keeps it. Beside an open
  // result it is that result's, which has no view of its own; closing it puts the view back.
  const hasOpenRecord = openRecord !== undefined
  useEffect(() => {
    if (hasOpenRecord) return
    const url = new URL(window.location.href)
    if (chosenView === 'latest') url.searchParams.delete('view')
    else url.searchParams.set('view', chosenView)
    replacePhrLocation(`${url.pathname}${url.search}`)
  }, [chosenView, hasOpenRecord])

  const labs = useMemo(() => (tests === null ? [] : latestLabs(tests)), [tests])
  const outCount = useMemo(() => outOfRange(labs).length, [labs])
  const shownLabs = useMemo(() => labs.filter((lab) => matches(search, lab.name, lab.latest.source_name, lab.latest.panel)), [labs, search])
  const filtered = useMemo(() => results
    .filter((result) => (!onlyOut || resultStanding(result).state === 'out') && matches(search, result.analyte, result.test_name))
    .sort((a, b) => {
      const da = a.result_datetime ?? a.collection_datetime ?? ''
      const db = b.result_datetime ?? b.collection_datetime ?? ''
      return sortDir === 'desc' ? db.localeCompare(da) : da.localeCompare(db)
    }), [results, search, onlyOut, sortDir])
  const groupedResults = useMemo(() => groupLabResults(filtered), [filtered])

  const view: LabView = testsFailed && chosenView === 'latest' ? 'every' : chosenView
  const loading = view === 'latest' ? tests === null : busy && results.length === 0
  const nothing = view === 'latest' ? shownLabs.length === 0 : filtered.length === 0
  const table = {
    onDrill,
    openRowId: openRecordId(openRecord, 'lab-panel-detail'),
    canManage,
    reviewingId,
    onReview: (result: PhrLabResult, decision: PhrReviewDecision) => void reviewResult(result, decision),
  }

  return (
    <div>
      <div className="mb-4 flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 className="flex items-center gap-2 text-2xl font-semibold text-foreground">
            <FlaskConical className="size-6 text-primary" />
            Labs
          </h1>
          {results.length > 0 && (
            <p className="mt-1 text-sm text-muted-foreground">
              {results.length} result{results.length === 1 ? '' : 's'}
              {labs.length > 0 && ` · ${labs.length} test${labs.length === 1 ? '' : 's'}, ${outCount === 0 ? 'none' : outCount} out of range at the latest result`}
            </p>
          )}
        </div>
        <div className="flex flex-wrap items-center gap-2 max-sm:w-full">
          <SegmentedControl label="Show" options={VIEWS} value={view} onChange={setChosenView} />
          {canManage && (
            <Button size="sm" variant="outline" className="max-sm:h-11 max-sm:w-full" onClick={() => setAdding(true)}>
              <Plus className="size-4" />
              Add lab result
            </Button>
          )}
        </div>
      </div>

      <EhiPendingBanner patientId={patientId} mapping="lab_result" className="mb-4" />

      {error && (
        <div role="alert" className="mb-4 rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">
          {error}
        </div>
      )}
      {testsFailed && chosenView === 'latest' && results.length > 0 && (
        <p role="status" className="mb-4 text-sm text-muted-foreground">The latest result of each test could not be loaded, so every result is shown.</p>
      )}

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <Input
          placeholder="Search analyte or panel…"
          aria-label="Search analyte or panel"
          data-record-list-filter=""
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          className="max-w-xs"
        />
        {view !== 'latest' && (
          <>
            <Button variant={onlyOut ? 'default' : 'outline'} size="sm" className="max-sm:h-11" aria-pressed={onlyOut} onClick={() => setOnlyOut((current) => !current)}>
              Out of range only
            </Button>
            <ShowRejectedToggle showRejected={showRejected} onChange={setShowRejected} disabled={busy} />
          </>
        )}
        {view === 'every' && (
          <Button variant="ghost" size="sm" className="max-sm:h-11" onClick={() => setSortDir((d) => (d === 'desc' ? 'asc' : 'desc'))}>
            Date {sortDir === 'desc' ? '↓' : '↑'}
          </Button>
        )}
        {view === 'latest' && onDrill && tests !== null && tests.panels.length > 0 && (
          <section aria-label="Lab trends" className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
            Panels over time
            {tests.panels.map((panel) => (
              <Button key={panel.key} type="button" size="sm" variant="outline" className="max-sm:h-11" title={panel.title} onClick={() => onDrill({ id: 'lab-panel-history', instance: panel.key })}>{panel.name}</Button>
            ))}
          </section>
        )}
      </div>

      {loading && view === 'latest' && <LatestLabsTable label="Lab results" loading labs={[]} onDrill={onDrill} />}
      {loading && view !== 'latest' && (
        <section aria-label="Lab results" className="overflow-hidden rounded-lg border border-border bg-card">
          <div className="border-b border-border bg-muted/30 px-3 py-2"><SkeletonBlock className="w-48 text-sm" /></div>
          <LabResultsTable {...table} label="Lab results" loading results={[]} showPanelColumn openRowId={null} reviewingId={null} />
        </section>
      )}

      {!loading && nothing && !error && (
        <div className="rounded-lg border border-dashed border-border py-12 text-center text-sm text-muted-foreground">
          {(view === 'latest' ? labs.length : results.length) === 0 && !showRejected ? 'No lab results recorded.' : 'No results match the current filter.'}
        </div>
      )}

      {!loading && !nothing && view === 'latest' && <LatestLabs patientId={patientId} labs={shownLabs} onDrill={onDrill} />}
      {!loading && !nothing && view === 'reports' && <LabReports results={filtered} {...table} />}
      {!loading && !nothing && view === 'every' && (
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
              <LabResultsTable {...table} label={group.title} results={group.results} showPanelColumn={group.showPanelColumn} />
            </section>
          ))}
        </div>
      )}

      {adding && (
        <AddLabDialog
          patientId={patientId}
          onAdded={(result) => { setResults((prev) => [result, ...prev]); void loadTests() }}
          onClose={() => setAdding(false)}
        />
      )}
    </div>
  )
}
