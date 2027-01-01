import { Download, FlaskConical, ImageIcon, Pencil, Stethoscope } from 'lucide-react'
import { type ReactElement, type ReactNode, useMemo, useState } from 'react'

import { RowActionsMenu } from '@/components/record-list/RowActionsMenu'
import { LoadingMessage, SkeletonBlock } from '@/components/record-list/Skeleton'
import { Button } from '@/components/ui/button'
import { formatDate } from '@/lib/dateFormat'
import { displayUnits } from '@/lib/measureUnits'
import { ReviewDot } from '@/phr/clinical/ReviewDot'
import { labelize } from '@/phr/clinical/ui'
import { GoalsResponseSchema } from '@/phr/goals/goals'
import { GoalsSection } from '@/phr/goals/GoalsSection'
import { Sparkline } from '@/phr/labs/LabGlance'
import { latestLabs, outOfRange } from '@/phr/labs/labTests'
import { LabCard, NumberCard } from '@/phr/labs/NumberCard'
import { medicationDoseText, medicationScheduleText } from '@/phr/medications/medicationRegimen'
import { isHomeMedication, matchesMedicationStatus } from '@/phr/medications/medicationSection'
import { patientActions, profileFacts } from '@/phr/patients/patientProfile'
import { PatientProfileDialog } from '@/phr/patients/PatientProfileDialog'
import { useReviewSummary } from '@/phr/review/reviewSummary'
import { patientPageUrl } from '@/phr/shell/phrRoutes'
import {
  PhrAllergiesResponseSchema,
  PhrConditionsResponseSchema,
  PhrDicomStudiesResponseSchema,
  PhrLabTestsResponseSchema,
  PhrMedicationsResponseSchema,
  PhrOfficeVisitsResponseSchema,
  type PhrPatient,
  PhrPatientResponseSchema,
  PhrVitalsResponseSchema,
} from '@/phr/types'

import { ExportDialog } from './ExportDialog'
import { currentAllergies, currentConditions, headlineLabs, headlineVitals, type RecentItem, recentItems, type VitalSeries } from './summaryFacts'
import { UpcomingPanel } from './UpcomingPanel'
import { type Section, useSection } from './useSection'

const MAX_FACTS = 6
const MAX_LAB_CARDS = 6
const MAX_MEDICATIONS = 6
const MAX_RECENT = 6

const LINK = 'text-sm font-medium text-primary hover:underline focus-visible:outline-2 focus-visible:outline-ring'

