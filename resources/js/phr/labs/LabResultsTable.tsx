import { RECORD_ONLY_BELOW_MEDIUM, RECORD_ONLY_BELOW_WIDE, type RecordColumn, RecordTable } from '@/components/record-list/RecordTable'
import { formatDate } from '@/lib/dateFormat'
import { type PhrReviewDecision, ReviewActions } from '@/phr/clinical/review'
import { ReviewDot } from '@/phr/clinical/ReviewDot'
import { reviewStatusBadge, reviewStatusNeedsAttention } from '@/phr/clinical/ui'
import { formatLabReferenceRange, formatLabValue, isNumericLabValue } from '@/phr/labs/formatLabResult'
import { LabStandingLabel } from '@/phr/labs/LabGlance'
import { resultStanding } from '@/phr/labs/labStanding'
import { trendUnit } from '@/phr/labs/labTrendFormat'
import { drillOpener, type PhrListPageProps } from '@/phr/shell/phrPages'
import type { PhrLabResult } from '@/phr/types'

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

export function LabResultsTable({ label, loading = false, results, showPanelColumn, onDrill, openRowId, canManage, reviewingId, onReview }: LabResultsTableProps) {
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
              <span className="text-foreground">{formatLabValue(result) ?? '—'} {trendUnit(result.unit)}</span>
              <LabStandingLabel standing={resultStanding(result)} />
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
        <span>
          {formatLabValue(result) ?? '—'}
          {result.unit && <span className="ml-1 text-xs text-muted-foreground">{trendUnit(result.unit)}</span>}
        </span>
      ),
    },
    { id: 'range', header: 'Range', showFrom: 'wide', headerClassName: HEAD, className: 'px-3 py-2 text-muted-foreground', cell: (result) => trendUnit(formatLabReferenceRange(result)) || '—' },
    {
      id: 'flag',
      showFrom: 'medium',
      header: 'Flag',
      headerClassName: HEAD,
      fit: true,
      className: 'px-3 py-2',
      cell: (result) => <LabStandingLabel standing={resultStanding(result)} />,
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
