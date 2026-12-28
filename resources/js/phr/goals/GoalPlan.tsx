import { Check, Pencil, Pill } from 'lucide-react'
import { type FormEvent, type ReactElement, useEffect, useId, useState } from 'react'

import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { fetchWrapper } from '@/fetchWrapper'
import { RecordFormDialog } from '@/phr/clinical/RecordFormDialog'
import { medicationDoseText, medicationScheduleText } from '@/phr/medications/medicationRegimen'
import { errorMessage } from '@/phr/shared'
import { patientPageUrl } from '@/phr/shell/phrRoutes'
import { type PhrMedication, PhrMedicationsResponseSchema } from '@/phr/types'

import { type GoalDetail, updateGoal } from './goals'

const MAX_LINES = 20

type Medication = NonNullable<GoalDetail['plan'][number]['medication']>

/** "Atorvastatin 20 mg, nightly"; a name that already states the dose is not given it twice. */
function medicationText(medication: Pick<Medication, 'name' | 'dose' | 'dose_unit' | 'frequency' | 'as_needed' | 'as_needed_reason' | 'rate'>): string {
  const dose = medicationDoseText(medication)
  const name = dose !== '' && !medication.name.toLowerCase().includes(dose.toLowerCase()) ? `${medication.name} ${dose}` : medication.name
  return [name, medicationScheduleText(medication)].filter(Boolean).join(', ')
}

/** What the person does for a goal: medications from the record, and steps in their own words. */
export function GoalPlan({ patientId, goal, canManage, onChanged }: { patientId: number, goal: GoalDetail, canManage: boolean, onChanged: (goal: GoalDetail) => void }): ReactElement {
  const [editing, setEditing] = useState(false)
  return (
    <section aria-labelledby="goal-plan" className="space-y-3 rounded-lg border border-border bg-card px-4 py-4 text-sm sm:px-6">
      <h2 id="goal-plan" className="text-base font-semibold text-foreground">My plan</h2>
      {goal.plan.length === 0 && <p className="text-muted-foreground">What you do toward this goal: a medication, or steps of your own.</p>}
      {goal.plan.length > 0 && (
        <ul className="space-y-2">
          {goal.plan.map((line, index) => (
            <li key={index} className="flex gap-2.5">
              {line.medication
                ? <><Pill className="mt-0.5 size-4 shrink-0 text-muted-foreground" aria-hidden="true" /><span className="min-w-0"><a className="wrap-anywhere text-primary hover:underline" href={patientPageUrl(patientId, 'medications', line.medication.id)}>{medicationText(line.medication)}</a>{line.medication.status && line.medication.status !== 'active' && <span className="text-muted-foreground"> ({line.medication.status})</span>}</span></>
                : <><Check className="mt-0.5 size-4 shrink-0 text-muted-foreground" aria-hidden="true" /><span className="min-w-0 wrap-anywhere text-foreground">{line.text}</span></>}
            </li>
          ))}
        </ul>
      )}
      {canManage && <Button type="button" size="sm" variant="outline" className="max-sm:h-11" onClick={() => setEditing(true)}><Pencil aria-hidden="true" />{goal.plan.length === 0 ? 'Add a plan' : 'Edit plan'}</Button>}
      {editing && <PlanDialog patientId={patientId} goal={goal} onSaved={(changed) => { setEditing(false); onChanged(changed) }} onClose={() => setEditing(false)} />}
    </section>
  )
}

