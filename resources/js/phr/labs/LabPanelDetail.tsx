import { ChartLine } from 'lucide-react'
import { type FormEvent, useCallback, useEffect, useRef, useState } from 'react'
import { z } from 'zod'

import { RECORD_FIT_CLASS, RECORD_NUMERIC_CLASS } from '@/components/record-list/RecordTable'
import { DetailSkeleton } from '@/components/record-list/Skeleton'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { fetchWrapper } from '@/fetchWrapper'
import { formatDate } from '@/lib/dateFormat'
import { displayUnits } from '@/lib/measureUnits'
import { recordChanged, useRecordChanges } from '@/phr/clinical/recordChanges'
import { RecordReviewBar } from '@/phr/clinical/RecordDetailParts'
import type { PhrReviewDecision } from '@/phr/clinical/review'
import { recordReviewDecision } from '@/phr/clinical/reviewDecision'
import { reviewStatusBadge } from '@/phr/clinical/ui'
import { formatLabReferenceRange, formatLabValue, isNumericLabValue } from '@/phr/labs/formatLabResult'
import { flagClass } from '@/phr/labs/labTrendFormat'
import { reviewStateChanged } from '@/phr/review/reviewSummary'
import { errorMessage, fetchPhrDetail } from '@/phr/shared'
import type { PhrDetailPageProps } from '@/phr/shell/phrPages'
import { PhrRecordNotFound } from '@/phr/shell/PhrRecordNotFound'
import {
  type PhrLabPanel,
  PhrLabPanelDetailResponseSchema,
  type PhrLabPanelResultRow,
  type PhrLabResult,
  PhrLabResultResponseSchema,
} from '@/phr/types'

function trendLabel(trend: PhrLabPanelResultRow['trend']): string {
  return trend === 'up' ? '↑' : trend === 'down' ? '↓' : trend === 'flat' ? '→' : '—'
}

const ReviewResponseSchema = PhrLabResultResponseSchema.extend({ can_manage: z.boolean().default(false) })

/** The arrow against the reading before, which opens the test's whole trend where there is one to open. */
function TrendArrow({ row, onDrill }: { row: PhrLabPanelResultRow, onDrill: PhrDetailPageProps['onDrill'] }) {
  const arrow = trendLabel(row.trend)
  if (!onDrill || !row.has_trend) return <span aria-label={`Trend ${arrow}`}>{arrow}</span>
  return (
    <button
      type="button"
      className="inline-flex cursor-pointer items-center gap-1 text-primary underline-offset-2 hover:underline"
      aria-label={`${row.analyte ?? 'Result'} over time${row.trend ? `, ${row.trend}` : ''}`}
      onClick={() => onDrill({ id: 'lab-trend', instance: String(row.id) })}
    >
      {row.trend && <span aria-hidden>{arrow}</span>}
      <ChartLine className="size-4" aria-hidden />
    </button>
  )
}

/** The code that says which test a result is, for a person to set, correct or clear. */
function LoincCode({ result, onSave }: { result: PhrLabResult, onSave: (code: string | null) => Promise<boolean> }) {
  const [code, setCode] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  if (code === null) {
    return (
      <p className="text-sm text-muted-foreground">
        LOINC code: {result.loinc_code ?? 'none'}
        <Button type="button" variant="link" size="sm" className="h-auto px-2 py-0" onClick={() => setCode(result.loinc_code ?? '')}>{result.loinc_code ? 'Change' : 'Add'}</Button>
      </p>
    )
  }

  async function save(event: FormEvent): Promise<void> {
    event.preventDefault()
    setBusy(true)
    // A code that was not saved stays, to try again.
    const saved = await onSave((code ?? '').trim() || null)
    setBusy(false)
    if (saved) setCode(null)
  }

  return (
    <form className="flex flex-wrap items-center gap-2" onSubmit={(event) => void save(event)}>
      <Input aria-label="LOINC code" placeholder="2345-7" pattern="\d{1,8}-\d" title="A LOINC code looks like 2345-7. Leave it empty to remove it." className="h-8 w-32" value={code} onChange={(event) => setCode(event.target.value)} />
      <Button type="submit" size="sm" disabled={busy}>Save</Button>
      <Button type="button" size="sm" variant="outline" disabled={busy} onClick={() => setCode(null)}>Cancel</Button>
    </form>
  )
}

