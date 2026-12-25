import { HeartPulse, Plus } from 'lucide-react'
import type { ComponentProps, FormEvent } from 'react'
import { useCallback, useEffect, useId, useMemo, useRef, useState } from 'react'

import { RECORD_ONLY_BELOW_MEDIUM, RECORD_ONLY_BELOW_WIDE, type RecordColumn, RecordTable } from '@/components/record-list/RecordTable'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { fetchWrapper } from '@/fetchWrapper'
import { formatDate } from '@/lib/dateFormat'
import { displayUnits, valueWithoutUnit } from '@/lib/measureUnits'
import { type FieldErrors, fieldErrorsFrom, focusFirstInvalid } from '@/phr/clinical/fieldErrors'
import { recordChanged, useRecordChanges } from '@/phr/clinical/recordChanges'
import { RecordFormDialog } from '@/phr/clinical/RecordFormDialog'
import { type PhrReviewDecision, ReviewActions, ShowRejectedToggle } from '@/phr/clinical/review'
import { recordReviewDecision } from '@/phr/clinical/reviewDecision'
import { ReviewDot } from '@/phr/clinical/ReviewDot'
import { reviewStatusBadge, reviewStatusNeedsAttention } from '@/phr/clinical/ui'
import { useKnownPatientCanManage } from '@/phr/patients/usePhrPatients'
import { reviewStateChanged } from '@/phr/review/reviewSummary'
import { errorMessage, numericPayload } from '@/phr/shared'
import { drillOpener, type PhrListPageProps } from '@/phr/shell/phrPages'
import { openRecordId } from '@/phr/shell/phrRoutes'
import {
  type PhrVital,
  type PhrVitalFormData,
  PhrVitalFormSchema,
  PhrVitalResponseSchema,
  PhrVitalsResponseSchema,
} from '@/phr/types'
import { metricCandidates } from '@/phr/vitals/metrics'

const emptyForm: PhrVitalFormData = {
  vital_name: '',
  vital_date: '',
  observed_at: '',
  vital_value: '',
  value_numeric: '',
  value_numeric_secondary: '',
  unit: '',
  secondary_unit: '',
  body_site: '',
  notes: '',
}

/** The form's own words for what Zod would otherwise report in its own. */
const FIELD_MESSAGES: FieldErrors<PhrVitalFormData> = {
  vital_name: 'Vital names are at most 255 characters.',
  vital_value: 'Values are at most 255 characters.',
  unit: 'Units are at most 50 characters.',
  body_site: 'Body sites are at most 100 characters.',
}

type VitalTextField = 'vital_name' | 'vital_date' | 'observed_at' | 'vital_value' | 'value_numeric' | 'value_numeric_secondary' | 'unit' | 'body_site'

const VITAL_FIELDS: ReadonlyArray<{ field: VitalTextField, label: string, props?: ComponentProps<typeof Input> }> = [
  { field: 'vital_name', label: 'Vital Name *', props: { maxLength: 255 } },
  { field: 'vital_date', label: 'Date', props: { type: 'date' } },
  { field: 'observed_at', label: 'Observed At', props: { type: 'datetime-local' } },
  { field: 'vital_value', label: 'Value', props: { maxLength: 255 } },
  { field: 'value_numeric', label: 'Numeric (systolic / primary)', props: { inputMode: 'decimal' } },
  { field: 'value_numeric_secondary', label: 'Secondary numeric (diastolic)', props: { inputMode: 'decimal' } },
  { field: 'unit', label: 'Unit', props: { maxLength: 50 } },
  { field: 'body_site', label: 'Body Site', props: { maxLength: 100 } },
]

interface AddVitalDialogProps {
  patientId: number
  onAdded: (vital: PhrVital) => void
  onClose: () => void
}

/**
 * Adds a reading over the page, so the list and its trends stay where they are. Problems are
 * shown on their fields, with focus on the first; a refused save is shown in the dialog.
 */
