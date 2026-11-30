import { ArrowLeft, Download, FileText } from 'lucide-react'
import type { MouseEvent, ReactElement, ReactNode } from 'react'
import { useEffect, useState } from 'react'

import { DetailSkeleton } from '@/components/record-list/Skeleton'
import { Button } from '@/components/ui/button'
import { formatDate, formatDateTime } from '@/lib/dateFormat'
import { reviewStatusBadge } from '@/phr/clinical/ui'
import { type StaySummary, StaySummaryResponseSchema } from '@/phr/office-visits/staySummaryTypes'
import { errorMessage, fetchPhrDetail } from '@/phr/shared'
import { PhrRecordNotFound } from '@/phr/shell/PhrRecordNotFound'
import { patientPageUrl, type PhrNavTarget } from '@/phr/shell/phrRoutes'

interface StaySummaryProps {
  patientId: number
  recordId: string
  onDrill?: ((target: PhrNavTarget) => void) | undefined
}

type Section<K extends keyof StaySummary> = NonNullable<StaySummary[K]> extends { items: Array<infer Item> } ? Item : never

/** The visit's or stay's summary URL, and its PDF's. */
export function staySummaryUrls(patientId: number, visitId: number | string): { json: string, pdf: string } {
  const base = `/api/phr/patients/${patientId}/office-visits/${encodeURIComponent(String(visitId))}/summary`

  return { json: base, pdf: `${base}/pdf` }
}

function joined(parts: Array<string | null | undefined | false>, glue = ' · '): string {
  return parts.filter((part): part is string => typeof part === 'string' && part.trim() !== '').join(glue)
}

function period(from: string | null, to: string | null): string {
  if (!from && !to) return ''
  if (!to || to === from) return formatDateTime(from)
  return `${formatDateTime(from)} to ${formatDateTime(to)}`
}

function SummarySection({ title, total, shown, empty, children }: { title: string, total: number, shown: number, empty: string, children: ReactNode }): ReactElement {
  return (
    <section className="rounded-lg border border-border bg-card p-4 print:border-0 print:p-0" aria-label={title}>
      <h2 className="font-semibold text-card-foreground">{title}</h2>
      {total === 0 ? (
        <p className="mt-2 text-sm text-muted-foreground">{empty}</p>
      ) : (
        <ul className="mt-2 divide-y divide-border text-sm">{children}</ul>
      )}
      {total > shown && <p className="mt-2 text-xs text-muted-foreground">{total - shown} more not shown.</p>}
    </section>
  )
}

function Row({ children, status, note }: { children: ReactNode, status: Section<'lab_results'>['review_status'], note?: string | null }): ReactElement {
  return (
    <li className="flex flex-wrap items-center gap-x-2 gap-y-1 py-1.5">
      <span className="min-w-0 text-card-foreground">{children}</span>
      {note && <span className="text-xs text-muted-foreground">{note}</span>}
      {reviewStatusBadge(status)}
    </li>
  )
}

const DATED_NOTE = 'Dated during the stay, not attached'

/**
 * A visit's or hospital stay's summary for a primary care doctor (#493): its dates and facility,
 * care team, the encounters its episodes group with it, medication changes, labs, vitals,
 * procedures, and attached notes and documents. Records still pending review say so. The PDF
 * is the same summary, rendered by the server.
 */
export default function StaySummaryPage({ patientId, recordId, onDrill }: StaySummaryProps) {
  const [summary, setSummary] = useState<StaySummary | null>(null)
  const [notFound, setNotFound] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const urls = staySummaryUrls(patientId, recordId)

  useEffect(() => {
    let cancelled = false
    setBusy(true)
    setError(null)
    setNotFound(false)
    setSummary(null)
    fetchPhrDetail(staySummaryUrls(patientId, recordId).json, StaySummaryResponseSchema)
      .then((result) => {
        if (cancelled) return
        setSummary(result.data?.summary ?? null)
        setNotFound(result.notFound)
      })
      .catch((caught: unknown) => {
        if (!cancelled) setError(errorMessage(caught))
      })
      .finally(() => {
        if (!cancelled) setBusy(false)
      })

    return () => {
      cancelled = true
    }
  }, [patientId, recordId])

  /** A link that opens in place through the shell, and still works as a link (new tab, copy). */
  function drillLink(target: PhrNavTarget, href: string, label: string): ReactElement {
    const open = (event: MouseEvent<HTMLAnchorElement>) => {
      if (!onDrill || event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) return
      event.preventDefault()
      onDrill(target)
    }

    return <a href={href} onClick={open} className="font-medium text-primary hover:underline">{label}</a>
  }

  if (notFound) return <PhrRecordNotFound />

  return (
    <div className="space-y-4">
      {error && (
        <div className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">{error}</div>
      )}
      {busy && !summary && <DetailSkeleton label="Loading summary" facts={4} rows={3} />}
      {summary && <SummaryBody summary={summary} patientId={patientId} pdfUrl={urls.pdf} onDrill={onDrill} drillLink={drillLink} />}
    </div>
  )
}

