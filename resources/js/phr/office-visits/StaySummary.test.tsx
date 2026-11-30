import '@testing-library/jest-dom'

import { fireEvent, render, screen, within } from '@testing-library/react'

import StaySummaryPage, { staySummaryUrls } from './StaySummary'

const empty = { items: [], total: 0 }

/** A synthetic stay of Pat Example; no real data. */
const SUMMARY = {
  title: 'Hospital stay summary',
  generated_at: '2026-03-20 12:00:00',
  patient: { id: 42, name: 'Pat Q. Example', birth_date: '2000-01-01' }, // sensitive-scan-ignore: synthetic fixture for "Pat Q. Example", not a real record
  stay: {
    id: 19,
    review_status: 'confirmed',
    visit_type: 'Synthetic hospital admission',
    visit_date: '2026-03-02',
    started_at: '2026-03-02 08:00:00',
    ended_at: '2026-03-06 11:00:00',
    encounter_class: 'IMP',
    encounter_class_label: 'Inpatient encounter',
    encounter_state: 'finished',
    encounter_state_label: 'Finished',
    facility_name: 'Example General Hospital',
    location: null,
    provider_name: 'Alex Attending, MD',
    admitted_from: 'From accident/emergency department',
    discharged_to: 'Home',
    chief_complaint: null,
    assessment: null,
    plan: null,
    diagnoses: [{ code: 'J18.9', name: 'Synthetic pneumonia', primary: true }],
  },
  window: { from: '2026-03-02', to: '2026-03-06', open: false },
  care_team: { items: [{ name: 'Alex Attending, MD', role: 'Attending', role_code: 'ATND', specialty: null, is_primary: true, period_start: null, period_end: null }], total: 1 },
  episodes: { items: [{ id: 3, title: 'Synthetic pneumonia admission', kind: null, status: null, started_at: null, ended_at: null, review_status: 'confirmed' }], total: 1 },
  encounters: {
    items: [
      { id: 18, visit_type: 'Synthetic emergency visit', encounter_class: 'EMER', encounter_class_label: 'Emergency', facility_name: null, started_at: '2026-03-02 02:00:00', ended_at: null, review_status: 'confirmed', is_this_visit: false, episode_ids: [3] },
      { id: 19, visit_type: 'Synthetic hospital admission', encounter_class: 'IMP', encounter_class_label: 'Inpatient encounter', facility_name: 'Example General Hospital', started_at: '2026-03-02 08:00:00', ended_at: '2026-03-06 11:00:00', review_status: 'confirmed', is_this_visit: true, episode_ids: [3] },
    ],
    total: 2,
  },
  medication_changes: {
    items: [{
      kind: 'home',
      medication: { id: 5, name: 'lisinopril 10 mg oral tablet', regimen: '10 mg · oral · once daily', category: 'community', category_label: 'Home', review_status: 'confirmed' },
      steps: [{ id: 7, phase: 'admission', action: 'held', order_medication: null, note: 'Held for acute kidney injury', review_status: 'pending_review' }],
    }],
    total: 1,
  },
  lab_results: {
    items: [
      { id: 30, name: 'Creatinine', panel: null, value: '2.1', unit: 'mg/dL', abnormal_flag: null, reference_range: null, date: '2026-03-03 06:00:00', review_status: 'pending_review', attached: false },
      { id: 31, name: 'Potassium', panel: null, value: '4.1', unit: 'mmol/L', abnormal_flag: null, reference_range: null, date: '2026-03-04 06:00:00', review_status: 'confirmed', attached: true },
    ],
    total: 205,
  },
  vitals: empty,
  procedures: empty,
  clinical_notes: { items: [{ id: 61, title: 'Synthetic discharge summary', document_type: 'discharge_summary', document_type_label: 'Discharge summary', date: null, author_name: null, review_status: 'confirmed' }], total: 1 },
  documents: empty,
  pending_review_count: 2,
}

function jsonResponse(payload: unknown, status = 200): Response {
  return {
    ok: status < 400,
    status,
    statusText: status === 404 ? 'Not Found' : 'OK',
    json: async () => payload,
    text: async () => JSON.stringify(payload),
  } as Response
}