function AddVitalDialog({ patientId, onAdded, onClose }: AddVitalDialogProps) {
  const id = useId()
  const formRef = useRef<HTMLFormElement>(null)
  const [form, setForm] = useState<PhrVitalFormData>(emptyForm)
  const [errors, setErrors] = useState<FieldErrors<PhrVitalFormData>>({})
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    focusFirstInvalid(formRef.current)
  }, [errors])

  async function handleSubmit(e: FormEvent<HTMLFormElement>): Promise<void> {
    e.preventDefault()
    setError(null)
    const parsed = PhrVitalFormSchema.safeParse(form)
    if (!parsed.success) {
      setErrors(fieldErrorsFrom(parsed.error, {
        ...FIELD_MESSAGES,
        ...(!form.vital_name.trim() ? { vital_name: "Enter the vital's name, like Weight or Blood Pressure." } : {}),
      }))
      return
    }
    setErrors({})
    setBusy(true)
    try {
      const raw: unknown = await fetchWrapper.post(
        `/api/phr/patients/${patientId}/vitals`,
        numericPayload(parsed.data, ['value_numeric', 'value_numeric_secondary']),
      )
      void reviewStateChanged(patientId)
      onAdded(PhrVitalResponseSchema.parse(raw).vital)
    } catch (err) {
      setError(errorMessage(err))
    } finally {
      setBusy(false)
    }
  }

  return (
    <RecordFormDialog
      title="Add vital"
      description="The vital's name, when it was taken, its value and unit."
      submitLabel="Add vital"
      busy={busy}
      error={error}
      fieldErrors={errors}
      onSubmit={(event) => void handleSubmit(event)}
      onClose={onClose}
      formRef={formRef}
    >
      <div className="grid gap-3 sm:grid-cols-2">
        {VITAL_FIELDS.map(({ field, label, props }) => {
          const inputId = `${id}-${field}`
          const message = errors[field]
          return (
            <div key={field} className="grid gap-1">
              <label htmlFor={inputId} className="text-sm font-medium text-foreground">{label}</label>
              <Input
                {...props}
                id={inputId}
                value={form[field] ?? ''}
                onChange={(event) => setForm({ ...form, [field]: event.target.value })}
                {...(message ? { 'aria-invalid': true, 'aria-describedby': `${inputId}-error` } : {})}
              />
              {message && <p id={`${inputId}-error`} className="text-xs text-destructive">{message}</p>}
            </div>
          )
        })}
      </div>
    </RecordFormDialog>
  )
}

function vitalDate(v: PhrVital): string {
  return (v.observed_at ?? v.vital_date ?? '').slice(0, 10)
}

function trimNumeric(s: string | null | undefined): string {
  if (!s) return ''
  const n = parseFloat(s)
  return isNaN(n) ? s : String(n)
}

/** Whether a two-part reading shows a unit for each part, because they differ. As PhrPatientVital::displayUnit(). */
function statesBothUnits(v: PhrVital): boolean {
  const [first, second] = [v.unit, v.secondary_unit].map((unit) => (unit ?? '').replace(/[[\] ]/g, '').toLowerCase())
  // Where a part is only a limit (">200 mmHg / 13.3 kPa"), the text states both units.
  const stated = (v.value_numeric !== null && v.value_numeric_secondary !== null) || (v.vital_value ?? '').includes(v.secondary_unit ?? '')
  return stated && Boolean(first) && Boolean(second) && first !== second
}

function displayUnit(v: PhrVital): string | null {
  return statesBothUnits(v) ? null : displayUnits(v.unit ?? v.secondary_unit) ?? null
}

function displayValue(v: PhrVital): string {
  if (v.value_numeric !== null && v.value_numeric_secondary !== null) {
    if (statesBothUnits(v)) {
      return `${trimNumeric(v.value_numeric)} ${displayUnits(v.unit)} / ${trimNumeric(v.value_numeric_secondary)} ${displayUnits(v.secondary_unit)}`
    }
    return `${trimNumeric(v.value_numeric)}/${trimNumeric(v.value_numeric_secondary)}`
  }
  if (v.vital_value) {
    return valueWithoutUnit(v.vital_value, v.unit) ?? v.vital_value
  }
  if (v.value_numeric !== null) {
    return trimNumeric(v.value_numeric)
  }
  return '—'
}

