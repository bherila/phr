import { useEffect, useState } from 'react'

import { formatDate, formatDateTime } from '@/lib/dateFormat'
import { ReviewDot } from '@/phr/clinical/ReviewDot'
import { flagClass, reportedAs, sourceReading, trendRange, trendUnit, trendValue } from '@/phr/labs/labTrendFormat'
import { errorMessage, fetchPhrDetail } from '@/phr/shared'
import type { PhrDetailPageProps } from '@/phr/shell/phrPages'
import { PhrRecordNotFound } from '@/phr/shell/PhrRecordNotFound'
import { type PhrLabPanelHistory, PhrLabPanelHistoryResponseSchema } from '@/phr/types'

type Cell = PhrLabPanelHistory['draws'][number]['results'][string]

/** What a cell cannot show: the range, and what the lab wrote where the value was converted. */
function cellDetail(cell: Cell, unit: string): string {
  const reported = reportedAs(cell)
  return [
    cell.value === null ? sourceReading(cell) : `${trendValue(cell)} ${unit}`.trim(),
    trendRange(cell) && `Range ${trendRange(cell)}`,
    reported && `Reported as ${reported}`,
    cell.other_result_ids.length > 0 && 'Another result for this test and time has a different value',
    cell.resulting_lab,
  ].filter(Boolean).join('\n')
}

/** One panel across dates: its tests down the side, its draws across the top, newest first. */
export default function LabPanelHistoryPage({ patientId, recordId, onDrill }: PhrDetailPageProps) {
  const [panel, setPanel] = useState<PhrLabPanelHistory | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [notFound, setNotFound] = useState(false)

  useEffect(() => {
    let active = true
    const load = async (): Promise<void> => {
      setPanel(null)
      setError(null)
      setNotFound(false)
      try {
        const result = await fetchPhrDetail(`/api/phr/patients/${patientId}/lab-panels/${encodeURIComponent(recordId)}`, PhrLabPanelHistoryResponseSchema)
        if (!active) return
        setNotFound(result.notFound || !result.data)
        setPanel(result.data?.panel ?? null)
      } catch (caught) {
        if (active) setError(errorMessage(caught))
      }
    }
    void load()
    return () => { active = false }
  }, [patientId, recordId])

  if (notFound) return <PhrRecordNotFound />
  if (error) {
    return <div role="alert" className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">{error}</div>
  }
  if (!panel) return <p className="text-sm text-muted-foreground">Loading panel…</p>

  // Two draws on one day need their times to tell them apart.
  const days = panel.draws.map((draw) => draw.at.slice(0, 10))
  const drawLabel = (at: string): string => (days.filter((day) => day === at.slice(0, 10)).length > 1 ? formatDateTime(at) : formatDate(at))
  const linkClass = 'cursor-pointer underline-offset-2 hover:underline'

  return (
    <div className="space-y-4">
      <div>
        <h2 className="text-lg font-semibold text-foreground">{panel.title}</h2>
        <p className="text-sm text-muted-foreground">
          {panel.total_draws > panel.draws.length ? `Newest ${panel.draws.length} of ${panel.total_draws} dates` : `${panel.total_draws} date${panel.total_draws === 1 ? '' : 's'}`}
          {' · '}includes these tests from any order, not only a {panel.name}
        </p>
      </div>
      {panel.draws.length === 0 ? (
        <div className="rounded-lg border border-dashed border-border py-10 text-center text-sm text-muted-foreground">No results for this panel.</div>
      ) : (
        <div className="overflow-x-auto rounded-lg border border-border bg-card" tabIndex={0} role="region" aria-label={`${panel.title} by date`}>
          <table className="w-max min-w-full border-separate border-spacing-0 text-sm">
            <thead>
              <tr className="text-muted-foreground">
                <th scope="col" className="sticky left-0 z-10 border-b border-r border-border bg-muted px-3 py-2 text-left font-medium">Test</th>
                {panel.draws.map((draw) => <th key={draw.at} scope="col" className="whitespace-nowrap border-b border-border bg-muted px-3 py-2 text-right font-medium">{drawLabel(draw.at)}</th>)}
                <th aria-hidden className="w-full border-b border-border bg-muted p-0" />
              </tr>
            </thead>
            <tbody>
              {panel.tests.map((test) => (
                <tr key={test.key} className="group">
                  <th scope="row" className="sticky left-0 z-10 max-w-44 border-b border-r border-border bg-card px-3 py-2 text-left font-medium text-foreground group-last:border-b-0 sm:max-w-none sm:whitespace-nowrap">
                    {onDrill
                      ? <button type="button" className={`${linkClass} text-left text-primary`} onClick={() => onDrill({ id: 'lab-trend', instance: test.key })}>{test.name}</button>
                      : test.name}
                    {test.unit && <span className="ml-1 text-xs font-normal text-muted-foreground">{trendUnit(test.unit)}</span>}
                  </th>
                  {panel.draws.map((draw) => {
                    const cell = draw.results[test.key]
                    if (!cell) return <td key={draw.at} className="border-b border-border px-3 py-2 text-right text-muted-foreground group-last:border-b-0">—</td>
                    const text = `${cell.value === null ? sourceReading(cell) : trendValue(cell)}${cell.abnormal_flag && cell.abnormal_flag !== 'N' ? ` ${cell.abnormal_flag}` : ''}`
                    return (
                      <td key={draw.at} title={cellDetail(cell, trendUnit(test.unit))} className={`whitespace-nowrap border-b border-border px-3 py-2 text-right tabular-nums group-last:border-b-0 ${flagClass(cell.abnormal_flag)}`}>
                        <span className="inline-flex items-center gap-1.5">
                          <ReviewDot status={cell.review_status} />
                          {onDrill ? <button type="button" className={linkClass} onClick={() => onDrill({ id: 'lab-panel-detail', instance: String(cell.result_id) })}>{text}</button> : text}
                        </span>
                      </td>
                    )
                  })}
                  <td aria-hidden className="border-b border-border p-0 group-last:border-b-0" />
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  )
}
