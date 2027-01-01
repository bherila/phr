import type { ComponentProps, FormEvent, ReactElement } from 'react'
import { useState } from 'react'

import { Input } from '@/components/ui/input'
import { fetchWrapper } from '@/fetchWrapper'
import { RecordFormDialog } from '@/phr/clinical/RecordFormDialog'
import { reviewStateChanged } from '@/phr/review/reviewSummary'
import { errorMessage, numericPayload } from '@/phr/shared'
import { type PhrLabResult, type PhrLabResultFormData, PhrLabResultFormSchema, PhrLabResultResponseSchema } from '@/phr/types'

const emptyForm: PhrLabResultFormData = {
  test_name: '',
  analyte: '',
  value: '',
  value_numeric: '',
  unit: '',
  result_datetime: '',
  range_min: '',
  range_max: '',
  abnormal_flag: '',
  notes: '',
  loinc_code: '',
}

interface LabeledInputProps extends Omit<ComponentProps<typeof Input>, 'onChange'> {
  label: string
  onChange: (value: string) => void
}

function LabeledInput({ label, onChange, ...props }: LabeledInputProps) {
  return (
    <label className="grid gap-1 text-sm font-medium text-foreground">
      {label}
      <Input {...props} onChange={(e) => onChange(e.target.value)} />
    </label>
  )
}

interface AddLabDialogProps {
  patientId: number
  onAdded: (result: PhrLabResult) => void
  onClose: () => void
}

export function AddLabDialog({ patientId, onAdded, onClose }: AddLabDialogProps): ReactElement {
  const [form, setForm] = useState<PhrLabResultFormData>(emptyForm)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function handleSubmit(e: FormEvent<HTMLFormElement>): Promise<void> {
    e.preventDefault()
    setError(null)
    const parsed = PhrLabResultFormSchema.safeParse(form)
    if (!parsed.success) {
      setError(parsed.error.issues[0]?.message ?? 'Invalid input.')
      return
    }
    setBusy(true)
    try {
      const raw: unknown = await fetchWrapper.post(
        `/api/phr/patients/${patientId}/lab-results`,
        numericPayload(parsed.data, ['value_numeric', 'range_min', 'range_max']),
      )
      onAdded(PhrLabResultResponseSchema.parse(raw).lab_result)
      void reviewStateChanged(patientId)
      onClose()
    } catch (err) {
      setError(errorMessage(err))
      setBusy(false)
    }
  }

  return (
    <RecordFormDialog
      title="Add lab result"
      description="One test's result, with the range the lab gave."
      submitLabel="Add"
      busy={busy}
      error={error}
      onSubmit={(event) => void handleSubmit(event)}
      onClose={onClose}
    >
      <div className="grid gap-3 sm:grid-cols-2">
        <LabeledInput label="Panel / Test Name" value={form.test_name ?? ''} onChange={(v) => setForm({ ...form, test_name: v })} />
        <LabeledInput label="Analyte *" value={form.analyte} onChange={(v) => setForm({ ...form, analyte: v })} required />
        <LabeledInput label="Value" value={form.value ?? ''} onChange={(v) => setForm({ ...form, value: v })} />
        <LabeledInput label="Value (Numeric)" inputMode="decimal" value={form.value_numeric ?? ''} onChange={(v) => setForm({ ...form, value_numeric: v })} />
        <LabeledInput label="Unit" value={form.unit ?? ''} onChange={(v) => setForm({ ...form, unit: v })} />
        <LabeledInput label="Result Date/Time" type="datetime-local" value={form.result_datetime ?? ''} onChange={(v) => setForm({ ...form, result_datetime: v })} />
        <LabeledInput label="Range Min" inputMode="decimal" value={form.range_min ?? ''} onChange={(v) => setForm({ ...form, range_min: v })} />
        <LabeledInput label="Range Max" inputMode="decimal" value={form.range_max ?? ''} onChange={(v) => setForm({ ...form, range_max: v })} />
        <LabeledInput label="LOINC Code (if the report prints one)" value={form.loinc_code ?? ''} onChange={(v) => setForm({ ...form, loinc_code: v })} />
        <LabeledInput label="Abnormal Flag (H/L/HH/LL/C)" value={form.abnormal_flag ?? ''} onChange={(v) => setForm({ ...form, abnormal_flag: v })} />
      </div>
    </RecordFormDialog>
  )
}
