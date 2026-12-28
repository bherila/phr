import {
  FileText,
  Grid2X2,
  Image as ImageIcon,
  List,
  Loader2,
  Plus,
  RefreshCw,
  Save,
  Sparkles,
  Trash2,
} from 'lucide-react'
import { useCallback, useEffect, useMemo, useState } from 'react'

import { RecordList } from '@/components/record-list/RecordList'
import { LoadingMessage, SkeletonBlock } from '@/components/record-list/Skeleton'
import { Button } from '@/components/ui/button'
import { fetchWrapper } from '@/fetchWrapper'
import { formatDate } from '@/lib/dateFormat'
import { formatBytes } from '@/lib/utils'
import { recordChanged, useRecordChanges } from '@/phr/clinical/recordChanges'
import { type PhrReviewDecision, ReviewActions } from '@/phr/clinical/review'
import { recordReviewDecision } from '@/phr/clinical/reviewDecision'
import { reviewStatusBadge } from '@/phr/clinical/ui'
import { AddDocumentDialog } from '@/phr/documents/AddDocumentDialog'
import { isBrowserPreviewableImage } from '@/phr/documents/browserImagePreview'
import { countFilters, DocumentFilterBar, type DocumentFilters, emptyFilters } from '@/phr/documents/DocumentFilterBar'
import { DocumentMetadataFields } from '@/phr/documents/DocumentMetadataFields'
import { documentSourceLabel } from '@/phr/documents/documentSource'
import { documentTypeLabel, isKnownDocumentType } from '@/phr/documents/documentType'
import { isTextDocument } from '@/phr/documents/textPreview'
import { useExecutionMode } from '@/phr/imports/ai/useExecutionMode'
import { EhiPendingBanner } from '@/phr/imports/ehi/EhiPendingBanner'
import { reviewStateChanged } from '@/phr/review/reviewSummary'
import { errorMessage } from '@/phr/shared'
import type { PhrListPageProps } from '@/phr/shell/phrPages'
import {
  type PhrDocument,
  type PhrDocumentMetadataFormData,
  PhrDocumentMetadataFormSchema,
  PhrDocumentSchema,
  PhrDocumentsResponseSchema,
} from '@/phr/types'

type ViewMode = 'grid' | 'list'
// The form keeps the stored type even when this build cannot offer it, so it
// can be shown as the current value and left unchanged on save.
type EditFormState = Omit<PhrDocumentMetadataFormData, 'document_type'> & { document_type: string }