function PlanDialog({ patientId, goal, onSaved, onClose }: { patientId: number, goal: GoalDetail, onSaved: (goal: GoalDetail) => void, onClose: () => void }): ReactElement {
  const id = useId()
  const [medications, setMedications] = useState<PhrMedication[] | null>(null)
  const [chosen, setChosen] = useState<number[]>(() => goal.plan.flatMap((line) => (line.medication ? [line.medication.id] : [])))
  const [steps, setSteps] = useState<{ key: number, text: string }[]>(() => {
    const written = goal.plan.flatMap((line, key) => (line.text !== null && line.medication === null ? [{ key, text: line.text }] : []))
    return written.length > 0 ? written : [{ key: 0, text: '' }]
  })
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    let current = true
    fetchWrapper.get(`/api/phr/patients/${patientId}/medications`).then(
      (raw: unknown) => { if (current) setMedications(PhrMedicationsResponseSchema.parse(raw).medications) },
    ).catch((caught: unknown) => { if (current) setError(errorMessage(caught)) })
    return () => { current = false }
  }, [patientId])

  // Active ones, and any the plan already has: one that has since stopped is still its line.
  const linked = goal.plan.flatMap((line) => (line.medication ? [line.medication] : []))
  const offered: Pick<Medication, 'id' | 'name' | 'dose' | 'dose_unit' | 'frequency' | 'as_needed' | 'as_needed_reason' | 'rate'>[] = [
    ...linked,
    ...(medications ?? []).filter((medication) => medication.status === 'active' && !linked.some((line) => line.id === medication.id)),
  ]

  async function submit(event: FormEvent<HTMLFormElement>): Promise<void> {
    event.preventDefault()
    const plan = [...chosen.map((medicationId) => ({ medication_id: medicationId })), ...steps.map((step) => step.text.trim()).filter(Boolean).map((text) => ({ text }))]
    if (plan.length > MAX_LINES) {
      setError(`A plan has at most ${MAX_LINES} lines.`)
      return
    }
    setBusy(true)
    setError(null)
    try {
      onSaved(await updateGoal(patientId, goal.id, { plan }))
    } catch (caught) {
      setError(errorMessage(caught))
      setBusy(false)
    }
  }

  return (
    <RecordFormDialog title={`My plan: ${goal.name}`} description="Medications from the record, and steps in your own words. Linking a medication does not change it." submitLabel="Save plan" busy={busy} error={error} onSubmit={(event) => void submit(event)} onClose={onClose}>
      <fieldset className="grid gap-2">
        <legend className="mb-2 text-sm font-semibold text-foreground">Medications</legend>
        {medications === null && error === null && <p className="text-sm text-muted-foreground">Loading medications…</p>}
        {medications !== null && offered.length === 0 && <p className="text-sm text-muted-foreground">No active medications in the record.</p>}
        <div className="grid max-h-56 gap-1 overflow-y-auto">
          {offered.map((medication) => (
            <label key={medication.id} className="flex min-h-9 items-center gap-2.5 text-sm text-foreground max-sm:min-h-11">
              <input
                type="checkbox"
                className="size-4 accent-primary"
                checked={chosen.includes(medication.id)}
                onChange={(event) => setChosen((current) => (event.target.checked ? [...current, medication.id] : current.filter((candidate) => candidate !== medication.id)))}
              />
              <span className="min-w-0 wrap-anywhere">{medicationText(medication)}</span>
            </label>
          ))}
        </div>
      </fieldset>
      <fieldset className="grid gap-2">
        <legend className="mb-2 text-sm font-semibold text-foreground">Steps of your own</legend>
        {steps.map((step, index) => (
          <Input
            key={step.key}
            id={`${id}-step-${step.key}`}
            aria-label={`Step ${index + 1}`}
            maxLength={500}
            placeholder={index === 0 ? 'Walk 30 minutes after dinner' : ''}
            value={step.text}
            onChange={(event) => setSteps((current) => current.map((candidate) => (candidate.key === step.key ? { ...candidate, text: event.target.value } : candidate)))}
            className="max-sm:h-11"
          />
        ))}
        <p className="text-xs text-muted-foreground">Clear a step to take it out.</p>
        <div><Button type="button" size="sm" variant="outline" className="max-sm:h-11" onClick={() => setSteps((current) => [...current, { key: Math.max(...current.map((step) => step.key)) + 1, text: '' }])}>Add a step</Button></div>
      </fieldset>
    </RecordFormDialog>
  )
}