export default function LabPanelDetail({ patientId, recordId, onDrill }: PhrDetailPageProps) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [notFound, setNotFound] = useState(false)
  const [panel, setPanel] = useState<PhrLabPanel | null>(null)

  const [anchor, setAnchor] = useState<PhrLabResult | null>(null)
  const [canManage, setCanManage] = useState(false)
  const [reviewing, setReviewing] = useState(false)
  const generation = useRef(0)
  const invalidateRequests = useCallback(() => { generation.current++ }, [])
  const endpoint = `/api/phr/patients/${patientId}/lab-results/${recordId}`

  const load = useCallback(async (): Promise<void> => {
    const current = ++generation.current
    setBusy(true)
    setError(null)
    setNotFound(false)
    setReviewing(false)
    try {
      const [result, selected] = await Promise.all([
        fetchPhrDetail(`/api/phr/patients/${patientId}/labs/${recordId}`, PhrLabPanelDetailResponseSchema),
        fetchPhrDetail(endpoint, ReviewResponseSchema),
      ])
      if (current !== generation.current) return
      setNotFound(result.notFound || selected.notFound)
      setPanel(result.data?.panel ?? null)
      setAnchor(selected.data?.lab_result ?? null)
      setCanManage(selected.data?.can_manage ?? false)
    } catch (err) {
      if (current !== generation.current) return
      setError(errorMessage(err))
      setAnchor(null)
      setCanManage(false)
    } finally {
      if (current === generation.current) setBusy(false)
    }
  }, [patientId, recordId, endpoint])

  useEffect(() => {
    setPanel(null)
    setAnchor(null)
    setCanManage(false)
    void load()
    return invalidateRequests
  }, [load, invalidateRequests])
  useRecordChanges('lab-results', patientId, 'list', (id) => {
    if (String(id) === recordId || panel?.rows.some((row) => row.id === id)) void load()
  })

  async function review(decision: PhrReviewDecision): Promise<void> {
    if (!anchor || !canManage || reviewing || busy) return
    const current = generation.current
    const id = anchor.id
    setReviewing(true)
    setError(null)
    try {
      const raw = await recordReviewDecision(endpoint, decision)
      if (current !== generation.current) return
      setAnchor(PhrLabResultResponseSchema.parse(raw).lab_result)
      recordChanged({ resource: 'lab-results', patientId, recordId: id, origin: 'detail' })
    } catch (caught) {
      if (current === generation.current) setError(errorMessage(caught))
    } finally {
      if (current === generation.current) setReviewing(false)
    }
  }

  async function saveLoinc(code: string | null): Promise<boolean> {
    if (!anchor) return false
    const id = anchor.id
    setError(null)
    try {
      await fetchWrapper.patch(endpoint, { loinc_code: code })
    } catch (caught) {
      setError(errorMessage(caught))
      return false
    }
    recordChanged({ resource: 'lab-results', patientId, recordId: id, origin: 'detail' })
    void reviewStateChanged(patientId)
    await load()
    return true
  }

  if (notFound) {
    return <PhrRecordNotFound />
  }

  return (
    <div className="@container flex min-h-full flex-col gap-4 wrap-anywhere">
      {error && (
        <div role="alert" className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">
          {error}
        </div>
      )}

      {busy && !panel && <DetailSkeleton label="Loading lab panel" />}

      {anchor && (
        <section aria-label="Selected result review" className="contents">
          <p className="text-sm text-muted-foreground">Selected result: {anchor.analyte ?? anchor.test_name ?? 'Lab result'}</p>
          {canManage ? <RecordReviewBar status={anchor.review_status} label={anchor.analyte ?? anchor.test_name ?? 'selected lab result'} busy={reviewing || busy} onReview={(decision) => void review(decision)} /> : reviewStatusBadge(anchor.review_status)}
          {anchor.notes && <p className="text-sm whitespace-pre-wrap text-foreground">{anchor.notes}</p>}
          {canManage && <LoincCode key={anchor.id} result={anchor} onSave={saveLoinc} />}
        </section>
      )}

      {panel && (
        <>
          <div className="space-y-2">
            <h2 className="text-lg font-semibold text-foreground">{panel.panel_name ?? 'Lab Panel'}</h2>
            <div className="grid gap-1 text-sm text-muted-foreground">
              <p>Collected: {formatDate(panel.collection_datetime) || '—'}</p>
              <p>Ordering provider: {panel.ordering_provider ?? '—'}</p>
              <p>Lab/source: {[panel.resulting_lab, panel.source].filter(Boolean).join(' · ') || '—'}</p>
              {panel.source_document_url && (
                <p>
                  <a
                    className="font-medium text-primary underline-offset-2 hover:underline"
                    href={panel.source_document_url}
                    target="_blank"
                    rel="noreferrer"
                  >
                    View source document
                  </a>
                </p>
              )}
            </div>
          </div>

          {/* Narrow panels stack each result on two lines; wider ones get the table. */}
          <ul aria-label="Results" className="divide-y divide-border rounded-lg border border-border text-sm @min-[520px]:hidden" data-layout="stacked">
            {panel.rows.map((row) => (
              <li key={row.id} className="grid gap-0.5 px-3 py-2">
                <div className="flex flex-wrap items-baseline justify-between gap-3">
                  <span className="min-w-0 font-medium text-foreground">{row.analyte ?? '—'}</span>
                  <span data-lab-value="" className={`min-w-0 wrap-anywhere ${isNumericLabValue(row) ? 'tabular-nums' : ''} ${flagClass(row.abnormal_flag)}`}>
                    {formatLabValue(row) ?? '—'}
                    {row.unit && <span className="ml-1 text-xs text-muted-foreground">{displayUnits(row.unit)}</span>}
                  </span>
                </div>
                <div className="flex items-baseline justify-between gap-3 text-xs text-muted-foreground">
                  <span>{formatLabReferenceRange(row) ?? '—'}</span>
                  <span className="whitespace-nowrap">
                    {row.abnormal_flag && row.abnormal_flag !== 'N' && <span className={`mr-2 font-semibold ${flagClass(row.abnormal_flag)}`}>{row.abnormal_flag}</span>}
                    <TrendArrow row={row} onDrill={onDrill} />
                  </span>
                </div>
              </li>
            ))}
          </ul>

          <div className="hidden overflow-x-auto rounded-lg border border-border @min-[520px]:block" data-layout="table">
            <table className="w-full text-sm">
              <thead>
                <tr className="border-b border-border bg-muted/40">
                  <th className="px-3 py-2 text-left font-medium text-muted-foreground">Analyte</th>
                  <th className={`px-3 py-2 text-left font-medium text-muted-foreground ${RECORD_FIT_CLASS}`}>Value</th>
                  <th className={`px-3 py-2 text-left font-medium text-muted-foreground ${RECORD_FIT_CLASS}`}>Range</th>
                  <th className={`px-3 py-2 text-center font-medium text-muted-foreground ${RECORD_FIT_CLASS}`}>Flag</th>
                  <th className={`px-3 py-2 text-center font-medium text-muted-foreground ${RECORD_FIT_CLASS}`}>Trend</th>
                </tr>
              </thead>
              <tbody>
                {panel.rows.map((row) => (
                  <tr key={row.id} className="border-b border-border last:border-0">
                    <td className="px-3 py-2 font-medium text-foreground">{row.analyte ?? '—'}</td>
                    <td className={`px-3 py-2 ${isNumericLabValue(row) ? RECORD_FIT_CLASS : 'wrap-anywhere'} ${isNumericLabValue(row) ? RECORD_NUMERIC_CLASS : ''} ${flagClass(row.abnormal_flag)}`}>
                      {formatLabValue(row) ?? '—'}
                      {row.unit && <span className="ml-1 text-xs text-muted-foreground">{displayUnits(row.unit)}</span>}
                    </td>
                    <td className={`px-3 py-2 text-muted-foreground ${RECORD_FIT_CLASS}`}>{formatLabReferenceRange(row) ?? '—'}</td>
                    <td className={`px-3 py-2 text-center font-semibold ${RECORD_FIT_CLASS} ${flagClass(row.abnormal_flag)}`}>
                      {row.abnormal_flag && row.abnormal_flag !== 'N' ? row.abnormal_flag : '—'}
                    </td>
                    <td className={`px-3 py-2 text-center text-muted-foreground ${RECORD_FIT_CLASS}`}><TrendArrow row={row} onDrill={onDrill} /></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </>
      )}
    </div>
  )
}