export default function VitalsPage({ patientId, onDrill, openRecord }: PhrListPageProps) {
  const [vitals, setVitals] = useState<PhrVital[]>([])
  const knownCanManage = useKnownPatientCanManage(patientId)
  const [canManage, setCanManage] = useState(knownCanManage)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [search, setSearch] = useState('')
  const [sortDir, setSortDir] = useState<'desc' | 'asc'>('desc')
  const [showRejected, setShowRejected] = useState(false)
  const [reviewingId, setReviewingId] = useState<number | null>(null)
  const [adding, setAdding] = useState(false)

  const load = useCallback(async () => {
    setBusy(true)
    setError(null)
    try {
      const rawVitals = await fetchWrapper.get(
        showRejected
          ? `/api/phr/patients/${patientId}/vitals?include_rejected=1`
          : `/api/phr/patients/${patientId}/vitals`,
      )
      const parsed = PhrVitalsResponseSchema.parse(rawVitals)
      setVitals(parsed.vitals)
      setCanManage(parsed.can_manage)
    } catch (err) {
      setError(errorMessage(err))
    } finally {
      setBusy(false)
    }
  }, [patientId, showRejected])

  useEffect(() => {
    void load()
  }, [load])
  useRecordChanges('vitals', patientId, 'detail', () => void load())

  async function reviewVital(vital: PhrVital, decision: PhrReviewDecision): Promise<void> {
    setReviewingId(vital.id)
    setError(null)
    try {
      const raw: unknown = await recordReviewDecision(`/api/phr/patients/${patientId}/vitals/${vital.id}`, decision)
      const updated = PhrVitalResponseSchema.parse(raw).vital
      recordChanged({ resource: 'vitals', patientId, recordId: vital.id, origin: 'list' })
      if (decision === 'rejected' && !showRejected) {
        setVitals((prev) => prev.filter((v) => v.id !== updated.id))
      } else {
        setVitals((prev) => prev.map((v) => (v.id === updated.id ? updated : v)))
      }
    } catch (err) {
      setError(errorMessage(err))
    } finally {
      setReviewingId(null)
    }
  }

  const filtered = useMemo(() => {
    let list = vitals
    if (search.trim()) {
      const q = search.toLowerCase()
      list = list.filter((v) => v.vital_name?.toLowerCase().includes(q))
    }
    return [...list].sort((a, b) => {
      const da = vitalDate(a)
      const db = vitalDate(b)
      return sortDir === 'desc' ? db.localeCompare(da) : da.localeCompare(db)
    })
  }, [vitals, search, sortDir])

  // Skeleton rows on the first load only; a refetch keeps the current rows on screen.
  const firstLoad = busy && vitals.length === 0
  const vitalNames = useMemo(
    () => Array.from(new Set(vitals.map((v) => v.vital_name).filter((name): name is string => Boolean(name)))).sort((a, b) => a.localeCompare(b)),
    [vitals],
  )

  const head = 'px-3 py-2 font-medium text-muted-foreground'
  const columns: RecordColumn<PhrVital>[] = [
    {
      id: 'vital',
      header: 'Vital',
      headerClassName: head,
      className: 'px-3 py-2 font-medium text-foreground',
      cell: (v) => (
        <div className="flex min-w-0 items-start gap-2 wrap-anywhere">
          <span className={`shrink-0 pt-1.5 ${RECORD_ONLY_BELOW_WIDE}`}><ReviewDot status={v.review_status} /></span>
          <div className="min-w-0">
            <div>{v.vital_name ?? '—'}</div>
            <div className={`mt-0.5 flex flex-wrap gap-x-2 text-xs font-normal text-muted-foreground ${RECORD_ONLY_BELOW_MEDIUM}`}>
              <span>{displayValue(v)} {displayUnit(v)}</span>
              <span>{formatDate(vitalDate(v)) || 'No date'}</span>
            </div>
          </div>
        </div>
      ),
    },
    { id: 'value', header: 'Value', showFrom: 'medium', numeric: true, headerClassName: head, className: 'px-3 py-2 font-semibold text-foreground wrap-anywhere', cell: displayValue },
    { id: 'unit', header: 'Unit', showFrom: 'medium', headerClassName: head, className: 'px-3 py-2 text-muted-foreground', cell: (v) => displayUnit(v) ?? '—' },
    { id: 'site', header: 'Body Site', showFrom: 'wide', headerClassName: head, className: 'px-3 py-2 text-muted-foreground', cell: (v) => v.body_site ?? '—' },
    { id: 'date', header: 'Date', fit: true, showFrom: 'medium', headerClassName: head, className: 'px-3 py-2 text-muted-foreground', cell: (v) => formatDate(vitalDate(v)) || '—' },
    {
      id: 'trend',
      showFrom: 'wide',
      header: 'Trend',
      fit: true,
      headerClassName: head,
      className: 'px-3 py-2',
      cell: (v) => {
        const candidates = metricCandidates(v)
        return (
          <div className="flex flex-wrap gap-1">
            {candidates.length === 0 && <span className="text-muted-foreground">—</span>}
            {candidates.map((candidate) => (
              <Button
                key={`${v.id}-${candidate.key}`}
                type="button"
                variant="ghost"
                size="sm"
                className="h-7 px-2 text-xs"
                onClick={() => onDrill?.({ id: 'vitals-trend', instance: candidate.key })}
              >
                {candidate.label} trend
              </Button>
            ))}
          </div>
        )
      },
    },
    {
      id: 'review',
      showFrom: 'wide',
      header: 'Review',
      showWhenAnyRow: (v) => reviewStatusNeedsAttention(v.review_status),
      fit: true,
      headerClassName: head,
      className: 'px-3 py-2',
      cell: (v) => (
        <div className="flex items-center gap-2">
          {reviewStatusBadge(v.review_status)}
          {canManage && (
            <ReviewActions
              status={v.review_status}
              label={v.vital_name ?? 'vital'}
              busy={reviewingId === v.id}
              onReview={(decision) => void reviewVital(v, decision)}
            />
          )}
        </div>
      ),
    },
  ]

  return (
    <div>
      <div className="mb-6 flex items-center justify-between gap-4">
        <div>
          <h1 className="flex items-center gap-2 text-2xl font-semibold text-foreground">
            <HeartPulse className="size-6 text-primary" />
            Vitals
          </h1>
          {vitals.length > 0 && (
            <p className="mt-1 text-sm text-muted-foreground">
              {vitals.length} reading{vitals.length === 1 ? '' : 's'}
              {vitalNames.length > 0 && (
                <span className="ml-2">· {vitalNames.slice(0, 5).join(', ')}</span>
              )}
            </p>
          )}
        </div>
      </div>

      {error && (
        <div className="mb-4 rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">
          {error}
        </div>
      )}

      {canManage && (
        <div className="mb-6">
          <Button type="button" size="sm" variant="outline" onClick={() => setAdding(true)}>
            <Plus className="size-4" aria-hidden="true" />
            Add vital
          </Button>
        </div>
      )}
      {adding && (
        <AddVitalDialog
          patientId={patientId}
          onClose={() => setAdding(false)}
          onAdded={(v) => {
            setVitals((prev) => [v, ...prev])
            setAdding(false)
            // A new reading opens, so its detail shows what was saved.
            onDrill?.({ id: 'vitals-reading-detail', instance: String(v.id) })
          }}
        />
      )}

      <div className="mb-4 flex flex-wrap gap-3">
        <Input
          placeholder="Filter by vital name…"
          aria-label="Filter by vital name"
          data-record-list-filter=""
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          className="max-w-xs"
        />
        <Button
          variant="ghost"
          size="sm"
          onClick={() => setSortDir((d) => (d === 'desc' ? 'asc' : 'desc'))}
        >
          Date {sortDir === 'desc' ? '↓' : '↑'}
        </Button>
        <ShowRejectedToggle showRejected={showRejected} onChange={setShowRejected} disabled={busy} />
      </div>

      {!busy && filtered.length === 0 && (
        <div className="rounded-lg border border-dashed border-border py-12 text-center text-sm text-muted-foreground">
          {vitals.length === 0 ? 'No vitals recorded.' : 'No vitals match the current filter.'}
        </div>
      )}

      {(firstLoad || filtered.length > 0) && (
        <RecordTable
          label="Vitals"
          loading={firstLoad}
          rows={filtered}
          rowId={(v) => String(v.id)}
          columns={columns}
          openRowId={openRecordId(openRecord, 'vitals-reading-detail')}
          onOpen={drillOpener(onDrill, (v: PhrVital) => ({ id: 'vitals-reading-detail', instance: String(v.id) }))}
          className="rounded-lg border border-border"
          tableClassName="w-full text-sm"
          headClassName="border-b border-border bg-muted/40"
          rowClassName="border-b border-border last:border-0 hover:bg-muted/20"
        />
      )}
    </div>
  )
}
