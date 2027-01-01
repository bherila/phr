import { type FormEvent, type ReactElement, useState } from 'react'

import { Input } from '@/components/ui/input'
import { fetchWrapper } from '@/fetchWrapper'
import { RecordFormDialog } from '@/phr/clinical/RecordFormDialog'
import { DOCUMENT_TYPE_LABELS, DOCUMENT_TYPE_OPTIONS } from '@/phr/documents/documentType'
import { LabeledInput, LabeledSelect } from '@/phr/documents/LabeledFields'
import { reviewStateChanged } from '@/phr/review/reviewSummary'
import { errorMessage } from '@/phr/shared'
import { type PhrDocument, PhrDocumentSchema, type PhrDocumentType } from '@/phr/types'

const DOCUMENT_TAG_SUGGESTIONS = [
  'medical-necessity',
  'prior-authorization',
  'clinical-questionnaire',
  'patient-symptom-log',
  'care-correspondence',
]

interface DocumentForm {
  title: string
  document_type: PhrDocumentType
  observed_at: string
  summary: string
  tags: string
}

const emptyForm: DocumentForm = {
  title: '',
  document_type: 'other',
  observed_at: '',
  summary: '',
  tags: '',
}

interface AddDocumentDialogProps {
  patientId: number
  onAdded: (document: PhrDocument) => void
  onClose: () => void
}

/** Uploads one document, with what a person knows about it. */
export function AddDocumentDialog({ patientId, onAdded, onClose }: AddDocumentDialogProps): ReactElement {
  const [form, setForm] = useState<DocumentForm>(emptyForm)
  const [file, setFile] = useState<File | null>(null)
  const [uploading, setUploading] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function upload(event: FormEvent<HTMLFormElement>): Promise<void> {
    event.preventDefault()
    if (!file) {
      setError('Choose a document file.')
      return
    }

    setUploading(true)
    setError(null)
    try {
      const formData = new FormData()
      formData.append('file', file)
      formData.append('document_type', form.document_type)
      appendIfPresent(formData, 'title', form.title)
      appendIfPresent(formData, 'observed_at', form.observed_at)
      appendIfPresent(formData, 'summary', form.summary)
      for (const tag of splitTags(form.tags)) {
        formData.append('tags[]', tag)
      }

      const raw = await fetchWrapper.post(`/api/phr/patients/${patientId}/documents`, formData)
      const response = PhrDocumentSchema.parse((raw as { document: unknown }).document)
      onAdded(response)
      void reviewStateChanged(patientId)
      onClose()
    } catch (caught) {
      setError(errorMessage(caught))
      setUploading(false)
    }
  }

  return (
    <RecordFormDialog
      title="Add document"
      description="Choose a file, and say what it is."
      submitLabel="Upload"
      busy={uploading}
      error={error}
      onSubmit={(event) => void upload(event)}
      onClose={onClose}
    >
      <label className="grid gap-1 text-sm font-medium text-foreground">
        File
        <Input type="file" accept=".pdf,.png,.jpg,.jpeg,.gif,.webp,.tif,.tiff,.txt,.md,.markdown,.html,.htm" onChange={(event) => setFile(event.target.files?.[0] ?? null)} />
      </label>
      <LabeledSelect
        label="Type"
        value={form.document_type}
        onChange={(value) => setForm((current) => ({ ...current, document_type: value as PhrDocumentType }))}
      >
        {DOCUMENT_TYPE_OPTIONS.map((type) => (
          <option key={type} value={type}>{DOCUMENT_TYPE_LABELS[type]}</option>
        ))}
      </LabeledSelect>
      <LabeledInput label="Title" value={form.title} onChange={(value) => setForm((current) => ({ ...current, title: value }))} />
      <LabeledInput label="Observed" type="datetime-local" value={form.observed_at} onChange={(value) => setForm((current) => ({ ...current, observed_at: value }))} />
      <LabeledInput label="Tags (comma-separated)" value={form.tags} onChange={(value) => setForm((current) => ({ ...current, tags: value }))} />
      <p className="text-xs text-muted-foreground">Suggested: {DOCUMENT_TAG_SUGGESTIONS.join(', ')}</p>
      <label className="grid gap-1 text-sm font-medium text-foreground">
        Summary
        <textarea
          className="min-h-20 w-full min-w-0 rounded-md border border-input bg-background px-3 py-2 text-sm text-foreground"
          value={form.summary}
          onChange={(event) => setForm((current) => ({ ...current, summary: event.target.value }))}
        />
      </label>
    </RecordFormDialog>
  )
}

function splitTags(raw: string): string[] {
  const seen = new Set<string>()
  const tags: string[] = []
  for (const part of raw.split(',')) {
    const tag = part.trim()
    const key = tag.toLowerCase()
    if (tag === '' || seen.has(key)) continue
    seen.add(key)
    tags.push(tag)
  }
  return tags
}

function appendIfPresent(formData: FormData, key: string, value: string): void {
  if (value.trim() !== '') {
    formData.append(key, value)
  }
}
