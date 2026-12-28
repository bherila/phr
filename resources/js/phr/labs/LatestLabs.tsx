import type { ReactElement } from 'react'

import { RECORD_ONLY_BELOW_MEDIUM, type RecordColumn, RecordTable } from '@/components/record-list/RecordTable'
import { formatDate } from '@/lib/dateFormat'
import { ReviewDot } from '@/phr/clinical/ReviewDot'
import { LabChange, RangeBar } from '@/phr/labs/LabGlance'
import type { LatestLab } from '@/phr/labs/labTests'
import { trendRange } from '@/phr/labs/labTrendFormat'
import { LabCard } from '@/phr/labs/NumberCard'
import { drillOpener, type PhrListPageProps } from '@/phr/shell/phrPages'

const HEAD = 'px-3 py-2 font-medium text-muted-foreground'

const COLUMNS: RecordColumn<LatestLab>[] = [
  {
    id: 'test',
    header: 'Test',
    headerClassName: HEAD,
    className: 'px-3 py-2 font-medium text-foreground',
    cell: (lab) => (
      <div className="flex min-w-0 items-start gap-2 wrap-anywhere">
        <div className="min-w-0">
          <div className="flex items-center gap-2">{lab.name}<ReviewDot status={lab.latest.review_status} /></div>
          <div className={`mt-0.5 flex flex-wrap gap-x-2 text-xs font-normal text-muted-foreground ${RECORD_ONLY_BELOW_MEDIUM}`}>
            <span className="text-foreground">{lab.value} {lab.unit}</span>
            {trendRange(lab.latest) && <span>Range {trendRange(lab.latest)}</span>}
            <span>{formatDate(lab.latest.at) || 'No date'}</span>
          </div>
        </div>
      </div>
    ),
  },
  {
    id: 'latest',
    header: 'Latest',
    showFrom: 'medium',
    headerClassName: HEAD,
    className: 'px-3 py-2 font-semibold text-foreground wrap-anywhere',
    cell: (lab) => <>{lab.value}{lab.unit && <span className="text-xs font-normal text-muted-foreground"> {lab.unit}</span>}</>,
  },
  {
    id: 'range',
    header: 'Range',
    showFrom: 'medium',
    headerClassName: HEAD,
    className: 'w-40 px-3 py-2 text-xs text-muted-foreground',
    cell: (lab) => (
      <div className="flex flex-col gap-1.5">
        <RangeBar value={lab.latest.comparator ? null : lab.latest.value} min={lab.latest.range_min} max={lab.latest.range_max} out={lab.standing.state === 'out'} className="w-32" />
        <span>{trendRange(lab.latest) ?? '—'}</span>
      </div>
    ),
  },
  {
    id: 'change',
    header: 'Change',
    showFrom: 'wide',
    headerClassName: HEAD,
    className: 'px-3 py-2 text-xs text-muted-foreground',
    cell: (lab) => <LabChange current={lab.latest.value} previous={lab.previous} />,
  },
  { id: 'date', header: 'Date', showFrom: 'medium', fit: true, headerClassName: HEAD, className: 'px-3 py-2 text-muted-foreground', cell: (lab) => formatDate(lab.latest.at) || '—' },
]

interface LatestLabsTableProps {
  label: string
  labs: LatestLab[]
  loading?: boolean
  onDrill: PhrListPageProps['onDrill']
}

export function LatestLabsTable({ label, labs, loading = false, onDrill }: LatestLabsTableProps): ReactElement {
  return (
    <section aria-label={label} className="overflow-hidden rounded-lg border border-border bg-card">
      <h2 className="border-b border-border bg-muted/30 px-3 py-2 text-sm font-semibold text-foreground">{label}</h2>
      <RecordTable
        label={label}
        loading={loading}
        rows={labs}
        rowId={(lab) => lab.trend}
        columns={COLUMNS}
        onOpen={drillOpener(onDrill, (lab: LatestLab) => ({ id: 'lab-trend', instance: lab.trend }))}
        tableClassName="w-full text-sm"
        headClassName="border-b border-border bg-muted/40"
        rowClassName="border-b border-border last:border-0 hover:bg-muted/20"
      />
    </section>
  )
}

/** Each test once, by its latest result: what is out of range first, then the rest. */
export function LatestLabs({ patientId, labs, onDrill }: { patientId: number, labs: LatestLab[], onDrill: PhrListPageProps['onDrill'] }): ReactElement {
  const out = labs.filter((lab) => lab.standing.state === 'out')
  const within = labs.filter((lab) => lab.standing.state === 'in')
  const unknown = labs.filter((lab) => lab.standing.state === 'unknown')
  return (
    <div className="@container space-y-6">
      {out.length > 0 && (
        <section aria-labelledby="labs-out-of-range">
          <h2 id="labs-out-of-range" className="mb-3 text-sm font-semibold text-foreground">Out of range</h2>
          <ul className="grid gap-3 @[560px]:grid-cols-2 @[960px]:grid-cols-3">
            {out.map((lab) => <li key={lab.trend} className="grid min-w-0"><LabCard patientId={patientId} lab={lab} /></li>)}
          </ul>
        </section>
      )}
      {within.length > 0 && <LatestLabsTable label="In range" labs={within} onDrill={onDrill} />}
      {unknown.length > 0 && <LatestLabsTable label="No range given" labs={unknown} onDrill={onDrill} />}
    </div>
  )
}
