import { displayUnits } from '@/lib/measureUnits'
import { byNewest, type LatestLab, outOfRange } from '@/phr/labs/labTests'
import { patientPageUrl } from '@/phr/shell/phrRoutes'
import type { PhrAllergy, PhrCondition, PhrDicomStudy, PhrOfficeVisit, PhrVital } from '@/phr/types'
import { metricCandidates } from '@/phr/vitals/metrics'

/** Allergies the person has now. One that was ruled out or recorded by mistake is not one. */
export function currentAllergies(allergies: PhrAllergy[]): PhrAllergy[] {
  return allergies
    .filter((allergy) => allergy.clinical_status === 'active' && !['refuted', 'entered_in_error'].includes(allergy.verification_status))
    .sort((a, b) => Number(b.criticality === 'high') - Number(a.criticality === 'high') || a.substance.localeCompare(b.substance))
}

export function currentConditions(conditions: PhrCondition[]): PhrCondition[] {
  return conditions
    .filter((condition) => ['active', 'recurrence', 'relapse'].includes(condition.clinical_status) && !['refuted', 'entered_in_error'].includes(condition.verification_status))
    .sort((a, b) => byNewest(a.onset_date, b.onset_date) || a.name.localeCompare(b.name))
}

/** The tests worth a card: what is out of range now, newest first, then what is measured most often. */
export function headlineLabs(labs: LatestLab[], limit: number): LatestLab[] {
  const out = outOfRange(labs).sort((a, b) => byNewest(a.latest.at, b.latest.at))
  const followed = labs
    .filter((lab) => lab.standing.state !== 'out' && lab.latest.value !== null)
    .sort((a, b) => b.count - a.count || byNewest(a.latest.at, b.latest.at))
  return [...out, ...followed].slice(0, limit)
}

export interface VitalSeries {
  title: string
  /** As written, with its units only where its two numbers are in different ones. */
  value: string
  unit: string | null
  at: string | null
  latest: PhrVital
  current: number | null
  /** The reading before, as written: "128/82". */
  previous: { value: string, at: string | null } | null
  points: { at: string | null, value: number | null }[]
}

function vitalAt(vital: PhrVital): string | null {
  return vital.observed_at ?? vital.vital_date
}

/** A blood pressure whose two numbers a source gave in different units, as FHIR allows. */
function hasTwoUnits(vital: PhrVital): boolean {
  return new Set(metricCandidates(vital).map((metric) => (metric.unit ?? '').trim().toLowerCase())).size > 1
}

function series(title: string, vitals: PhrVital[], isOne: (vital: PhrVital) => boolean, write: (vital: PhrVital) => string): VitalSeries | null {
  const [latest, ...older] = vitals
    .filter((vital) => vital.review_status !== 'rejected' && vitalAt(vital) !== null && metricCandidates(vital).length > 0 && isOne(vital))
    .sort((a, b) => byNewest(vitalAt(a), vitalAt(b)))
  if (!latest) return null
  const unit = (vital: PhrVital): string => metricCandidates(vital).map((metric) => (metric.unit ?? '').trim().toLowerCase()).join('/')
  // A reading in another unit has no place on the same line.
  const same = [latest, ...older.filter((vital) => unit(vital) === unit(latest))]
  const before = same[1]
  return {
    title,
    value: write(latest),
    unit: hasTwoUnits(latest) ? null : metricCandidates(latest)[0]?.unit ?? null,
    at: vitalAt(latest),
    latest,
    current: metricCandidates(latest)[0]?.value ?? null,
    previous: before ? { value: write(before), at: vitalAt(before) } : null,
    points: same.slice(0, 8).reverse().map((vital) => ({ at: vitalAt(vital), value: metricCandidates(vital)[0]?.value ?? null })),
  }
}

/** Blood pressure and weight, where they are recorded. */
export function headlineVitals(vitals: PhrVital[]): VitalSeries[] {
  return [
    series(
      'Blood pressure',
      vitals,
      (vital) => metricCandidates(vital).map((metric) => metric.key).join() === 'systolic_bp,diastolic_bp',
      (vital) => (hasTwoUnits(vital)
        ? metricCandidates(vital).map((metric) => [metric.value, displayUnits(metric.unit)].filter(Boolean).join(' ')).join(' / ')
        : metricCandidates(vital).map((metric) => metric.value).join('/')),
    ),
    series(
      'Weight',
      vitals,
      (vital) => /^(body )?weight( measured)?$/i.test(vital.vital_name?.trim() ?? ''),
      (vital) => String(metricCandidates(vital)[0]?.value ?? ''),
    ),
  ].filter((item): item is VitalSeries => item !== null)
}

export interface RecentItem {
  key: string
  kind: 'lab' | 'visit' | 'imaging'
  title: string
  detail: string | null
  date: string
  href: string
}

/** What happened lately, newest first. A visit still to come has not happened. */
export function recentItems({ patientId, labs, visits, studies, today, limit }: {
  patientId: number
  labs: LatestLab[]
  visits: PhrOfficeVisit[]
  studies: PhrDicomStudy[]
  /** YYYY-MM-DD */
  today: string
  limit: number
}): RecentItem[] {
  const items: RecentItem[] = []
  const drawn = new Map<string, Set<string>>()
  for (const lab of labs) {
    for (const at of [lab.latest.at, ...lab.recent.map((point) => point.at)]) {
      if (at && !drawn.has(at.slice(0, 10))) drawn.set(at.slice(0, 10), new Set())
    }
    if (lab.latest.at && lab.latest.resulting_lab) drawn.get(lab.latest.at.slice(0, 10))?.add(lab.latest.resulting_lab)
  }
  for (const [date, names] of drawn) {
    items.push({ key: `lab-${date}`, kind: 'lab', title: 'Lab results', detail: [...names].join(', ') || null, date, href: `${patientPageUrl(patientId, 'labs')}?view=reports` })
  }
  for (const visit of visits) {
    const date = visit.visit_started_at ?? visit.visit_date
    if (!date || visit.encounter_state === 'cancelled' || visit.encounter_state === 'entered-in-error') continue
    const by = [visit.provider_name, visit.facility_name].filter(Boolean).join(', ')
    items.push({ key: `visit-${visit.id}`, kind: 'visit', title: visit.visit_type || visit.chief_complaint || 'Visit', detail: by || null, date: date.slice(0, 10), href: patientPageUrl(patientId, 'office-visits', visit.id) })
  }
  for (const study of studies) {
    if (!study.study_date) continue
    items.push({ key: `study-${study.id}`, kind: 'imaging', title: study.description || 'Imaging study', detail: study.modalities, date: study.study_date.slice(0, 10), href: patientPageUrl(patientId, 'imaging', study.id) })
  }
  return items.filter((item) => item.date <= today).sort((a, b) => byNewest(a.date, b.date) || a.key.localeCompare(b.key)).slice(0, limit)
}
