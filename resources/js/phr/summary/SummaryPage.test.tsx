import '@testing-library/jest-dom'

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'

import { goal } from '@/phr/goals/testGoals'
import { PhrPatientsProvider } from '@/phr/patients/usePhrPatients'
import type { PhrPatient } from '@/phr/types'

import SummaryPage from './SummaryPage'

const mockGet = jest.fn()
const mockPatch = jest.fn()
const mockPost = jest.fn()
let mockReview: { summary: { total: number, sections: object, ai_results: number }, canManage: boolean } | null = null

jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: {
    get: (...args: unknown[]) => mockGet(...args),
    patch: (...args: unknown[]) => mockPatch(...args),
    post: (...args: unknown[]) => mockPost(...args),
  },
}))
jest.mock('@/phr/review/reviewSummary', () => ({
  ...jest.requireActual('@/phr/review/reviewSummary'),
  useReviewSummary: () => mockReview,
}))

function patient(overrides: Partial<PhrPatient> = {}): PhrPatient {
  return {
    id: 7, owner_user_id: 1, display_name: 'Sam Rivera', relationship: 'Child', birth_date: '2016-04-09', sex_at_birth: 'Male', notes: null, // sensitive-scan-ignore: synthetic fixture
    real_names: ['RIVERA, SAM'], archived_at: null, created_at: null, updated_at: null, access_level: 'owner', can_manage: true, can_share: true, access_grants: [],
    ...overrides,
  }
}

const EMPTY: Record<string, unknown> = {
  '/allergies': { allergies: [], can_manage: true },
  '/conditions': { conditions: [], can_manage: true },
  '/lab-trends': { tests: [], unmatched: [], panels: [] },
  '/vitals': { vitals: [], can_manage: true },
  '/medications': { medications: [], can_manage: true },
  '/office-visits': { office_visits: [], can_manage: true },
  '/dicom/studies': { studies: [], can_manage: true },
  '/goals': { goals: [], can_manage: true },
  '/reminders': { reminders: [], hidden_count: 0, as_of: '2026-11-30', refill_lead_days: 7, can_manage: true },
}

/** Answers the page's requests; a value that is an Error refuses that one. */
function serve(target: PhrPatient, answers: Record<string, unknown> = {}): void {
  mockGet.mockImplementation((url: string) => {
    if (url === '/api/phr/patients/7') return Promise.resolve({ patient: target })
    if (url === '/api/phr/patients') return Promise.resolve({ patients: [target] })
    const path = url.replace('/api/phr/patients/7', '')
    const answer = answers[path] ?? EMPTY[path]
    return answer === undefined || answer instanceof Error ? Promise.reject(answer ?? new Error(`Unexpected GET ${url}`)) : Promise.resolve(answer)
  })
}

function region(name: string) {
  return within(screen.getByRole('region', { name }))
}

beforeEach(() => {
  mockGet.mockReset()
  mockPatch.mockReset()
  mockPost.mockReset()
  mockReview = null
})

