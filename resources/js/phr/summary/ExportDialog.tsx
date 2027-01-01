import { Download } from 'lucide-react'
import { type ReactElement, useCallback, useEffect, useState } from 'react'

import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { fetchWrapper } from '@/fetchWrapper'
import { errorMessage } from '@/phr/shared'
import { type PhrExport, PhrExportResponseSchema, PhrExportsResponseSchema } from '@/phr/types'

const FORMATS = [
  { value: 'zip', label: 'ZIP', holds: 'everything, with the documents' },
  { value: 'fhir', label: 'FHIR', holds: 'for another health app' },
  { value: 'ccda', label: 'C-CDA', holds: 'for a clinic or hospital' },
  { value: 'pdf', label: 'PDF', holds: 'to read or print' },
]

/** A ZIP holds every other format, so it is chosen alone; choosing nothing means a ZIP. */
function withFormat(current: string[], format: string): string[] {
  if (format === 'zip') return ['zip']
  const others = current.filter((item) => item !== 'zip')
  const next = others.includes(format) ? others.filter((item) => item !== format) : [...others, format]
  return next.length === 0 ? ['zip'] : next
}

/** Makes a portable copy of the record, and lists the last few made. */
export function ExportDialog({ patientId, onClose }: { patientId: number, onClose: () => void }): ReactElement {
  const [exports, setExports] = useState<PhrExport[]>([])
  const [formats, setFormats] = useState<string[]>(['zip'])
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const load = useCallback(async (): Promise<void> => {
    try {
      setExports(PhrExportsResponseSchema.parse(await fetchWrapper.get(`/api/phr/patients/${patientId}/exports`)).exports)
    } catch (caught) {
      setError(errorMessage(caught))
    }
  }, [patientId])

  useEffect(() => { void load() }, [load])

  const waiting = exports.slice(0, 5).some((item) => !item.download_url && !item.error_message)
  useEffect(() => {
    if (!waiting) return
    const timer = window.setInterval(() => void load(), 3000)
    return () => window.clearInterval(timer)
  }, [waiting, load])

  async function generate(): Promise<void> {
    setBusy(true)
    setError(null)
    try {
      const created = PhrExportResponseSchema.parse(await fetchWrapper.post(`/api/phr/patients/${patientId}/exports`, { formats })).export
      setExports((current) => [created, ...current])
    } catch (caught) {
      setError(errorMessage(caught))
    } finally {
      setBusy(false)
    }
  }

  return (
    <Dialog open onOpenChange={(open) => { if (!open) onClose() }}>
      <DialogContent className="max-h-dvh overflow-y-auto">
        <DialogHeader>
          <DialogTitle>Export the record</DialogTitle>
          <DialogDescription>A copy to keep, or to give to someone else. Nothing in the record changes.</DialogDescription>
        </DialogHeader>
        <fieldset className="grid gap-1">
          <legend className="sr-only">Formats</legend>
          {FORMATS.map((format) => (
            <label key={format.value} className="flex min-h-11 items-center gap-3 rounded-md px-2 text-sm text-foreground hover:bg-muted/40 sm:min-h-9">
              <input type="checkbox" className="size-4 accent-primary" checked={formats.includes(format.value)} onChange={() => setFormats((current) => withFormat(current, format.value))} />
              <span><span className="font-medium">{format.label}</span> <span className="text-muted-foreground">{format.holds}</span></span>
            </label>
          ))}
        </fieldset>
        {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
        {exports.length > 0 && (
          <section aria-label="Recent exports">
            <h3 className="mb-1 text-sm font-semibold text-foreground">Recent exports</h3>
            <ul className="divide-y divide-border rounded-md border border-border text-sm">
              {exports.slice(0, 5).map((item) => (
                <li key={item.id} className="flex flex-wrap items-center justify-between gap-3 px-3 py-2">
                  <div className="min-w-0 wrap-anywhere">
                    <span className="font-medium text-foreground">{item.filename ?? `Export ${item.id}`}</span>
                    {!item.download_url && <span className="ml-2 text-muted-foreground">{item.status}</span>}
                    {item.error_message && <span className="ml-2 text-destructive">{item.error_message}</span>}
                  </div>
                  {item.download_url && (
                    <a className="inline-flex items-center gap-1 font-medium text-primary hover:underline" href={item.download_url}>
                      <Download className="size-4" aria-hidden="true" />
                      Download
                    </a>
                  )}
                </li>
              ))}
            </ul>
          </section>
        )}
        <DialogFooter>
          <Button type="button" variant="outline" onClick={onClose}>Close</Button>
          <Button type="button" disabled={busy} onClick={() => void generate()}>{busy ? 'Generating…' : 'Generate'}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
