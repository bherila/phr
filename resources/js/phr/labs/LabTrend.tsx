import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { CartesianGrid, ComposedChart, Line, ReferenceArea, ReferenceLine, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'

import { Button } from '@/components/ui/button'
import { fetchWrapper } from '@/fetchWrapper'
import { formatDate, formatDateTime } from '@/lib/dateFormat'
import { recordChanged } from '@/phr/clinical/recordChanges'
import { reviewStatusBadge } from '@/phr/clinical/ui'
import { flagClass, reportedAs, sourceReading, trendRange, trendUnit, trendValue } from '@/phr/labs/labTrendFormat'
import { reviewStateChanged } from '@/phr/review/reviewSummary'
import { errorMessage, fetchPhrDetail } from '@/phr/shared'
import type { PhrDetailPageProps } from '@/phr/shell/phrPages'
import { PhrRecordNotFound } from '@/phr/shell/PhrRecordNotFound'
import { type PhrLabNotComparable, type PhrLabTrendPoint, type PhrLabTrendResponse, PhrLabTrendResponseSchema } from '@/phr/types'

const PANEL_NAMES: Record<string, string> = { cbc: 'CBC', bmp: 'BMP', cmp: 'CMP', lipid: 'Lipids' }

const REASONS: Record<PhrLabNotComparable['reason'], string> = {
  not_numeric: 'Not a number',
  no_unit: 'No unit reported',
  other_unit: 'Unit PHR cannot convert',
  no_date: 'No date',
}

const RANGES = { '1y': 1, '5y': 5, All: null } as const
type Range = keyof typeof RANGES

interface ChartRow {
  time: number
  measured: number | null
  bound: number | null
  point: PhrLabTrendPoint
}

/** Stored times carry no zone, so they are read as local ones and only ever shown as dates. */
function timeOf(point: PhrLabTrendPoint): number {
  return new Date((point.at ?? '').replace(' ', 'T')).getTime()
}

function dateOf(point: PhrLabTrendPoint): string {
  return (point.date_only ? formatDate(point.at) : formatDateTime(point.at)) || '—'
}

function tickDate(time: number): string {
  const date = new Date(time)
  return formatDate(`${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`)
}

function PointTooltip({ active, payload, unit }: { active?: boolean, payload?: { payload: ChartRow }[], unit: string }) {
  const point = active ? payload?.[0]?.payload.point : undefined
  if (!point) return null
  const reported = reportedAs(point)
  return (
    <div className="rounded-md border border-border bg-popover px-3 py-2 text-xs text-popover-foreground shadow-md">
      <p className="text-sm font-semibold">{trendValue(point)} <span className="font-normal text-muted-foreground">{unit}</span></p>
      <p className="text-muted-foreground">{dateOf(point)}</p>
      {reported && <p className="text-muted-foreground">Reported as {reported}</p>}
      {trendRange(point) && <p className="text-muted-foreground">Range {trendRange(point)}</p>}
      {point.resulting_lab && <p className="text-muted-foreground">{point.resulting_lab}</p>}
    </div>
  )
}

function TrendChart({ name, unit, points }: { name: string, unit: string, points: PhrLabTrendPoint[] }) {
  const rows = useMemo<ChartRow[]>(() => points.map((point) => ({
    time: timeOf(point),
    measured: point.comparator === null ? point.value : null,
    bound: point.comparator === null ? null : point.value,
    point,
  })), [points])
  // Labs' ranges differ, so one band can only be one of them: the newest, and the caption says so.
  const ranged = points.findLast((point) => point.range_min !== null || point.range_max !== null)
  const min = ranged?.range_min ?? null
  const max = ranged?.range_max ?? null
  const muted = 'hsl(var(--muted-foreground))'
  const surface = 'hsl(var(--card))'
  const primary = 'hsl(var(--primary))'

  return (
    <figure className="rounded-lg border border-border bg-card p-2 sm:p-4">
      <div className="h-[320px] w-full" role="img" aria-label={`${name} over time. Every reading is in the table below.`}>
        <ResponsiveContainer width="100%" height="100%">
          <ComposedChart data={rows} margin={{ top: 12, right: 24, left: 0, bottom: 4 }}>
            <CartesianGrid vertical={false} stroke="hsl(var(--border))" />
            {min !== null && max !== null && <ReferenceArea y1={min} y2={max} fill={muted} fillOpacity={0.12} ifOverflow="extendDomain" />}
            {min !== null && max === null && <ReferenceLine y={min} stroke={muted} strokeDasharray="4 4" ifOverflow="extendDomain" />}
            {max !== null && min === null && <ReferenceLine y={max} stroke={muted} strokeDasharray="4 4" ifOverflow="extendDomain" />}
            <XAxis dataKey="time" type="number" scale="time" domain={['dataMin', 'dataMax']} padding={{ left: 16, right: 16 }} tickFormatter={tickDate} minTickGap={32} tick={{ fill: muted, fontSize: 12 }} stroke="hsl(var(--border))" />
            <YAxis domain={['auto', 'auto']} width={48} tick={{ fill: muted, fontSize: 12 }} axisLine={false} tickLine={false} />
            <Tooltip content={<PointTooltip unit={unit} />} cursor={{ stroke: muted, strokeWidth: 1 }} />
            <Line type="linear" dataKey="measured" connectNulls stroke={primary} strokeWidth={2} dot={{ r: 4, fill: primary, stroke: surface, strokeWidth: 2 }} activeDot={{ r: 6, stroke: surface, strokeWidth: 2 }} isAnimationActive={false} />
            <Line type="linear" dataKey="bound" stroke="none" dot={{ r: 4, fill: surface, stroke: primary, strokeWidth: 2 }} activeDot={{ r: 6, fill: surface, stroke: primary, strokeWidth: 2 }} isAnimationActive={false} />
          </ComposedChart>
        </ResponsiveContainer>
      </div>
      <figcaption className="px-2 pt-2 text-xs text-muted-foreground">
        {ranged && <span className="mr-3">{min !== null && max !== null ? 'Shaded' : 'Dashed line'}: reference range {trendRange(ranged)} {unit}, from the {formatDate(ranged.at)} result.</span>}
        {rows.some((row) => row.bound !== null) && <span>Open circles are limits the lab reported (such as “&lt;5”), not measurements.</span>}
      </figcaption>
    </figure>
  )
}

interface ChooseTestProps {
  patientId: number
  data: PhrLabTrendResponse
  onChosen: () => Promise<void>
}

/** For a name PHR does not recognize: a person says which test it is, on every result shown. */
function ChooseTest({ patientId, data, onChosen }: ChooseTestProps) {
  const [code, setCode] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const ids = [...data.trend.points, ...data.trend.not_comparable].flatMap((point) => point.result_ids)

  async function save(): Promise<void> {
    setBusy(true)
    setError(null)
    try {
      // All of them or none: one that changed since the page loaded refuses the choice.
      await fetchWrapper.patch(`/api/phr/patients/${patientId}/lab-results/loinc-code`, { loinc_code: code, series: data.series, result_ids: ids })
      for (const id of ids) {
        recordChanged({ resource: 'lab-results', patientId, recordId: id, origin: 'detail' })
      }
      void reviewStateChanged(patientId)
      await onChosen()
    } catch (caught) {
      setError(errorMessage(caught))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="space-y-2 rounded-lg border border-border bg-muted/30 p-3 text-sm">
      <p className="text-foreground">PHR does not recognize this test, so only results with this exact name and unit are shown together.</p>
      {data.choices.length > 0 && (
        <div className="flex flex-wrap items-end gap-2">
          <label className="grid gap-1 font-medium text-foreground">
            It is the same test as
            <select className="h-9 max-w-full rounded-md border border-input bg-background px-2 text-sm font-normal" value={code} onChange={(event) => setCode(event.target.value)}>
              <option value="">Choose a test…</option>
              {data.choices.map((choice) => <option key={choice.loinc_code} value={choice.loinc_code}>{choice.name}{choice.unit ? ` (${trendUnit(choice.unit)})` : ''}</option>)}
            </select>
          </label>
          <Button type="button" size="sm" disabled={busy || code === ''} onClick={() => void save()}>
            {busy ? 'Saving…' : `Apply to ${ids.length} result${ids.length === 1 ? '' : 's'}`}
          </Button>
        </div>
      )}
      {error && <p role="alert" className="text-destructive">{error}</p>}
    </div>
  )
}

export default function LabTrend({ patientId, recordId, onDrill }: PhrDetailPageProps) {
  const [data, setData] = useState<PhrLabTrendResponse | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [notFound, setNotFound] = useState(false)
  const [range, setRange] = useState<Range>('All')
  const generation = useRef(0)

  const load = useCallback(async (): Promise<void> => {
    const current = ++generation.current
    setError(null)
    try {
      const result = await fetchPhrDetail(`/api/phr/patients/${patientId}/lab-trends/${encodeURIComponent(recordId)}`, PhrLabTrendResponseSchema)
      if (current !== generation.current) return
      setNotFound(result.notFound || !result.data)
      setData(result.data ?? null)
    } catch (caught) {
      if (current === generation.current) setError(errorMessage(caught))
    }
  }, [patientId, recordId])

  useEffect(() => {
    const requests = generation
    setData(null)
    setNotFound(false)
    void load()
    return () => { requests.current++ }
  }, [load])

  // Fixed when the trend opens, so rendering stays pure. The range only needs day precision.
  const [now] = useState(() => new Date())
  const shown = useMemo(() => {
    const years = RANGES[range]
    if (years === null) return data?.trend.points ?? []
    const from = new Date(now.getFullYear() - years, now.getMonth(), now.getDate()).getTime()
    return (data?.trend.points ?? []).filter((point) => timeOf(point) >= from)
  }, [data, now, range])

  if (notFound) return <PhrRecordNotFound />
  if (error) {
    return <div role="alert" className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">{error}</div>
  }
  if (!data) return <p className="text-sm text-muted-foreground">Loading trend…</p>

  const { trend } = data
  const unit = trendUnit(trend.unit)
  const open = (id: number): void => onDrill?.({ id: 'lab-panel-detail', instance: String(id) })

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h2 className="text-lg font-semibold text-foreground">{trend.name}</h2>
          <p className="text-sm text-muted-foreground">{[unit, `${trend.total_points} reading${trend.total_points === 1 ? '' : 's'}`].filter(Boolean).join(' · ')}</p>
        </div>
        <div className="flex flex-wrap items-center gap-1">
          {onDrill && trend.panels.map((panel) => (
            <Button key={panel} type="button" size="sm" variant="ghost" onClick={() => onDrill({ id: 'lab-panel-history', instance: panel })}>{PANEL_NAMES[panel] ?? panel} over time</Button>
          ))}
          {(Object.keys(RANGES) as Range[]).map((option) => (
            <Button key={option} type="button" size="sm" variant={range === option ? 'default' : 'outline'} aria-pressed={range === option} onClick={() => setRange(option)}>{option}</Button>
          ))}
        </div>
      </div>

      {trend.key === null && <ChooseTest patientId={patientId} data={data} onChosen={load} />}
      {trend.note && <p className="text-sm text-muted-foreground">{trend.note}</p>}

      {shown.length === 0 && (
        <div className="rounded-lg border border-dashed border-border py-10 text-center text-sm text-muted-foreground">
          {trend.points.length === 0 ? 'No readings to compare.' : 'No readings in this range.'}
        </div>
      )}
      {shown.length > 1 && <TrendChart name={trend.name} unit={unit} points={shown} />}

      {shown.length > 0 && (
        <div className="overflow-x-auto rounded-lg border border-border bg-card">
          <table className="w-full text-sm" aria-label={`${trend.name} readings`}>
            <thead>
              <tr className="border-b border-border bg-muted/40 text-left text-muted-foreground">
                <th className="px-3 py-2 font-medium">Date</th>
                <th className="px-3 py-2 text-right font-medium">Value</th>
                <th className="px-3 py-2 font-medium">Range</th>
                <th className="px-3 py-2 font-medium">As reported</th>
              </tr>
            </thead>
            <tbody>
              {shown.toReversed().map((point) => (
                <tr key={point.result_id} className="border-b border-border last:border-0">
                  <td className="whitespace-nowrap px-3 py-2">
                    {onDrill
                      ? <button type="button" className="cursor-pointer text-primary underline-offset-2 hover:underline" onClick={() => open(point.result_id)}>{dateOf(point)}</button>
                      : dateOf(point)}
                  </td>
                  <td className={`whitespace-nowrap px-3 py-2 text-right tabular-nums ${flagClass(point.abnormal_flag)}`}>
                    {trendValue(point)}{point.abnormal_flag && point.abnormal_flag !== 'N' ? ` ${point.abnormal_flag}` : ''}
                  </td>
                  <td className="whitespace-nowrap px-3 py-2 text-muted-foreground">{trendRange(point) ?? '—'}</td>
                  <td className="px-3 py-2 text-muted-foreground">
                    {[point.source_name, reportedAs(point), point.panel !== point.source_name ? point.panel : null, point.resulting_lab].filter(Boolean).join(' · ')}
                    {point.review_status === 'pending_review' && <span className="ml-2">{reviewStatusBadge(point.review_status)}</span>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {trend.not_comparable.length > 0 && (
        <section aria-label="Results not on the chart" className="space-y-1 text-sm">
          <h3 className="font-medium text-foreground">Not on the chart</h3>
          <ul className="divide-y divide-border rounded-lg border border-border">
            {trend.not_comparable.map((point) => (
              <li key={point.result_id} className="flex flex-wrap items-baseline justify-between gap-2 px-3 py-2">
                <span className="text-foreground">{dateOf(point)}: {sourceReading(point)}</span>
                <span className="text-xs text-muted-foreground">{REASONS[point.reason]}</span>
              </li>
            ))}
          </ul>
        </section>
      )}
    </div>
  )
}