describe('StaySummaryPage', () => {
  afterEach(() => {
    jest.restoreAllMocks()
  })

  it('shows the stay with its sections, labels what is pending review, and offers the PDF', async () => {
    const onDrill = jest.fn()
    const fetchSpy = jest.spyOn(globalThis, 'fetch').mockResolvedValue(jsonResponse({ summary: SUMMARY }))

    render(<StaySummaryPage patientId={42} recordId="19" onDrill={onDrill} />)

    expect(await screen.findByRole('heading', { name: 'Hospital stay summary' })).toBeInTheDocument()
    expect(fetchSpy).toHaveBeenCalledWith('/api/phr/patients/42/office-visits/19/summary', expect.anything())
    expect(screen.getByText('Pat Q. Example')).toBeInTheDocument()
    expect(screen.getByText(/Date of birth/)).toHaveTextContent('2000')
    expect(screen.getByRole('note')).toHaveTextContent('2 records in this summary have not been reviewed yet')
    expect(screen.getByRole('link', { name: /Download PDF/ })).toHaveAttribute('href', '/api/phr/patients/42/office-visits/19/summary/pdf')
    expect(screen.getByText('Example General Hospital')).toBeInTheDocument()

    const labs = within(screen.getByRole('region', { name: 'Labs' }))
    expect(labs.getByText(/Creatinine/)).toBeInTheDocument()
    expect(labs.getByText('Dated during the stay, not attached')).toBeInTheDocument()
    expect(labs.getAllByText('Pending review')).toHaveLength(1)
    expect(labs.getByText('203 more not shown.')).toBeInTheDocument()

    const medications = within(screen.getByRole('region', { name: 'Medication changes' }))
    expect(medications.getByText(/Admission: held/)).toBeInTheDocument()
    expect(medications.getByText('Pending review')).toBeInTheDocument()

    expect(within(screen.getByRole('region', { name: 'Vitals' })).getByText('No vitals attached or dated during this stay.')).toBeInTheDocument()
    expect(within(screen.getByRole('region', { name: 'Encounters in this episode of care' })).getByText('This stay')).toBeInTheDocument()

    fireEvent.click(screen.getByRole('link', { name: 'Synthetic discharge summary' }))
    expect(onDrill).toHaveBeenCalledWith({ id: 'document-viewer', instance: '61' })
    fireEvent.click(screen.getByRole('button', { name: /Back to visit/ }))
    expect(onDrill).toHaveBeenCalledWith({ id: 'office-visit-detail', instance: '19' })
  })

  it('labels a pending order medication beside it, though its step is confirmed (#500)', async () => {
    const change = {
      kind: 'home',
      medication: { id: 6, name: 'metformin 500 mg oral tablet', regimen: null, category: 'community', category_label: 'Home', review_status: 'confirmed' },
      steps: [{
        id: 8, phase: 'admission', action: 'changed', note: null, review_status: 'confirmed',
        order_medication: { id: 9, name: 'insulin lispro sliding scale', regimen: null, category: 'inpatient', category_label: 'Inpatient', review_status: 'pending_review' },
      }],
    }
    jest.spyOn(globalThis, 'fetch').mockResolvedValue(jsonResponse({ summary: { ...SUMMARY, medication_changes: { items: [change], total: 1 } } }))

    render(<StaySummaryPage patientId={42} recordId="19" />)

    const medications = within(await screen.findByRole('region', { name: 'Medication changes' }))
    const step = medications.getByText(/Admission: changed/).closest('li')
    expect(step).toHaveTextContent('insulin lispro sliding scale')
    expect(within(step as HTMLElement).getByText('Pending review')).toBeInTheDocument()
  })

  it('leaves out the notes and documents sections a summary does not carry', async () => {
    const { clinical_notes: _notes, documents: _documents, ...withoutDocuments } = SUMMARY
    jest.spyOn(globalThis, 'fetch').mockResolvedValue(jsonResponse({ summary: { ...withoutDocuments, pending_review_count: 0 } }))

    render(<StaySummaryPage patientId={42} recordId="19" />)

    expect(await screen.findByRole('heading', { name: 'Hospital stay summary' })).toBeInTheDocument()
    expect(screen.queryByRole('region', { name: 'Clinical notes' })).not.toBeInTheDocument()
    expect(screen.queryByRole('note')).not.toBeInTheDocument()
  })

  it('says a summary it cannot read was not found', async () => {
    jest.spyOn(globalThis, 'fetch').mockResolvedValue(jsonResponse({ message: 'Not Found' }, 404))

    render(<StaySummaryPage patientId={42} recordId="99" />)

    expect(await screen.findByText(/Record not found/)).toBeInTheDocument()
  })

  it('names the summary and its PDF by the visit', () => {
    expect(staySummaryUrls(42, 19)).toEqual({
      json: '/api/phr/patients/42/office-visits/19/summary',
      pdf: '/api/phr/patients/42/office-visits/19/summary/pdf',
    })
  })
})