export default function DocumentsPage({ patientId, onDrill }: PhrListPageProps) {
  const executionMode = useExecutionMode()
  const [documents, setDocuments] = useState<PhrDocument[]>([])
  const [selectedId, setSelectedId] = useState<number | null>(null)
  const [canManage, setCanManage] = useState(false)
  const [viewMode, setViewMode] = useState<ViewMode>('grid')
  const [filters, setFilters] = useState<DocumentFilters>(emptyFilters)
  const [editForm, setEditForm] = useState<EditFormState | null>(null)
  const [busy, setBusy] = useState(true)
  const [adding, setAdding] = useState(false)
  const [saving, setSaving] = useState(false)
  const [processingId, setProcessingId] = useState<number | null>(null)
  const [deletingId, setDeletingId] = useState<number | null>(null)
  const [reviewingId, setReviewingId] = useState<number | null>(null)
  const [error, setError] = useState<string | null>(null)

  const selectedDocument = useMemo(
    () => documents.find((document) => document.id === selectedId) ?? documents[0] ?? null,
    [documents, selectedId],
  )

  const loadDocuments = useCallback(async () => {
    setBusy(true)
    setError(null)
    try {
      const params = new URLSearchParams()
      if (filters.type !== 'all') params.set('type', filters.type)
      if (filters.source !== 'all') params.set('source', filters.source)
      if (filters.tag.trim() !== '') params.set('tag', filters.tag.trim())
      if (filters.date_from !== '') params.set('date_from', filters.date_from)
      if (filters.date_to !== '') params.set('date_to', filters.date_to)
      if (filters.show_rejected) params.set('include_rejected', '1')

      const query = params.toString()
      const raw = await fetchWrapper.get(`/api/phr/patients/${patientId}/documents${query ? `?${query}` : ''}`)
      const parsed = PhrDocumentsResponseSchema.parse(raw)
      setDocuments(parsed.documents)
      setCanManage(parsed.can_manage)
    } catch (caught) {
      setError(errorMessage(caught))
    } finally {
      setBusy(false)
    }
  }, [filters, patientId])

  useRecordChanges('documents', patientId, 'detail', () => { void loadDocuments() })

  useEffect(() => {
    void loadDocuments()
  }, [loadDocuments])

  useEffect(() => {
    if (!selectedDocument) {
      setEditForm(null)
      return
    }

    setEditForm({
      title: selectedDocument.title ?? '',
      document_type: selectedDocument.document_type,
      observed_at: toInputDateTime(selectedDocument.observed_at),
      summary: selectedDocument.summary ?? '',
      tags: selectedDocument.tags,
    })
  }, [selectedDocument])

  async function saveMetadata(): Promise<void> {
    if (!selectedDocument || !editForm) return

    // An unknown stored type is not sent, so the server keeps it as it is.
    const { document_type: documentType, ...rest } = editForm
    const parsed = PhrDocumentMetadataFormSchema.safeParse(
      isKnownDocumentType(documentType) ? { ...rest, document_type: documentType } : rest,
    )
    if (!parsed.success) {
      setError(parsed.error.issues[0]?.message ?? 'Invalid document metadata.')
      return
    }

    setSaving(true)
    setError(null)
    try {
      const payload = {
        ...parsed.data,
        title: parsed.data.title === '' ? null : parsed.data.title,
        observed_at: parsed.data.observed_at === '' ? null : parsed.data.observed_at,
        summary: parsed.data.summary === '' ? null : parsed.data.summary,
      }
      const raw = await fetchWrapper.patch(`/api/phr/patients/${patientId}/documents/${selectedDocument.id}`, payload)
      const updated = PhrDocumentSchema.parse((raw as { document: unknown }).document)
      setDocuments((current) => current.map((document) => (document.id === updated.id ? updated : document)))
      recordChanged({ resource: 'documents', patientId, recordId: updated.id, origin: 'list' })
    } catch (caught) {
      setError(errorMessage(caught))
    } finally {
      setSaving(false)
    }
  }

  async function processWithGenAi(document: PhrDocument): Promise<void> {
    setProcessingId(document.id)
    setError(null)
    try {
      const raw = await fetchWrapper.post(`/api/phr/patients/${patientId}/documents/${document.id}/process`, {})
      const updated = PhrDocumentSchema.parse((raw as { document: unknown }).document)
      setDocuments((current) => current.map((candidate) => (candidate.id === updated.id ? updated : candidate)))
      recordChanged({ resource: 'documents', patientId, recordId: updated.id, origin: 'list' })
    } catch (caught) {
      setError(errorMessage(caught))
    } finally {
      setProcessingId(null)
    }
  }

  async function reviewDocument(document: PhrDocument, decision: PhrReviewDecision): Promise<void> {
    setReviewingId(document.id)
    setError(null)
    try {
      // Conditional on the version loaded: a document an agent changed since is refused, not approved.
      const raw = await recordReviewDecision(`/api/phr/patients/${patientId}/documents/${document.id}`, decision, document.version)
      const reviewed = PhrDocumentSchema.parse((raw as { document: unknown }).document)
      recordChanged({ resource: 'documents', patientId, recordId: reviewed.id, origin: 'list' })
      setDocuments((current) => current
        .map((candidate) => (candidate.id === reviewed.id ? reviewed : candidate))
        .filter((candidate) => filters.show_rejected || candidate.review_status !== 'rejected'))
    } catch (caught) {
      setError(errorMessage(caught))
    } finally {
      setReviewingId(null)
    }
  }

  async function deleteDocument(document: PhrDocument): Promise<void> {
    setDeletingId(document.id)
    setError(null)
    try {
      await fetchWrapper.delete(`/api/phr/patients/${patientId}/documents/${document.id}`, {})
      void reviewStateChanged(patientId)
      setDocuments((current) => current.filter((candidate) => candidate.id !== document.id))
      recordChanged({ resource: 'documents', patientId, recordId: document.id, origin: 'list' })
    } catch (caught) {
      setError(errorMessage(caught))
    } finally {
      setDeletingId(null)
    }
  }

  function selectDocument(document: PhrDocument): void {
    setSelectedId(document.id)
    onDrill?.({ id: 'document-viewer', instance: String(document.id) })
  }

  return (
    <div className="@container grid min-w-0 gap-6">
      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <h1 className="flex items-center gap-2 text-2xl font-semibold text-foreground">
            <FileText className="size-6 text-primary" />
            Documents
          </h1>
          <p className="mt-1 text-sm text-muted-foreground">
            {documents.length} document{documents.length === 1 ? '' : 's'}
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          <Button type="button" variant="outline" size="sm" onClick={() => setViewMode('grid')} aria-pressed={viewMode === 'grid'} aria-label="Grid view">
            <Grid2X2 className="size-4" />
          </Button>
          <Button type="button" variant="outline" size="sm" onClick={() => setViewMode('list')} aria-pressed={viewMode === 'list'} aria-label="List view">
            <List className="size-4" />
          </Button>
          <Button type="button" variant="outline" size="sm" onClick={() => void loadDocuments()} disabled={busy}>
            <RefreshCw className="size-4" />
            Refresh
          </Button>
          {canManage && (
            <Button type="button" size="sm" className="max-sm:h-11 max-sm:w-full" onClick={() => setAdding(true)}>
              <Plus className="size-4" />
              Add document
            </Button>
          )}
        </div>
      </div>

      <EhiPendingBanner patientId={patientId} mapping="document" />

      {error && (
        <div className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">
          {error}
        </div>
      )}

      <DocumentFilterBar filters={filters} onChange={setFilters} />

      <div
        className="grid min-w-0 gap-4 @min-[60rem]:grid-cols-[minmax(0,1fr)_minmax(360px,420px)]"
        data-testid="documents-pane-layout"
      >
        <main className="@container/document-records min-w-0">
          {busy && documents.length === 0 && (
            <div aria-busy="true" className="grid grid-cols-1 gap-3 @[560px]/document-records:grid-cols-2 @[960px]/document-records:grid-cols-3" data-testid="documents-skeleton">
              <LoadingMessage>Loading documents</LoadingMessage>
              {Array.from({ length: 6 }, (_, index) => (
                <div key={index} aria-hidden="true" className="grid min-h-64 gap-3 rounded-lg border border-border bg-card p-3">
                  <div className="aspect-[4/3] animate-pulse rounded-md bg-muted motion-reduce:animate-none" />
                  <div><SkeletonBlock className="w-2/3 text-sm" /><SkeletonBlock className="mt-1 w-1/2 text-xs" /></div>
                </div>
              ))}
            </div>
          )}

          {!busy && !error && documents.length === 0 && (
            <div className="rounded-lg border border-dashed border-border py-12 text-center text-sm text-muted-foreground">
              {countFilters(filters) > 0 ? 'No documents match the current filters.' : 'No documents yet.'}
            </div>
          )}

          {documents.length > 0 && viewMode === 'grid' && (
            <div className="grid grid-cols-1 gap-3 @[560px]/document-records:grid-cols-2 @[960px]/document-records:grid-cols-3">
              {documents.map((document) => (
                <DocumentCard
                  key={document.id}
                  document={document}
                  selected={document.id === selectedDocument?.id}
                  onSelect={() => selectDocument(document)}
                />
              ))}
            </div>
          )}

          {documents.length > 0 && viewMode === 'list' && (
            <div className="overflow-hidden rounded-lg border border-border">
              <div className="hidden grid-cols-[minmax(0,1fr)_minmax(0,9rem)_minmax(0,8rem)] gap-3 border-b border-border bg-muted/40 px-3 py-2 text-xs font-medium uppercase text-muted-foreground @[560px]/document-records:grid @[960px]/document-records:grid-cols-[minmax(0,1fr)_minmax(0,10rem)_minmax(0,10rem)_minmax(0,8rem)]">
                <span>Document</span>
                <span>Type</span>
                <span className="hidden @[960px]/document-records:block">Source</span>
                <span>Observed</span>
              </div>
              <RecordList
                label="Documents"
                className="divide-y divide-border"
                rows={documents}
                rowId={(document) => String(document.id)}
                onOpen={(document) => selectDocument(document)}
                itemClassName={(document) => `grid w-full gap-2 rounded-none px-3 py-3 text-left hover:bg-muted/30 @[560px]/document-records:grid-cols-[minmax(0,1fr)_minmax(0,9rem)_minmax(0,8rem)] @[960px]/document-records:grid-cols-[minmax(0,1fr)_minmax(0,10rem)_minmax(0,10rem)_minmax(0,8rem)] @[960px]/document-records:items-center ${document.id === selectedDocument?.id ? 'bg-accent/50' : 'bg-background'}`}
                renderItem={(document) => (
                  <>
                    <span className="min-w-0">
                      <span className="flex min-w-0 items-center gap-2">
                        <span className="block min-w-0 break-words [overflow-wrap:anywhere] text-sm font-medium text-foreground">{displayTitle(document)}</span>
                        {reviewStatusBadge(document.review_status)}
                      </span>
                      <span className="mt-1 block break-words text-xs text-muted-foreground @[560px]/document-records:hidden">{[documentTypeLabel(document.document_type), formatDate(document.observed_at)].filter(Boolean).join(' · ')}</span>
                      {document.summary && <span className="mt-1 hidden break-words [overflow-wrap:anywhere] text-sm text-muted-foreground @[960px]/document-records:block">{document.summary}</span>}
                    </span>
                    <span className="hidden min-w-0 break-words [overflow-wrap:anywhere] text-sm text-muted-foreground @[560px]/document-records:block">{documentTypeLabel(document.document_type)}</span>
                    <span className="hidden min-w-0 break-words [overflow-wrap:anywhere] text-sm text-muted-foreground @[960px]/document-records:block">{documentSourceLabel(document.source)}</span>
                    <span className="hidden min-w-0 break-words [overflow-wrap:anywhere] text-sm text-muted-foreground @[560px]/document-records:block">{formatDate(document.observed_at)}</span>
                  </>
                )}
              />
            </div>
          )}
        </main>

        <section className="min-w-0 rounded-lg border border-border bg-card">
          {selectedDocument && editForm ? (
            <div className="grid gap-4 p-4">
              <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                  <h2 className="break-words [overflow-wrap:anywhere] text-lg font-semibold text-card-foreground">{displayTitle(selectedDocument)}</h2>
                  <p className="mt-1 text-xs text-muted-foreground">
                    {[documentTypeLabel(selectedDocument.document_type), formatBytes(selectedDocument.byte_size), formatDate(selectedDocument.observed_at)].filter(Boolean).join(' · ')}
                  </p>
                  {selectedDocument.review_status && selectedDocument.review_status !== 'confirmed' && (
                    <div className="mt-2 flex items-center gap-2">
                      {reviewStatusBadge(selectedDocument.review_status)}
                      {canManage && (
                        <ReviewActions
                          status={selectedDocument.review_status}
                          label={displayTitle(selectedDocument)}
                          busy={reviewingId === selectedDocument.id}
                          onReview={(decision) => void reviewDocument(selectedDocument, decision)}
                        />
                      )}
                    </div>
                  )}
                </div>
                {canManage && (
                  <Button type="button" variant="outline" size="sm" onClick={() => void processWithGenAi(selectedDocument)} disabled={processingId === selectedDocument.id}>
                    {processingId === selectedDocument.id ? <Loader2 className="size-4 animate-spin" /> : <Sparkles className="size-4" />}
                    {executionMode === 'external' ? 'Send to AI Agent Inbox' : 'Process with AI'}
                  </Button>
                )}
              </div>

              <DocumentPreview document={selectedDocument} />

              {selectedDocument.linked_rows.length > 0 && (
                <div className="grid gap-2">
                  <h3 className="text-sm font-semibold text-card-foreground">Linked Rows</h3>
                  <div className="flex flex-wrap gap-2">
                    {selectedDocument.linked_rows.map((row) => (
                      <a key={`${row.type}-${row.id}`} href={row.href} className="rounded-md border border-border px-2 py-1 text-xs text-foreground hover:bg-muted">
                        {row.label}
                      </a>
                    ))}
                  </div>
                </div>
              )}

              <div className="grid gap-3 border-t border-border pt-4">
                <h3 className="text-sm font-semibold text-card-foreground">Metadata</h3>
                <DocumentMetadataFields form={editForm} onChange={setEditForm} disabled={!canManage} />
                {canManage && (
                  <div className="flex flex-wrap justify-between gap-2">
                    <Button type="button" onClick={() => void saveMetadata()} disabled={saving}>
                      {saving ? <Loader2 className="size-4 animate-spin" /> : <Save className="size-4" />}
                      Save
                    </Button>
                    <Button type="button" variant="destructive" onClick={() => void deleteDocument(selectedDocument)} disabled={deletingId === selectedDocument.id}>
                      {deletingId === selectedDocument.id ? <Loader2 className="size-4 animate-spin" /> : <Trash2 className="size-4" />}
                      Delete
                    </Button>
                  </div>
                )}
              </div>
            </div>
          ) : (
            <div className="p-6 text-sm text-muted-foreground">Select a document.</div>
          )}
        </section>
      </div>

      {adding && (
        <AddDocumentDialog
          patientId={patientId}
          onAdded={(document) => {
            setDocuments((current) => [document, ...current])
            setSelectedId(document.id)
          }}
          onClose={() => setAdding(false)}
        />
      )}
    </div>
  )
}

