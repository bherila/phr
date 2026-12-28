import { ChevronDown } from 'lucide-react'
import { type ReactElement, useState } from 'react'

import { Button } from '@/components/ui/button'
import { cn } from '@/lib/utils'
import { ShowRejectedToggle } from '@/phr/clinical/review'
import { DOCUMENT_SOURCE_LABELS } from '@/phr/documents/documentSource'
import { DOCUMENT_TYPE_LABELS, DOCUMENT_TYPE_OPTIONS } from '@/phr/documents/documentType'
import { LabeledInput, LabeledSelect } from '@/phr/documents/LabeledFields'
import { type PhrDocumentSource, PhrDocumentSourceSchema, type PhrDocumentType } from '@/phr/types'

const SOURCE_OPTIONS: PhrDocumentSource[] = [...PhrDocumentSourceSchema.options]

export interface DocumentFilters {
  type: 'all' | PhrDocumentType
  source: 'all' | PhrDocumentSource
  tag: string
  date_from: string
  date_to: string
  /** A rejected document leaves the list, as a rejected record does, until asked for. */
  show_rejected: boolean
}

export const emptyFilters: DocumentFilters = {
  type: 'all',
  source: 'all',
  tag: '',
  date_from: '',
  date_to: '',
  show_rejected: false,
}

/** How many filters narrow the list. Rejected documents shown add to it instead. */
export function countFilters(filters: DocumentFilters): number {
  return [filters.type !== 'all', filters.source !== 'all', filters.tag.trim() !== '', filters.date_from !== '', filters.date_to !== ''].filter(Boolean).length
}

/** The list's filters in one row above it. On a narrow page they open from one button, so the documents come first. */
export function DocumentFilterBar({ filters, onChange }: { filters: DocumentFilters, onChange: (filters: DocumentFilters) => void }): ReactElement {
  const [open, setOpen] = useState(false)
  const active = countFilters(filters)
  const set = (change: Partial<DocumentFilters>): void => onChange({ ...filters, ...change })

  return (
    <section aria-label="Filters" className="min-w-0">
      <Button type="button" variant="outline" size="sm" aria-expanded={open} aria-controls="document-filters" className="h-11 w-full justify-between @[52rem]:hidden" onClick={() => setOpen((current) => !current)}>
        Filters{active > 0 && ` (${active})`}
        <ChevronDown aria-hidden="true" className={cn('size-4 transition-transform motion-reduce:transition-none', open && 'rotate-180')} />
      </Button>
      <div id="document-filters" className={cn('grid-cols-2 items-end gap-3 @[52rem]:grid @[52rem]:grid-cols-[repeat(5,minmax(0,1fr))_auto]', open ? 'mt-3 grid' : 'hidden')}>
        <LabeledSelect label="Type" value={filters.type} onChange={(value) => set({ type: value as DocumentFilters['type'] })}>
          <option value="all">All Types</option>
          {DOCUMENT_TYPE_OPTIONS.map((type) => (
            <option key={type} value={type}>{DOCUMENT_TYPE_LABELS[type]}</option>
          ))}
        </LabeledSelect>
        <LabeledSelect label="Source" value={filters.source} onChange={(value) => set({ source: value as DocumentFilters['source'] })}>
          <option value="all">All Sources</option>
          {SOURCE_OPTIONS.map((source) => (
            <option key={source} value={source}>{DOCUMENT_SOURCE_LABELS[source]}</option>
          ))}
        </LabeledSelect>
        <LabeledInput label="Tag" value={filters.tag} onChange={(value) => set({ tag: value })} />
        <LabeledInput label="From" type="date" value={filters.date_from} onChange={(value) => set({ date_from: value })} />
        <LabeledInput label="To" type="date" value={filters.date_to} onChange={(value) => set({ date_to: value })} />
        <div className="flex items-center gap-2">
          <ShowRejectedToggle showRejected={filters.show_rejected} onChange={(showRejected) => set({ show_rejected: showRejected })} />
          {(active > 0 || filters.show_rejected) && <Button type="button" variant="ghost" size="sm" onClick={() => onChange(emptyFilters)}>Clear</Button>}
        </div>
      </div>
    </section>
  )
}
