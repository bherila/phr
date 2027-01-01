import { ChevronDown } from 'lucide-react'
import { type ComponentProps, type ReactElement, useMemo, useState } from 'react'

import { formatDate } from '@/lib/dateFormat'
import { cn } from '@/lib/utils'
import { labReports, reportCount } from '@/phr/labs/labReports'
import { LabResultsTable } from '@/phr/labs/LabResultsTable'
import { resultStanding } from '@/phr/labs/labStanding'
import type { PhrLabResult } from '@/phr/types'

type TableProps = Omit<ComponentProps<typeof LabResultsTable>, 'label' | 'loading' | 'results' | 'showPanelColumn'>

/** Results by the report they came on, newest open. Within one, out-of-range results come first. */
export function LabReports({ results, ...table }: { results: PhrLabResult[] } & TableProps): ReactElement {
  const reports = useMemo(() => labReports(results, (result) => ({ date: result.collection_datetime ?? result.result_datetime, lab: result.resulting_lab })).map((report) => {
    const out = report.items.filter((result) => resultStanding(result).state === 'out')
    return { ...report, items: [...out, ...report.items.filter((result) => !out.includes(result))], out }
  }), [results])
  const [toggled, setToggled] = useState<ReadonlyMap<string, boolean>>(() => new Map())

  return (
    <div className="space-y-3">
      {reports.map((report, index) => {
        const open = toggled.get(report.key) ?? index === 0
        const title = [formatDate(report.date) || 'No date', report.lab].filter(Boolean).join(' · ')
        const names = report.out.slice(0, 4).map((result) => result.analyte ?? result.test_name ?? 'Lab result')
        return (
          <section key={report.key} aria-label={`Report ${title}`} className="overflow-hidden rounded-lg border border-border bg-card">
            <h2>
              <button
                type="button"
                aria-expanded={open}
                onClick={() => setToggled((current) => new Map(current).set(report.key, !open))}
                className="flex min-h-11 w-full items-center gap-3 px-3 py-2 text-left hover:bg-muted/30 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring"
              >
                <ChevronDown aria-hidden="true" className={cn('size-4 shrink-0 text-muted-foreground transition-transform motion-reduce:transition-none', !open && '-rotate-90')} />
                <span className="flex min-w-0 flex-1 flex-wrap items-baseline justify-between gap-x-4">
                  <span className="text-sm font-semibold text-foreground wrap-anywhere">{title}</span>
                  <span className="text-xs text-muted-foreground wrap-anywhere">
                    {reportCount(report.items.length, report.out.length)}
                    {names.length > 0 && `: ${names.join(', ')}${report.out.length > names.length ? '…' : ''}`}
                  </span>
                </span>
              </button>
            </h2>
            {open && (
              <div className="border-t border-border">
                <LabResultsTable {...table} label={title} results={report.items} showPanelColumn />
              </div>
            )}
          </section>
        )
      })}
    </div>
  )
}
