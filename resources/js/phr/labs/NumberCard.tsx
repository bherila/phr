import type { ReactElement, ReactNode } from 'react'

import { formatDate } from '@/lib/dateFormat'
import { ReviewDot } from '@/phr/clinical/ReviewDot'
import { LabChange, LabStandingLabel, Sparkline } from '@/phr/labs/LabGlance'
import { labTrendUrl,type LatestLab } from '@/phr/labs/labTests'
import { trendRange } from '@/phr/labs/labTrendFormat'

interface NumberCardProps {
  href: string
  title: string
  value: string
  unit?: string | null | undefined
  date: string | null
  reviewStatus?: Parameters<typeof ReviewDot>[0]['status']
  /** "Above 5.6". */
  status?: ReactNode
  chart?: ReactNode
  footer?: ReactNode
}

/** One measurement: its latest value, how it stands, and where it has been. The whole card is one link. */
export function NumberCard({ href, title, value, unit, date, reviewStatus, status, chart, footer }: NumberCardProps): ReactElement {
  return (
    <a
      href={href}
      className="flex min-w-0 flex-col gap-2 rounded-lg border border-border bg-card p-4 transition-colors hover:border-primary/50 hover:bg-accent/40 focus-visible:outline-2 focus-visible:outline-ring"
    >
      <span className="flex items-start justify-between gap-3">
        <span className="min-w-0 text-sm font-semibold text-card-foreground wrap-anywhere">{title}</span>
        <span className="flex shrink-0 items-center gap-2 text-xs/5 text-muted-foreground"><ReviewDot status={reviewStatus} />{formatDate(date) || 'No date'}</span>
      </span>
      <span className="flex flex-1 items-end justify-between gap-3">
        <span className="min-w-0">
          <span className="block text-2xl font-semibold text-foreground wrap-anywhere">
            {value}{unit && <span className="text-sm font-normal text-muted-foreground"> {unit}</span>}
          </span>
          {status}
        </span>
        {chart}
      </span>
      {footer && <span className="text-xs text-muted-foreground">{footer}</span>}
    </a>
  )
}

export function LabCard({ patientId, lab }: { patientId: number, lab: LatestLab }): ReactElement {
  const range = trendRange(lab.latest)
  return (
    <NumberCard
      href={labTrendUrl(patientId, lab.trend)}
      title={lab.name}
      value={lab.value}
      unit={lab.unit}
      date={lab.latest.at}
      reviewStatus={lab.latest.review_status}
      status={<LabStandingLabel standing={lab.standing} showInRange />}
      chart={<Sparkline points={lab.recent} min={lab.latest.range_min} max={lab.latest.range_max} className="max-w-28 shrink" />}
      footer={(range || lab.previous) && (
        <>
          {range && `Range ${range}`}
          {range && lab.previous && lab.latest.value !== null && ' · '}
          <LabChange current={lab.latest.value} previous={lab.previous} />
        </>
      )}
    />
  )
}
