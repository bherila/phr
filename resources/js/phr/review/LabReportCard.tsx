import { ChevronDown } from 'lucide-react'
import { type ReactElement, useId, useState } from 'react'

import { RECORD_ONLY_BELOW_MEDIUM, type RecordColumn, RecordTable } from '@/components/record-list/RecordTable'
import { Button } from '@/components/ui/button'
import { formatDate } from '@/lib/dateFormat'
import { displayUnits } from '@/lib/measureUnits'
import { cn } from '@/lib/utils'
import { formatLabReferenceRange, formatLabValue } from '@/phr/labs/formatLabResult'
import { LabStandingLabel } from '@/phr/labs/LabGlance'
import { type LabReport, reportCount } from '@/phr/labs/labReports'
import { changeFrom, type LabStanding, resultStanding } from '@/phr/labs/labStanding'
import { trendUnit } from '@/phr/labs/labTrendFormat'

import type { LabFacts, ReviewDecision } from './reviewApi'
import type { ReviewRow } from './ReviewPage'

/** A lab result waiting for review, with what it is judged by. */
export interface LabRow {
  row: ReviewRow
  lab: LabFacts
  standing: LabStanding
}

export function labRow(row: ReviewRow): LabRow | null {
  const lab = row.item.type === 'record' ? row.item.lab : undefined
  return lab ? { row, lab, standing: resultStanding(lab) } : null
}

interface LabReportCardProps {
  report: LabReport<LabRow>
  failures: Readonly<Record<string, string>>
  disabled: boolean
  isChecked: (row: ReviewRow) => boolean
  onToggle: (row: ReviewRow) => void
  onOpen: (row: ReviewRow) => void
  onDecide: (decision: ReviewDecision, rows: ReviewRow[]) => void
}

function Previous({ lab }: { lab: LabFacts }): ReactElement | null {
  const previous = lab.previous
  if (!previous) return null
  // Compared in the test's own unit, which is named where the result beside it is in another one.
  const unit = trendUnit(previous.unit)
  const converted = unit.toLowerCase() !== trendUnit(lab.unit).toLowerCase()
  return <span>{changeFrom(previous.current, previous.value)}{converted && unit && ` ${unit}`}{previous.at && <span className="whitespace-nowrap"> on {formatDate(previous.at)}</span>}</span>
}

function columns(failures: Readonly<Record<string, string>>): RecordColumn<LabRow>[] {
  const head = 'px-3 py-2'
  const cell = 'px-3 py-2.5'
  return [
    {
      id: 'test',
      header: 'Test',
      headerClassName: head,
      className: `${cell} min-w-0 wrap-anywhere`,
      cell: ({ row, lab, standing }) => (
        <>
          <span className="block font-medium text-foreground">{row.title}</span>
          <span className={`mt-0.5 flex flex-wrap items-center gap-x-2 text-xs text-muted-foreground ${RECORD_ONLY_BELOW_MEDIUM}`}>
            <span className="text-foreground">{formatLabValue(lab) ?? '—'} {trendUnit(lab.unit)}</span>
            <LabStandingLabel standing={standing} />
            {standing.state !== 'out' && formatLabReferenceRange(lab) && <span>Range {trendUnit(formatLabReferenceRange(lab))}</span>}
            <Previous lab={lab} />
          </span>
          {row.change === 'update' && <span className="mt-0.5 block text-xs text-muted-foreground">{row.changeDetail}</span>}
          {row.flags.map((flag) => <span key={flag} className="mt-1 block text-xs text-foreground">{displayUnits(flag)}</span>)}
          {failures[row.item.key] && <span role="alert" className="mt-1 block text-xs text-destructive">{failures[row.item.key]}</span>}
        </>
      ),
    },
    {
      id: 'result',
      header: 'Result',
      showFrom: 'medium',
      headerClassName: head,
      className: `${cell} w-1/5 font-medium text-foreground wrap-anywhere`,
      cell: ({ lab }) => <>{formatLabValue(lab) ?? '—'} <span className="font-normal text-muted-foreground">{trendUnit(lab.unit)}</span></>,
    },
    {
      id: 'range',
      header: 'Range',
      showFrom: 'medium',
      headerClassName: head,
      className: `${cell} w-1/5 text-xs text-muted-foreground wrap-anywhere`,
      cell: ({ lab, standing }) => (standing.state === 'out' ? <LabStandingLabel standing={standing} /> : trendUnit(formatLabReferenceRange(lab)) || '—'),
    },
    {
      id: 'before',
      header: 'Before',
      showFrom: 'medium',
      headerClassName: head,
      className: `${cell} w-1/4 text-xs text-muted-foreground`,
      cell: ({ lab }) => <Previous lab={lab} />,
    },
    {
      id: 'actions',
      header: <span className="sr-only">Actions</span>,
      fit: true,
      headerClassName: head,
      className: 'px-3 py-1.5 text-right',
      cell: ({ row }) => row.action && (
        <Button asChild size="sm" variant="ghost">
          <a href={row.action.href} aria-label={`${row.action.label} ${row.title}`}>{row.action.label}</a>
        </Button>
      ),
    },
  ]
}