interface DocumentCardProps {
  document: PhrDocument
  selected: boolean
  onSelect: () => void
}

function DocumentCard({ document, selected, onSelect }: DocumentCardProps) {
  return (
    <button
      type="button"
      className={`grid min-h-64 gap-3 rounded-lg border p-3 text-left transition hover:bg-muted/30 ${selected ? 'border-primary bg-accent/40' : 'border-border bg-card'}`}
      onClick={onSelect}
    >
      <div className="aspect-[4/3] overflow-hidden rounded-md border border-border bg-muted/40">
        <Thumbnail document={document} />
      </div>
      <div className="min-w-0">
        <div className="flex min-w-0 items-center gap-2">
          <p className="break-words [overflow-wrap:anywhere] text-sm font-semibold text-card-foreground">{displayTitle(document)}</p>
          {reviewStatusBadge(document.review_status)}
        </div>
        <p className="mt-1 text-xs text-muted-foreground">
          {[documentTypeLabel(document.document_type), formatDate(document.observed_at), formatBytes(document.byte_size)].filter(Boolean).join(' · ')}
        </p>
        {document.tags.length > 0 && (
          <div className="mt-2 flex flex-wrap gap-1">
            {document.tags.slice(0, 3).map((tag) => (
              <span key={tag} className="rounded-full bg-muted px-2 py-0.5 text-xs text-muted-foreground">{tag}</span>
            ))}
          </div>
        )}
      </div>
    </button>
  )
}