/** This device's calendar day, as records write one. */
function calendarDay(date: Date): string {
  return [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'), String(date.getDate()).padStart(2, '0')].join('-')
}

/** What a part shows while it loads, when it could not load, and once it has. */
function Loaded<T>({ section, what, rows = 2, children }: { section: Section<T>, what: string, rows?: number, children: (data: T) => ReactNode }): ReactElement {
  if (section.state === 'loading') {
    return (
      <div aria-busy="true" className="grid gap-2 text-sm">
        <LoadingMessage>Loading {what}</LoadingMessage>
        {Array.from({ length: rows }, (_, index) => <SkeletonBlock key={index} className="w-2/3" />)}
      </div>
    )
  }
  if (section.state === 'failed') {
    return (
      <p role="alert" className="text-sm text-foreground">
        Could not load {what}. <button type="button" className={LINK} onClick={section.retry}>Try again</button>
      </p>
    )
  }
  return <>{children(section.data)}</>
}

function Card({ title, link, children }: { title: string, link?: { href: string, label: string }, children: ReactNode }): ReactElement {
  return (
    <section aria-label={title} className="min-w-0 rounded-lg border border-border bg-card">
      <div className="flex min-h-12 flex-wrap items-center justify-between gap-x-4 border-b border-border px-4 py-2">
        <h2 className="text-base font-semibold text-card-foreground">{title}</h2>
        {link && <a href={link.href} className={LINK}>{link.label}</a>}
      </div>
      {children}
    </section>
  )
}

/** Allergies or conditions: every one that fits, by name, each opening its own record. */
function Facts<Item extends { id: number, review_status?: Parameters<typeof ReviewDot>[0]['status'] }>({ title, items, name, detail, href, all }: {
  title: string
  items: Item[]
  name: (item: Item) => string
  detail: (item: Item) => string
  href: (item: Item) => string
  all: string
}): ReactElement {
  if (items.length === 0) return <p className="text-sm text-muted-foreground">None recorded</p>
  return (
    <ul className="grid gap-1.5 text-sm">
      {items.slice(0, MAX_FACTS).map((item) => (
        <li key={item.id} className="min-w-0 wrap-anywhere">
          <a href={href(item)} className="font-medium text-foreground hover:underline">{name(item)}</a>
          {detail(item) && <span className="text-muted-foreground"> {detail(item)}</span>}
          <span className="ml-2 inline-flex align-middle"><ReviewDot status={item.review_status} /></span>
        </li>
      ))}
      {items.length > MAX_FACTS && <li><a href={all} className={LINK}>All {items.length} {title.toLowerCase()}</a></li>}
    </ul>
  )
}

function VitalCard({ patientId, vital }: { patientId: number, vital: VitalSeries }): ReactElement {
  return (
    <NumberCard
      href={patientPageUrl(patientId, 'vitals')}
      title={vital.title}
      value={vital.value}
      unit={displayUnits(vital.unit)}
      date={vital.at}
      reviewStatus={vital.latest.review_status}
      chart={<Sparkline points={vital.points} className="max-w-28 shrink" />}
      footer={vital.previous && <>Before: {vital.previous.value}{vital.previous.at && <span className="whitespace-nowrap"> on {formatDate(vital.previous.at)}</span>}</>}
    />
  )
}

const RECENT_ICON: Record<RecentItem['kind'], typeof FlaskConical> = { lab: FlaskConical, visit: Stethoscope, imaging: ImageIcon }

/**
 * The page a record opens on: what a clinician would ask first, what is waiting, the latest
 * numbers, and what is taken now. Each part loads and fails on its own.
 */
export default function SummaryPage({ patientId }: { patientId: number }) {
  const api = `/api/phr/patients/${patientId}`
  const review = useReviewSummary(patientId)?.summary ?? null
  const patientSection = useSection(api, PhrPatientResponseSchema)
  const allergies = useSection(`${api}/allergies`, PhrAllergiesResponseSchema)
  const conditions = useSection(`${api}/conditions`, PhrConditionsResponseSchema)
  const labTests = useSection(`${api}/lab-trends`, PhrLabTestsResponseSchema)
  const vitals = useSection(`${api}/vitals`, PhrVitalsResponseSchema)
  const medications = useSection(`${api}/medications`, PhrMedicationsResponseSchema)
  const visits = useSection(`${api}/office-visits`, PhrOfficeVisitsResponseSchema)
  const studies = useSection(`${api}/dicom/studies`, PhrDicomStudiesResponseSchema)
  const goals = useSection(`${api}/goals`, GoalsResponseSchema)
  const [saved, setSaved] = useState<PhrPatient | null>(null)
  const [profileOpen, setProfileOpen] = useState(false)
  const [exportOpen, setExportOpen] = useState(false)
  const [today] = useState(() => calendarDay(new Date()))

  const patient = saved?.id === patientId ? saved : patientSection.state === 'ready' ? patientSection.data.patient : null
  const facts = patient ? profileFacts(patient) : []
  const actions = patient ? patientActions(patient, { onEditProfile: () => setProfileOpen(true) }) : []

  const labs = useMemo(() => (labTests.state === 'ready' ? latestLabs(labTests.data) : []), [labTests])
  const vitalCards = useMemo(() => (vitals.state === 'ready' ? headlineVitals(vitals.data.vitals) : []), [vitals])
  const labCards = useMemo(() => headlineLabs(labs, MAX_LAB_CARDS - vitalCards.length), [labs, vitalCards])
  const outCount = useMemo(() => outOfRange(labs).length, [labs])

  const recentSections = [labTests, visits, studies]
  const recentFailed = recentSections.filter((section) => section.state === 'failed')
  const recentLoading = recentSections.some((section) => section.state === 'loading')
  const recent = recentItems({
    patientId,
    labs,
    visits: visits.state === 'ready' ? visits.data.office_visits : [],
    studies: studies.state === 'ready' ? studies.data.studies : [],
    today,
    limit: MAX_RECENT,
  })

  return (
    <div className="@container">
      <div className="mb-6 flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0 flex-[1_1_320px]">
          <h1 className="text-2xl font-semibold text-foreground wrap-anywhere">
            {patient?.display_name ?? (patientSection.state === 'loading' ? <><span className="sr-only">Summary</span><SkeletonBlock className="w-48" /></> : 'Summary')}
          </h1>
          {patientSection.state === 'loading' && patient === null
            ? <SkeletonBlock className="mt-1 w-72 max-w-full text-sm" />
            : facts.length > 0 && <p className="mt-1 text-sm text-muted-foreground">{facts.join(' · ')}</p>}
          {patientSection.state === 'failed' && patient === null && (
            <p role="alert" className="mt-1 text-sm text-foreground">
              Could not load the profile. <button type="button" className={LINK} onClick={patientSection.retry}>Try again</button>
            </p>
          )}
        </div>
        {patient && actions.length > 0 && (
          <div className="flex items-center gap-2">
            {patient.can_share && (
              <Button type="button" variant="outline" size="sm" className="max-sm:h-11" onClick={() => setExportOpen(true)}>
                <Download className="size-4" aria-hidden="true" />
                Export
              </Button>
            )}
            <Button type="button" variant="outline" size="sm" className="max-sm:h-11" onClick={() => setProfileOpen(true)}>
              <Pencil className="size-4" aria-hidden="true" />
              Edit profile
            </Button>
            {actions.length > 1 && (
              <RowActionsMenu label={patient.display_name ?? 'this patient'} actions={actions.slice(1)} />
            )}
          </div>
        )}
      </div>

      {patient && (
        <PatientProfileDialog open={profileOpen} onOpenChange={setProfileOpen} patient={patient} onSaved={setSaved} />
      )}
      {exportOpen && <ExportDialog patientId={patientId} onClose={() => setExportOpen(false)} />}

      <div className="space-y-6">
        <div className="grid gap-6 rounded-lg border border-border bg-card p-4 @[560px]:grid-cols-2">
          <section aria-labelledby="summary-allergies" className="min-w-0">
            <h2 id="summary-allergies" className="mb-2 text-sm font-medium text-muted-foreground"><a href={patientPageUrl(patientId, 'allergies')} className="hover:underline">Allergies</a></h2>
            <Loaded section={allergies} what="allergies">
              {(data) => (
                <Facts
                  title="Allergies"
                  items={currentAllergies(data.allergies)}
                  name={(allergy) => allergy.substance}
                  detail={(allergy) => [allergy.reaction, allergy.criticality === 'high' ? 'High risk' : null].filter(Boolean).join(' · ')}
                  href={(allergy) => patientPageUrl(patientId, 'allergies', allergy.id)}
                  all={patientPageUrl(patientId, 'allergies')}
                />
              )}
            </Loaded>
          </section>
          <section aria-labelledby="summary-conditions" className="min-w-0">
            <h2 id="summary-conditions" className="mb-2 text-sm font-medium text-muted-foreground"><a href={patientPageUrl(patientId, 'conditions')} className="hover:underline">Conditions</a></h2>
            <Loaded section={conditions} what="conditions">
              {(data) => (
                <Facts
                  title="Conditions"
                  items={currentConditions(data.conditions)}
                  name={(condition) => condition.name}
                  detail={(condition) => (condition.onset_date ? `since ${formatDate(condition.onset_date)}` : '')}
                  href={(condition) => patientPageUrl(patientId, 'conditions', condition.id)}
                  all={patientPageUrl(patientId, 'conditions')}
                />
              )}
            </Loaded>
          </section>
        </div>

        <UpcomingPanel patientId={patientId} pendingReview={review?.total ?? null} />

        <GoalsSection patientId={patientId} goals={goals} />

        <section aria-labelledby="summary-numbers">
          <div className="mb-3 flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
            <h2 id="summary-numbers" className="text-base font-semibold text-foreground">Latest numbers</h2>
            {labs.length > 0 && (
              <a href={patientPageUrl(patientId, 'labs')} className={LINK}>
                {outCount === 0 ? `All ${labs.length} lab tests` : `${outCount} of ${labs.length} lab tests out of range`}
              </a>
            )}
          </div>
          <Loaded section={labTests} what="lab results">
            {() => labCards.length + vitalCards.length === 0 && vitals.state === 'ready'
              ? <p className="rounded-lg border border-border bg-card p-4 text-sm text-muted-foreground">{labs.length === 0 ? 'No lab results, blood pressure or weight recorded.' : 'No lab result is a number, and none is out of range.'}</p>
              : null}
          </Loaded>
          {labCards.length + vitalCards.length > 0 && (
            <ul className="grid gap-3 @[560px]:grid-cols-2 @[960px]:grid-cols-3">
              {labCards.map((lab) => <li key={lab.trend} className="grid min-w-0"><LabCard patientId={patientId} lab={lab} /></li>)}
              {vitalCards.map((vital) => <li key={vital.title} className="grid min-w-0"><VitalCard patientId={patientId} vital={vital} /></li>)}
            </ul>
          )}
          {vitals.state === 'failed' && <div className="mt-3"><Loaded section={vitals} what="vitals">{() => null}</Loaded></div>}
        </section>

        <div className="grid items-start gap-6 @[960px]:grid-cols-2">
          <Card title="Taking now" link={{ href: patientPageUrl(patientId, 'medications'), label: 'All medications' }}>
            {medications.state !== 'ready' ? <div className="px-4 py-3"><Loaded section={medications} what="medications" rows={4}>{() => null}</Loaded></div> : (() => {
              const taking = medications.data.medications.filter((medication) => isHomeMedication(medication) && matchesMedicationStatus(medication, 'active'))
              if (taking.length === 0) return <p className="px-4 py-3 text-sm text-muted-foreground">No current medications recorded.</p>
              return (
                <ul className="divide-y divide-border text-sm">
                  {taking.slice(0, MAX_MEDICATIONS).map((medication) => {
                    const schedule = [medicationScheduleText(medication), medication.reason_for_use].filter(Boolean).join(' · ')
                    return (
                      <li key={medication.id} className="px-4 py-3 wrap-anywhere">
                        <a href={patientPageUrl(patientId, 'medications', medication.id)} className="font-medium text-foreground hover:underline">{medication.name}</a>
                        <span className="text-foreground"> {displayUnits(medicationDoseText(medication))}</span>
                        <span className="ml-2 inline-flex align-middle"><ReviewDot status={medication.review_status} /></span>
                        {(schedule || medication.status === 'on_hold') && (
                          <p className="mt-0.5 text-xs text-muted-foreground">{[medication.status === 'on_hold' ? labelize('on_hold') : null, schedule].filter(Boolean).join(' · ')}</p>
                        )}
                      </li>
                    )
                  })}
                  {taking.length > MAX_MEDICATIONS && <li className="px-4 py-3 text-muted-foreground">and {taking.length - MAX_MEDICATIONS} more</li>}
                </ul>
              )
            })()}
          </Card>

          <Card title="Recent" link={{ href: patientPageUrl(patientId, 'office-visits'), label: 'All visits' }}>
            {recent.length > 0 && (
              <ul className="divide-y divide-border text-sm">
                {recent.map((item) => {
                  const Icon = RECENT_ICON[item.kind]
                  return (
                    <li key={item.key} className="flex items-start gap-3 px-4 py-3">
                      <Icon className="mt-0.5 size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
                      <div className="min-w-0 flex-1 wrap-anywhere">
                        <a href={item.href} className="font-medium text-foreground hover:underline">{item.title}</a>
                        {item.detail && <p className="mt-0.5 text-xs text-muted-foreground">{item.detail}</p>}
                      </div>
                      <span className="shrink-0 text-xs/5 text-muted-foreground">{formatDate(item.date)}</span>
                    </li>
                  )
                })}
              </ul>
            )}
            {recentLoading && recent.length === 0 && <div className="px-4 py-3"><Loaded section={{ state: 'loading' }} what="recent records" rows={4}>{() => null}</Loaded></div>}
            {!recentLoading && recent.length === 0 && recentFailed.length === 0 && <p className="px-4 py-3 text-sm text-muted-foreground">No labs, visits or imaging recorded.</p>}
            {recentFailed.length > 0 && (
              <p role="alert" className="border-t border-border px-4 py-3 text-sm text-foreground first:border-0">
                Some recent records could not be loaded. <button type="button" className={LINK} onClick={() => recentFailed.forEach((section) => section.retry())}>Try again</button>
              </p>
            )}
          </Card>
        </div>
      </div>
    </div>
  )
}