/**
 * One lab report as one thing to decide: what is out of range on top, the rest folded, and one
 * button for all of it. A result can still be left out by its own checkbox.
 */
export function LabReportCard({ report, failures, disabled, isChecked, onToggle, onOpen, onDecide }: LabReportCardProps): ReactElement {
  const [open, setOpen] = useState<ReadonlySet<string>>(() => new Set())
  const headingId = useId()
  const rows = report.items.map((item) => item.row)
  const selected = rows.filter(isChecked)
  const approve = selected.length < rows.length ? `Approve ${selected.length} of ${rows.length}` : rows.length === 1 ? 'Approve 1' : `Approve all ${rows.length}`
  const out = report.items.filter((item) => item.standing.state === 'out')
  // Never folded away: what the server flagged, and what could not be decided a moment ago.
  const looked = report.items.filter((item) => item.standing.state !== 'out' && (item.row.flags.length > 0 || failures[item.row.item.key] !== undefined))
  const rest = report.items.filter((item) => item.standing.state !== 'out' && !looked.includes(item))
  const title = ['Lab report', formatDate(report.date) || 'no date'].join(', ')
  const panels = [...new Set(report.items.map((item) => item.lab.panel?.trim()).filter((panel): panel is string => Boolean(panel)))]
  const about = [report.lab, panels.slice(0, 4).join(', ') + (panels.length > 4 ? '…' : ''), reportCount(rows.length, out.length)].filter(Boolean).join(' · ')

  function table(label: string, items: LabRow[]): ReactElement {
    const find = (key: string): ReviewRow | undefined => items.find((item) => item.row.item.key === key)?.row
    return (
      <RecordTable
        label={`${label}, ${title}`}
        rows={items}
        rowId={(item) => item.row.item.key}
        columns={columns(failures)}
        onOpen={(item) => onOpen(item.row)}
        tableClassName="w-full border-collapse text-sm"
        headClassName="text-left text-xs font-semibold text-muted-foreground"
        rowClassName="border-t border-border"
        selection={{
          isSelected: (key) => { const row = find(key); return row !== undefined && isChecked(row) },
          onToggle: (key) => { const row = find(key); if (row) onToggle(row) },
          disabled,
        }}
        selectionColumn={{ label: (item) => item.row.title, className: 'w-11 pr-0 pl-4 align-middle', header: <span className="sr-only">Select</span> }}
      />
    )
  }

  function folded(id: string, label: string, items: LabRow[]): ReactElement | null {
    if (items.length === 0) return null
    const shown = open.has(id)
    const left = items.filter((item) => !isChecked(item.row)).length
    return (
      <div className="border-t border-border">
        <button
          type="button"
          aria-expanded={shown}
          onClick={() => setOpen((current) => { const next = new Set(current); if (!next.delete(id)) next.add(id); return next })}
          className="flex min-h-11 w-full items-center gap-2 px-4 py-2 text-left text-sm text-foreground hover:bg-muted/30 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring"
        >
          <ChevronDown aria-hidden="true" className={cn('size-4 shrink-0 text-muted-foreground transition-transform motion-reduce:transition-none', !shown && '-rotate-90')} />
          <span>{items.length} {label}{left > 0 && `, ${left} not selected`}</span>
        </button>
        {shown && table(label, items)}
      </div>
    )
  }

  return (
    <article aria-labelledby={headingId} className="overflow-hidden rounded-lg border border-border">
      <div className="flex flex-wrap items-center gap-3 px-4 py-3">
        <div className="min-w-0 flex-[1_1_260px]">
          <h3 id={headingId} className="text-sm font-semibold text-foreground">{title}</h3>
          <p className="mt-0.5 text-xs text-muted-foreground">{about}</p>
        </div>
        <Button type="button" size="sm" variant="outline" className="max-sm:h-11 max-sm:flex-1" disabled={disabled} aria-label={`${rows.length === 1 ? 'Reject 1' : `Reject all ${rows.length}`} in ${title}`} onClick={() => onDecide('reject', rows)}>Reject</Button>
        <Button type="button" size="sm" className="max-sm:h-11 max-sm:flex-1" disabled={disabled || selected.length === 0} aria-label={`${approve} in ${title}`} onClick={() => onDecide('approve', selected)}>
          {approve}
        </Button>
      </div>
      {out.length > 0 && <div className="border-t border-border">{table('out of range', out)}</div>}
      {looked.length > 0 && <div className="border-t border-border">{table('to look at', looked)}</div>}
      {folded('in', 'in range', rest.filter((item) => item.standing.state === 'in'))}
      {folded('unknown', 'not compared with a range', rest.filter((item) => item.standing.state === 'unknown'))}
    </article>
  )
}