interface ThumbnailProps {
  document: PhrDocument
}

function Thumbnail({ document }: ThumbnailProps) {
  if (isImage(document)) {
    return <img src={document.file_url} alt="" className="size-full object-cover" loading="lazy" />
  }

  if (isPdf(document)) {
    return (
      <iframe
        title={`${displayTitle(document)} preview`}
        src={`${document.file_url}#toolbar=0&navpanes=0&page=1`}
        className="size-full bg-background"
        tabIndex={-1}
        sandbox=""
      />
    )
  }

  return (
    <div className="flex size-full items-center justify-center text-muted-foreground">
      <FileText className="size-10" />
    </div>
  )
}

interface DocumentPreviewProps {
  document: PhrDocument
}

function DocumentPreview({ document }: DocumentPreviewProps) {
  if (isImage(document)) {
    return (
      <div className="overflow-hidden rounded-md border border-border bg-background">
        <img src={document.file_url} alt={displayTitle(document)} className="max-h-[520px] w-full object-contain" />
      </div>
    )
  }

  if (isPdf(document) || isTextLike(document)) {
    return (
      <iframe
        title="Document viewer"
        src={document.file_url}
        className="h-[520px] w-full rounded-md border border-border bg-background"
        sandbox=""
      />
    )
  }

  return (
    <a href={document.file_url} className="flex items-center justify-center gap-2 rounded-md border border-border bg-background p-8 text-sm text-foreground hover:bg-muted">
      <ImageIcon className="size-5" />
      Open file
    </a>
  )
}

function displayTitle(document: PhrDocument): string {
  return document.title || document.original_filename || `Document ${document.id}`
}

function isPdf(document: PhrDocument): boolean {
  return document.mime_type === 'application/pdf' || (document.original_filename ?? '').toLowerCase().endsWith('.pdf')
}

function isImage(document: PhrDocument): boolean {
  return isBrowserPreviewableImage(document.mime_type)
}

function isTextLike(document: PhrDocument): boolean {
  return isTextDocument(document.mime_type)
}

function toInputDateTime(value: string | null): string {
  if (!value) return ''
  return value.replace(' ', 'T').slice(0, 16)
}
