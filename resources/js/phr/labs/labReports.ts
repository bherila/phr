import { byNewest } from '@/phr/labs/labTests'

/** What names the report a result came on: the day it was drawn and the lab that ran it. */
export interface LabReportKey {
  date: string | null
  lab: string | null
}

export interface LabReport<Item> extends LabReportKey {
  key: string
  items: Item[]
}

/**
 * Results grouped into the reports a person was given: one lab, one day, whatever panels were
 * ordered. Newest first; undated results last.
 */
export function labReports<Item>(items: Item[], keyOf: (item: Item) => LabReportKey): LabReport<Item>[] {
  const reports = new Map<string, LabReport<Item>>()
  for (const item of items) {
    const { date, lab } = keyOf(item)
    const day = date?.slice(0, 10) ?? null
    const name = lab?.trim() || null
    const key = `${day ?? 'undated'}|${name?.toLowerCase() ?? ''}`
    const report = reports.get(key)
    if (report) report.items.push(item)
    else reports.set(key, { key, date: day, lab: name, items: [item] })
  }
  return [...reports.values()].sort((a, b) => byNewest(a.date, b.date))
}

/** "15 results, 3 out of range". */
export function reportCount(total: number, out: number): string {
  return `${total} ${total === 1 ? 'result' : 'results'}${out > 0 ? `, ${out} out of range` : ''}`
}