describe('SummaryPage profile', () => {
  it('shows who the patient is and edits the profile without leaving the record', async () => {
    serve(patient())
    mockPatch.mockResolvedValueOnce({ patient: patient({ display_name: 'Samuel Rivera', relationship: 'Son' }) })
    render(<PhrPatientsProvider><SummaryPage patientId={7} /></PhrPatientsProvider>)

    expect(await screen.findByRole('heading', { name: 'Sam Rivera' })).toBeInTheDocument()
    expect(screen.getByText(/^Child · born 2016-04-09 \(\d+ y\) · Male · 1 name on documents$/)).toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Edit profile' }))
    const dialog = await screen.findByRole('dialog', { name: 'Edit profile' })
    fireEvent.change(within(dialog).getByLabelText('Name *'), { target: { value: 'Samuel Rivera' } })
    fireEvent.change(within(dialog).getByLabelText('Relationship'), { target: { value: 'Son' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Save' }))

    expect(await screen.findByRole('heading', { name: 'Samuel Rivera' })).toBeInTheDocument()
    expect(mockPatch).toHaveBeenCalledWith('/api/phr/patients/7', expect.objectContaining({ display_name: 'Samuel Rivera', relationship: 'Son' }))
    expect(screen.getByText(/^Son · born/)).toBeInTheDocument()
  })

  it('offers sharing, export and deletion to the owner beside Edit profile', async () => {
    serve(patient())
    render(<PhrPatientsProvider><SummaryPage patientId={7} /></PhrPatientsProvider>)
    fireEvent.click(await screen.findByRole('button', { name: 'More actions for Sam Rivera' }))
    expect((await screen.findAllByRole('menuitem')).map((item) => item.textContent)).toEqual(['Sharing and access', 'Export or back up', 'Delete patient…'])
  })

  it('lets a manager edit the profile but not reach owner actions, and a viewer neither', async () => {
    serve(patient({ access_level: 'manager', can_share: false }))
    const { unmount } = render(<PhrPatientsProvider><SummaryPage patientId={7} /></PhrPatientsProvider>)
    expect(await screen.findByRole('button', { name: 'Edit profile' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /More actions/ })).toBeNull()
    unmount()

    serve(patient({ access_level: 'viewer', can_manage: false, can_share: false }))
    render(<PhrPatientsProvider><SummaryPage patientId={7} /></PhrPatientsProvider>)
    await screen.findByRole('heading', { name: 'Sam Rivera' })
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Edit profile' })).toBeNull())
  })
})

describe('SummaryPage overview', () => {
  const allergy = (id: number, substance: string, extra: Record<string, unknown> = {}): Record<string, unknown> => ({
    id, patient_id: 7, user_id: 1, substance, rxnorm_code: null, snomed_code: null, category: null, criticality: null, clinical_status: 'active', verification_status: 'confirmed',
    reaction: null, severity: null, notes: null, raw_text: null, created_at: null, updated_at: null, ...extra,
  })
  const labTest = (key: string, name: string, value: number, extra: Record<string, unknown> = {}): Record<string, unknown> => ({
    key, name, unit: '%', panels: [], count: 2,
    latest: {
      result_id: 2, result_ids: [2], at: '2026-05-01 08:00:00', date_only: true, value, comparator: null, converted: false, range_min: null, range_max: 5.6, range_min_inclusive: null, range_max_inclusive: null,
      loinc_code: null, source_name: name, source_value: String(value), source_unit: '%', source_range: '<5.6', panel: null, abnormal_flag: null, resulting_lab: 'Lab A', review_status: 'confirmed', matched_by: 'loinc',
    },
    recent: [{ result_id: 1, at: '2025-05-01 08:00:00', value: 6.4 }, { result_id: 2, at: '2026-05-01 08:00:00', value }],
    previous: { at: '2025-05-01 08:00:00', value: 6.4 },
    ...extra,
  })

  it('leads with allergies and conditions, what waits, and the latest of each number', async () => {
    mockReview = { summary: { total: 4, sections: {}, ai_results: 0 }, canManage: true }
    serve(patient(), {
      '/allergies': { allergies: [allergy(1, 'Tree pollen'), allergy(2, 'Penicillin', { criticality: 'high', reaction: 'Hives' }), allergy(3, 'Latex', { clinical_status: 'resolved' }), allergy(4, 'Peanut', { verification_status: 'refuted' })], can_manage: true },
      '/lab-trends': { tests: [labTest('a1c', 'Hemoglobin A1c', 6), labTest('other', 'Other test', 5)], unmatched: [], panels: [] },
    })
    render(<SummaryPage patientId={7} />)

    const allergies = await screen.findByRole('link', { name: 'Penicillin' })
    expect(allergies.closest('li')).toHaveTextContent('Penicillin Hives · High risk')
    expect(region('Allergies').getAllByRole('listitem').map((item) => item.textContent)).toEqual([expect.stringContaining('Penicillin'), expect.stringContaining('Tree pollen')])
    expect(region('Conditions').getByText('None recorded')).toBeInTheDocument()

    expect(region('To do').getByText('4 records are waiting for review')).toBeInTheDocument()
    expect(region('To do').getByRole('link', { name: 'Review' })).toHaveAttribute('href', '/phr/patient/7/review')

    // Two of its results were out of range; the test counts once.
    const numbers = region('Latest numbers')
    expect(numbers.getByRole('link', { name: '1 of 2 lab tests out of range' })).toHaveAttribute('href', '/phr/patient/7/labs')
    expect(numbers.getByRole('link', { name: /^Hemoglobin A1c/ })).toHaveTextContent(/6 ?%.*Above 5\.6.*Down from 6\.4 on 2025-05-01/)
  })

  it('never shows a part that could not load as nothing recorded, and keeps the rest', async () => {
    serve(patient(), { '/allergies': new Error('Server error'), '/dicom/studies': new Error('Server error') })
    render(<SummaryPage patientId={7} />)

    expect(await region('Allergies').findByRole('alert')).toHaveTextContent('Could not load allergies.')
    expect(region('Allergies').queryByText('None recorded')).toBeNull()
    expect(region('Conditions').getByText('None recorded')).toBeInTheDocument()
    expect(region('Recent').getByRole('alert')).toHaveTextContent('Some recent records could not be loaded.')
    expect(region('Recent').queryByText(/No labs, visits or imaging/)).toBeNull()

    serve(patient())
    fireEvent.click(region('Allergies').getByRole('button', { name: 'Try again' }))
    expect(await region('Allergies').findByText('None recorded')).toBeInTheDocument()
  })

  it('exports from a dialog, and asks for past exports only when it opens', async () => {
    const made = { id: 5, patient_id: 7, formats: ['fhir', 'pdf'], format: 'zip', status: 'ready', filename: 'record.zip', file_size_bytes: 10, error_message: null, generated_at: null, expires_at: null, created_at: null, download_url: '/download/5' }
    serve(patient(), { '/exports': { exports: [] } })
    mockPost.mockResolvedValue({ export: made })
    render(<SummaryPage patientId={7} />)
    fireEvent.click(await screen.findByRole('button', { name: 'Export' }))
    const dialog = within(await screen.findByRole('dialog', { name: 'Export the record' }))
    expect(mockGet.mock.calls.filter(([url]) => String(url).endsWith('/exports'))).toHaveLength(1)

    expect(dialog.getByRole('checkbox', { name: /^ZIP/ })).toBeChecked()
    fireEvent.click(dialog.getByRole('checkbox', { name: /^FHIR/ }))
    fireEvent.click(dialog.getByRole('checkbox', { name: /^PDF/ }))
    expect(dialog.getByRole('checkbox', { name: /^ZIP/ })).not.toBeChecked()
    fireEvent.click(dialog.getByRole('button', { name: 'Generate' }))
    expect(await dialog.findByRole('link', { name: 'Download' })).toHaveAttribute('href', '/download/5')
    expect(mockPost).toHaveBeenCalledWith('/api/phr/patients/7/exports', { formats: ['fhir', 'pdf'] })
  })

  it('shows goals in progress, and nothing where there are none', async () => {
    serve(patient(), { '/goals': { goals: [goal(), goal({ id: 9, name: 'Synthetic finished', status: 'finished', finished_on: '2026-07-18', progress: { state: 'finished' } })], can_manage: true } })
    const { unmount } = render(<SummaryPage patientId={7} />)
    expect(await screen.findByText('8 to go')).toBeInTheDocument()
    expect(region('Goals').getByRole('link', { name: /Weight/ })).toHaveAttribute('href', '/phr/patient/7/goals/5')
    expect(region('Goals').getByRole('link', { name: 'All goals' })).toHaveAttribute('href', '/phr/patient/7/goals')
    expect(region('Goals').getAllByRole('listitem')).toHaveLength(1)
    unmount()

    serve(patient())
    render(<SummaryPage patientId={7} />)
    await screen.findByText(/coming up/)
    expect(screen.queryByRole('region', { name: 'Goals' })).toBeNull()
  })

  it('makes only the requests the server preloads', async () => {
    serve(patient())
    render(<SummaryPage patientId={7} />)
    await screen.findByRole('heading', { name: 'Sam Rivera' })
    const requested = [...new Set(mockGet.mock.calls.map(([url]) => String(url).replace('/api/phr/patients/7', '')))].sort()
    // PhrPreloadPlan::listUrls('summary') is the same list.
    expect(requested).toEqual(['', ...Object.keys(EMPTY)].sort())
  })
})
