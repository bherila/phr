import '@testing-library/jest-dom'

import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'

import { recordChanged } from '@/phr/clinical/recordChanges'
import LabsPage from '@/phr/labs/LabsPage'

const mockGet = jest.fn()
const mockPost = jest.fn()

jest.mock('@/phr/imports/ehi/EhiPendingBanner', () => ({
  EhiPendingBanner: ({ mapping }: { mapping: string }) => <div data-testid="ehi-pending" data-mapping={mapping} />,
}))

jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: {
    get: (...args: unknown[]) => mockGet(...args),
    post: (...args: unknown[]) => mockPost(...args),
  },
}))

function makeLabResult(overrides: Record<string, unknown> = {}): Record<string, unknown> {
  return {
    id: 321,
    patient_id: 42,
    user_id: 7,
    test_name: 'Comprehensive Metabolic Panel',
    collection_datetime: '2026-05-19 08:00:00',
    result_datetime: '2026-05-19 09:00:00',
    result_status: null,
    ordering_provider: null,
    resulting_lab: null,
    analyte: 'Glucose',
    value: '111',
    value_numeric: '111',
    unit: 'mg/dL',
    range_min: '70.0000000000',
    range_max: '9999999.0000000000',
    range_unit: 'mg/dL',
    reference_range_text: null,
    normal_value: null,
    abnormal_flag: 'H',
    message_from_provider: null,
    result_comment: null,
    lab_director: null,
    source: null,
    notes: null,
    created_at: '2026-05-19 09:05:00',
    updated_at: '2026-05-19 09:05:00',
    ...overrides,
  }
}