function SummaryBody({ summary, patientId, pdfUrl, onDrill, drillLink }: {
  summary: StaySummary
  patientId: number
  pdfUrl: string
  onDrill: StaySummaryProps['onDrill']
  drillLink: (target: PhrNavTarget, href: string, label: string) => ReactElement
}): ReactElement {
  const { stay, patient } = summary
  const facts: Array<[string, string | null]> = [
    ['Dates', period(stay.started_at ?? stay.visit_date, stay.ended_at) || null],
    ['Facility', joined([stay.facility_name, stay.location], ', ') || null],
    ['Encounter class', stay.encounter_class_label],
    ['Encounter status', stay.encounter_state_label],
    ['Provider', stay.provider_name],
    ['Admitted from', stay.admitted_from],
    ['Discharged to', stay.discharged_to],
    ['Reason for visit', stay.chief_complaint],
    ['Assessment', stay.assessment],
    ['Plan', stay.plan],
  ]
  const thisOne = summary.title === 'Hospital stay summary' ? 'This stay' : 'This visit'
  const documentLink = (document: Section<'documents'>) => drillLink(
    { id: 'document-viewer', instance: String(document.id) },
    patientPageUrl(patientId, 'documents', document.id),
    document.title,
  )

  return (
    <>
      <section className="rounded-lg border border-border bg-card p-4 print:border-0 print:p-0">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div className="min-w-0">
            <h1 className="text-lg font-semibold text-card-foreground">{summary.title}</h1>
            <p className="text-sm text-card-foreground">
              <span className="font-medium">{patient.name}</span>
              {' · '}Date of birth {patient.birth_date ? formatDate(patient.birth_date) : 'not recorded'}
            </p>
          </div>
          <div className="flex flex-wrap gap-2 print:hidden">
            {onDrill && (
              <Button type="button" variant="outline" size="sm" onClick={() => onDrill({ id: 'office-visit-detail', instance: String(stay.id) })}>
                <ArrowLeft className="size-4" />
                Back to visit
              </Button>
            )}
            <Button asChild size="sm">
              <a href={pdfUrl} download>
                <Download className="size-4" />
                Download PDF
              </a>
            </Button>
          </div>
        </div>
        {summary.pending_review_count > 0 && (
          <p role="note" className="mt-3 rounded-md border border-warning/50 bg-warning/10 px-3 py-2 text-sm text-card-foreground">
            {summary.pending_review_count === 1 ? '1 record in this summary has' : `${summary.pending_review_count} records in this summary have`}
            {' '}not been reviewed yet. Each is marked Pending review.
          </p>
        )}
        <div className="mt-4 flex flex-wrap items-center gap-2">
          <h2 className="font-medium text-card-foreground">{stay.visit_type ?? 'Stay'}</h2>
          {reviewStatusBadge(stay.review_status)}
        </div>
        <dl className="mt-2 grid gap-3 text-sm sm:grid-cols-2">
          {facts.filter((fact): fact is [string, string] => fact[1] !== null && fact[1] !== '').map(([label, value]) => (
            <div key={label}>
              <dt className="text-xs font-medium uppercase tracking-wide text-muted-foreground">{label}</dt>
              <dd className="whitespace-pre-line text-card-foreground">{value}</dd>
            </div>
          ))}
          {stay.diagnoses.length > 0 && (
            <div className="sm:col-span-2">
              <dt className="text-xs font-medium uppercase tracking-wide text-muted-foreground">Diagnoses</dt>
              <dd>
                <ul className="list-disc pl-5 text-card-foreground">
                  {stay.diagnoses.map((diagnosis) => (
                    <li key={`${diagnosis.code ?? ''}-${diagnosis.name ?? ''}`}>
                      {joined([diagnosis.name, diagnosis.code ? `(${diagnosis.code})` : null, diagnosis.primary && 'primary'], ' ')}
                    </li>
                  ))}
                </ul>
              </dd>
            </div>
          )}
        </dl>
      </section>

      <SummarySection title="Care team" total={summary.care_team.total} shown={summary.care_team.items.length} empty="No care team recorded.">
        {summary.care_team.items.map((member, index) => (
          <li key={`${member.name}-${index}`} className="py-1.5 text-card-foreground">
            {joined([member.name, member.role, member.specialty, member.is_primary && 'primary'])}
          </li>
        ))}
      </SummarySection>

      <SummarySection title="Encounters in this episode of care" total={summary.encounters.total} shown={summary.encounters.items.length} empty="No other encounters are grouped with this one.">
        {summary.encounters.items.map((encounter) => (
          <Row key={encounter.id} status={encounter.review_status} note={encounter.is_this_visit ? thisOne : null}>
            {joined([
              period(encounter.started_at, encounter.ended_at),
              encounter.visit_type ?? 'Encounter',
              encounter.encounter_class_label,
              encounter.facility_name,
            ])}
            {!encounter.is_this_visit && (
              <>
                {' '}
                {drillLink({ id: 'office-visit-detail', instance: String(encounter.id) }, patientPageUrl(patientId, 'office-visits', encounter.id), 'Open')}
              </>
            )}
          </Row>
        ))}
      </SummarySection>
      {summary.episodes.items.length > 0 && (
        <p className="-mt-2 text-xs text-muted-foreground">
          Episodes of care: {summary.episodes.items.map((episode) => episode.title).join('; ')}
        </p>
      )}

      <SummarySection title="Medication changes" total={summary.medication_changes.total} shown={summary.medication_changes.items.length} empty="No medication changes recorded.">
        {summary.medication_changes.items.map((change, index) => (
          <li key={change.medication ? `${change.kind}-${change.medication.id}` : `${change.kind}-${index}`} className="py-1.5">
            <div className="flex flex-wrap items-center gap-2">
              <span className="font-medium text-card-foreground">{change.medication?.name ?? 'Medication'}</span>
              {change.kind === 'new' && <span className="text-xs text-muted-foreground">New</span>}
              {change.medication?.regimen && <span className="text-xs text-muted-foreground">{change.medication.regimen}</span>}
              {reviewStatusBadge(change.medication?.review_status)}
            </div>
            <ul className="mt-1 space-y-0.5 pl-4">
              {change.steps.map((step) => (
                <Row key={step.id} status={step.review_status} note={step.note}>
                  {step.phase === 'admission' ? 'Admission' : 'Discharge'}: {step.action}
                  {step.order_medication && ` (${joined([step.order_medication.name, step.order_medication.regimen])})`}
                  {step.order_medication && reviewStatusBadge(step.order_medication.review_status)}
                </Row>
              ))}
            </ul>
          </li>
        ))}
      </SummarySection>

      <SummarySection title="Labs" total={summary.lab_results.total} shown={summary.lab_results.items.length} empty="No labs attached or dated during this stay.">
        {summary.lab_results.items.map((lab) => (
          <Row key={lab.id} status={lab.review_status} note={lab.attached ? null : DATED_NOTE}>
            {joined([
              formatDateTime(lab.date),
              joined([lab.name, lab.panel ? `(${lab.panel})` : null], ' '),
              joined([lab.value, lab.unit], ' '),
              lab.abnormal_flag,
              lab.reference_range ? `ref ${lab.reference_range}` : null,
            ])}
          </Row>
        ))}
      </SummarySection>

      <SummarySection title="Vitals" total={summary.vitals.total} shown={summary.vitals.items.length} empty="No vitals attached or dated during this stay.">
        {summary.vitals.items.map((vital) => (
          <Row key={vital.id} status={vital.review_status} note={vital.attached ? null : DATED_NOTE}>
            {joined([formatDateTime(vital.date), vital.name, joined([vital.value, vital.unit], ' ')])}
          </Row>
        ))}
      </SummarySection>

      <SummarySection title="Procedures" total={summary.procedures.total} shown={summary.procedures.items.length} empty="No procedures attached or dated during this stay.">
        {summary.procedures.items.map((procedure) => (
          <Row key={procedure.id} status={procedure.review_status} note={procedure.attached ? null : DATED_NOTE}>
            {joined([formatDateTime(procedure.date), procedure.name, procedure.status, procedure.performer_name])}
          </Row>
        ))}
      </SummarySection>

      {(['clinical_notes', 'documents'] as const).map((key) => {
        const section = summary[key]
        if (!section) return null
        return (
          <SummarySection
            key={key}
            title={key === 'clinical_notes' ? 'Clinical notes' : 'Documents'}
            total={section.total}
            shown={section.items.length}
            empty={key === 'clinical_notes' ? 'No clinical notes attached.' : 'No documents attached.'}
          >
            {section.items.map((document) => (
              <Row key={document.id} status={document.review_status} note={joined([document.document_type_label, formatDateTime(document.date), document.author_name])}>
                <FileText className="mr-1 inline size-4 text-primary" aria-hidden="true" />
                {documentLink(document)}
              </Row>
            ))}
          </SummarySection>
        )
      })}
      <p className="text-xs text-muted-foreground">Generated {formatDateTime(summary.generated_at)}</p>
    </>
  )
}