describe('LabsPage', () => {
  beforeEach(() => {
    mockGet.mockReset()
    mockPost.mockReset()
    mockGet.mockResolvedValue({
      lab_results: [makeLabResult()],
      can_manage: false,
    })
  })

  it('tells the page about lab results waiting in an EHI import', async () => {
    render(<LabsPage patientId={42} onDrill={jest.fn()} />)

    expect(await screen.findByTestId('ehi-pending')).toHaveAttribute('data-mapping', 'lab_result')
  })

  it('shows a unit the source wrote in the value once', async () => {
    mockGet.mockResolvedValue({ lab_results: [makeLabResult({ value: '111 mg/dL', abnormal_flag: null })], can_manage: false })
    const { container } = render(<LabsPage patientId={42} onDrill={jest.fn()} />)

    expect(await screen.findByText('70–∞ mg/dL')).toBeInTheDocument()
    expect(container).not.toHaveTextContent(/mg\/dL\s*mg\/dL/)
    expect(container).toHaveTextContent('111')
  })

  it('drills to lab panel detail when a row is clicked', async () => {
    const onDrill = jest.fn()

    render(<LabsPage patientId={42} onDrill={onDrill} />)

    expect(await screen.findByText('70–∞ mg/dL')).toBeInTheDocument()

    fireEvent.click(screen.getByText('Glucose'))

    await waitFor(() => {
      expect(onDrill).toHaveBeenCalledWith({ id: 'lab-panel-detail', instance: '321' })
    })
  })

  it('groups repeated panels and keeps singleton panels in Other', async () => {
    mockGet.mockResolvedValueOnce({
      lab_results: [
        makeLabResult({
          id: 401,
          test_name: 'Basic Metabolic Panel',
          analyte: 'Sodium',
          value: '139',
          value_numeric: '139',
          unit: 'mmol/L',
          range_min: '135.0000000000',
          range_max: '145.0000000000',
          range_unit: 'mmol/L',
          abnormal_flag: null,
        }),
        makeLabResult({
          id: 402,
          test_name: 'Basic Metabolic Panel',
          analyte: 'Glucose',
          value: '92',
          value_numeric: '92',
          unit: 'mg/dL',
          range_min: '70.0000000000',
          range_max: '99.0000000000',
          range_unit: 'mg/dL',
          abnormal_flag: null,
        }),
        makeLabResult({
          id: 403,
          test_name: 'HIV Antibody',
          analyte: 'HIV Ag/Ab Combo',
          value: 'NEG',
          value_numeric: null,
          unit: null,
          range_min: null,
          range_max: null,
          range_unit: null,
          abnormal_flag: null,
        }),
      ],
      can_manage: false,
    })

    render(<LabsPage patientId={42} />)

    const panelSection = await screen.findByRole('region', { name: 'Basic Metabolic Panel lab results' })
    expect(within(panelSection).getByText('Sodium')).toBeInTheDocument()
    expect(within(panelSection).getByText('Glucose')).toBeInTheDocument()
    expect(within(panelSection).queryByText('Panel')).not.toBeInTheDocument()
    expect(within(panelSection).getAllByText('Basic Metabolic Panel')).toHaveLength(1)

    const otherSection = screen.getByRole('region', { name: 'Other lab results' })
    expect(within(otherSection).getAllByText('HIV Ag/Ab Combo').length).toBeGreaterThan(0)
    expect(within(otherSection).getAllByText('HIV Antibody').length).toBeGreaterThan(0)
    expect(within(otherSection).getByText('Panel')).toBeInTheDocument()
  })

  it('orders sections by the active date sort, not always last for Other', async () => {
    mockGet.mockResolvedValueOnce({
      lab_results: [
        makeLabResult({
          id: 501,
          test_name: 'Lipid Panel',
          analyte: 'Total Cholesterol',
          result_datetime: '2026-01-10 09:00:00',
          collection_datetime: '2026-01-10 08:00:00',
        }),
        makeLabResult({
          id: 502,
          test_name: 'Lipid Panel',
          analyte: 'HDL',
          result_datetime: '2026-01-10 09:00:00',
          collection_datetime: '2026-01-10 08:00:00',
        }),
        makeLabResult({
          id: 503,
          test_name: 'Hemoglobin A1c',
          analyte: 'HbA1c',
          result_datetime: '2026-06-01 09:00:00',
          collection_datetime: '2026-06-01 08:00:00',
        }),
      ],
      can_manage: false,
    })

    render(<LabsPage patientId={42} />)

    await screen.findByRole('region', { name: 'Other lab results' })
    const sectionNames = screen.getAllByRole('region').map((region) => region.getAttribute('aria-label'))

    expect(sectionNames).toEqual(['Other lab results', 'Lipid Panel lab results'])
  })

  describe('the three views', () => {
    const point = (id: number, at: string, value: number, extra: Record<string, unknown> = {}): Record<string, unknown> => ({
      result_id: id, result_ids: [id], at, date_only: true, value, comparator: null, converted: false, range_min: 70, range_max: 99, range_min_inclusive: null, range_max_inclusive: null,
      loinc_code: null, source_name: 'Glucose', source_value: String(value), source_unit: 'mg/dL', source_range: '70-99', panel: 'BMP', abnormal_flag: null, resulting_lab: 'Lab A',
      review_status: 'confirmed', matched_by: 'name', ...extra,
    })
    const results = [
      makeLabResult({ id: 1, analyte: 'Glucose', value: '90', value_numeric: '90', range_max: '99', abnormal_flag: null, collection_datetime: '2026-05-19 08:00:00', resulting_lab: 'Lab A' }),
      makeLabResult({ id: 2, analyte: 'Sodium', value: '150', value_numeric: '150', unit: 'mmol/L', range_unit: 'mmol/L', range_min: '135', range_max: '145', abnormal_flag: 'H', test_name: 'BMP', collection_datetime: '2026-05-19 11:30:00', resulting_lab: 'lab a' }),
      // An old result out of range, whose test has come back since.
      makeLabResult({ id: 3, analyte: 'Glucose', value: '130', value_numeric: '130', range_max: '99', abnormal_flag: 'H', collection_datetime: '2025-04-01 08:00:00', result_datetime: '2025-04-01 09:00:00', resulting_lab: 'Lab B' }),
    ]
    const tests = {
      tests: [
        { key: 'glucose', name: 'Glucose', unit: 'mg/dL', panels: ['bmp'], count: 2, latest: point(1, '2026-05-19 08:00:00', 90), recent: [{ result_id: 3, at: '2025-04-01 08:00:00', value: 130 }, { result_id: 1, at: '2026-05-19 08:00:00', value: 90 }], previous: { at: '2025-04-01 08:00:00', value: 130 } },
        { key: 'sodium', name: 'Sodium', unit: 'mmol/L', panels: ['bmp'], count: 1, latest: point(2, '2026-05-19 11:30:00', 150, { source_name: 'Sodium', source_unit: 'mmol/L', range_min: 135, range_max: 145, abnormal_flag: 'H', review_status: 'pending_review' }), recent: [{ result_id: 2, at: '2026-05-19 11:30:00', value: 150 }], previous: null },
      ],
      unmatched: [],
      panels: [],
    }

    function serve(trends: () => Promise<unknown> = async () => tests, canManage = false): void {
      mockGet.mockImplementation((url: string) => (url.endsWith('/lab-trends') ? trends() : Promise.resolve({ lab_results: results, can_manage: canManage })))
    }

    afterEach(() => window.history.replaceState(null, '', '/'))

    it('counts each test once, by its latest result', async () => {
      serve()
      render(<LabsPage patientId={42} />)

      expect(await screen.findByText('3 results · 2 tests, 1 out of range at the latest result')).toBeInTheDocument()
      const out = within(screen.getByRole('region', { name: 'Out of range' }))
      expect(out.getAllByRole('link')).toHaveLength(1)
      expect(out.getByRole('link')).toHaveTextContent(/Sodium.*150 mmol\/L.*Above 145/)
      const within_ = within(screen.getByRole('table', { name: 'In range' }))
      expect(within_.getAllByRole('row')).toHaveLength(2)
      expect(within_.getByRole('row', { name: /Glucose/ })).toHaveTextContent('Down from 130 on 2025-04-01')
    })

    it('groups results into the reports they came on, newest open and out-of-range first', async () => {
      serve()
      window.history.replaceState(null, '', '/phr/patient/42/labs?view=reports')
      render(<LabsPage patientId={42} />)

      const newest = await screen.findByRole('region', { name: 'Report 2026-05-19 · Lab A' })
      expect(within(newest).getByRole('button', { name: /2 results, 1 out of range: Sodium/ })).toHaveAttribute('aria-expanded', 'true')
      expect(within(newest).getAllByRole('row').slice(1).map((row) => row.textContent)).toEqual([expect.stringContaining('Sodium'), expect.stringContaining('Glucose')])
      const older = screen.getByRole('region', { name: 'Report 2025-04-01 · Lab B' })
      expect(within(older).queryByRole('table')).toBeNull()
      fireEvent.click(within(older).getByRole('button'))
      expect(within(older).getByRole('table')).toBeInTheDocument()
    })

    it('keeps every result one tap away, with the view in the address', async () => {
      serve()
      window.history.replaceState(null, '', '/phr/patient/42/labs')
      render(<LabsPage patientId={42} />)
      fireEvent.click(await screen.findByRole('radio', { name: 'Every result' }))
      expect(window.location.search).toBe('?view=every')
      expect(screen.getAllByRole('table').flatMap((table) => within(table).getAllByRole('row').slice(1))).toHaveLength(3)

      fireEvent.click(screen.getByRole('button', { name: 'Out of range only' }))
      expect(screen.getAllByRole('table').flatMap((table) => within(table).getAllByRole('row').slice(1))).toHaveLength(2)
      fireEvent.click(screen.getByRole('radio', { name: 'Latest' }))
      expect(window.location.search).toBe('')
    })

    it('puts the view back in the address when a result beside the list closes', async () => {
      serve()
      window.history.replaceState(null, '', '/phr/patient/42/labs?view=every')
      const { rerender } = render(<LabsPage patientId={42} />)
      await screen.findByRole('radio', { name: 'Every result' })
      window.history.replaceState(null, '', '/phr/patient/42/labs/lab-panel-detail/1')
      rerender(<LabsPage patientId={42} openRecord={{ module: 'lab-panel-detail', id: '1' }} />)
      expect(window.location.search).toBe('')

      window.history.replaceState(null, '', '/phr/patient/42/labs')
      rerender(<LabsPage patientId={42} />)
      expect(screen.getByRole('radio', { name: 'Every result' })).toBeChecked()
      expect(window.location.search).toBe('?view=every')
    })

    it('keeps the newest answer when an older request answers after it', async () => {
      const answers: ((value: unknown) => void)[] = []
      serve(() => new Promise((resolve) => { answers.push(resolve) }))
      render(<LabsPage patientId={42} />)
      await waitFor(() => expect(answers).toHaveLength(1))
      act(() => recordChanged({ resource: 'lab-results', patientId: 42, recordId: 1, origin: 'detail' }))
      await waitFor(() => expect(answers).toHaveLength(2))

      await act(async () => { answers[1]!(tests) })
      await act(async () => { answers[0]!({ ...tests, tests: tests.tests.slice(0, 1) }) })
      expect(screen.getByText('3 results · 2 tests, 1 out of range at the latest result')).toBeInTheDocument()
    })

    it('shows every result, and says why, when the latest ones cannot be loaded', async () => {
      serve(() => Promise.reject(new Error('Server error')))
      render(<LabsPage patientId={42} />)
      expect(await screen.findByText('The latest result of each test could not be loaded, so every result is shown.')).toBeInTheDocument()
      expect(screen.getByRole('radio', { name: 'Every result' })).toBeChecked()
      expect(screen.getAllByText('Glucose')).toHaveLength(2)
      expect(screen.queryByText(/out of range at the latest result/)).toBeNull()
    })

    it('adds a result from a dialog and reads the latest ones again', async () => {
      serve(undefined, true)
      mockPost.mockResolvedValue({ lab_result: makeLabResult({ id: 4, analyte: 'Zinc' }) })
      render(<LabsPage patientId={42} />)
      fireEvent.click(await screen.findByRole('button', { name: 'Add lab result' }))
      const dialog = await screen.findByRole('dialog', { name: 'Add lab result' })
      fireEvent.change(within(dialog).getByLabelText('Analyte *'), { target: { value: 'Zinc' } })
      const before = mockGet.mock.calls.filter(([url]) => String(url).endsWith('/lab-trends')).length
      fireEvent.click(within(dialog).getByRole('button', { name: 'Add' }))
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull())
      expect(mockPost).toHaveBeenCalledWith('/api/phr/patients/42/lab-results', expect.objectContaining({ analyte: 'Zinc' }))
      expect(mockGet.mock.calls.filter(([url]) => String(url).endsWith('/lab-trends')).length).toBe(before + 1)
    })
  })
})
