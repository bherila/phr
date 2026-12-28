import '@testing-library/jest-dom'

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import type React from 'react'

import { fetchWrapper } from '@/fetchWrapper'
import { RECORD_CHANGED_EVENT } from '@/phr/clinical/recordChanges'
import LabPanelHistory from '@/phr/labs/LabPanelHistory'
import LabsPage from '@/phr/labs/LabsPage'
import LabTrend from '@/phr/labs/LabTrend'
import { reportedAs, sourceReading, trendRange, trendUnit, trendValue } from '@/phr/labs/labTrendFormat'
import type { PhrLabTrendPoint } from '@/phr/types'

jest.mock('recharts', () => ({
  ResponsiveContainer: ({ children }: React.PropsWithChildren) => <div data-testid="chart">{children}</div>,
  ComposedChart: ({ children, data }: React.PropsWithChildren<{ data: unknown[] }>) => <div data-testid="rows" data-rows={JSON.stringify(data)}>{children}</div>,
  ReferenceArea: ({ y1, y2 }: { y1: number, y2: number }) => <div data-testid="band">{y1}–{y2}</div>,
  ReferenceLine: ({ y }: { y: number }) => <div data-testid="limit">{y}</div>,
  CartesianGrid: () => null,
  XAxis: () => null,
  YAxis: () => null,
  Tooltip: () => null,
  Line: () => null,
}))

const POINT: PhrLabTrendPoint = {
  result_id: 1, result_ids: [1], at: '2026-01-10 08:00:00', date_only: true, value: 99, comparator: null, converted: false,
  range_min: 70, range_max: 99, range_min_inclusive: null, range_max_inclusive: null, loinc_code: null, source_name: 'Glucose', source_value: '99', source_unit: 'mg/dL', source_range: '70-99',
  panel: 'BMP', abnormal_flag: null, resulting_lab: 'Lab A', review_status: 'confirmed', matched_by: 'name',
}
const CONVERTED: PhrLabTrendPoint = { ...POINT, result_id: 2, result_ids: [2, 3], at: '2026-02-10 08:00:00', value: 99.09, converted: true, range_min: null, range_max: 100, source_value: '5.5', source_unit: 'mmol/L', abnormal_flag: 'H' }
const TREND = { key: 'glucose', name: 'Glucose', unit: 'mg/dL', note: null, panels: ['bmp', 'cmp'], total_points: 2, points: [POINT, CONVERTED], total_not_comparable: 0, not_comparable: [] }

function respond(body: unknown): jest.SpyInstance {
  return jest.spyOn(globalThis, 'fetch').mockImplementation(async () => ({ ok: true, status: 200, statusText: 'OK', text: async () => JSON.stringify(body) }) as Response)
}

afterEach(() => { jest.restoreAllMocks() })

it('writes readings as the lab did, or converted, with units a person reads', () => {
  expect(trendValue({ ...POINT, value: 140, source_value: '140.0' })).toBe('140.0')
  expect(trendValue(CONVERTED)).toBe('99.09')
  expect(trendValue({ ...CONVERTED, comparator: '<' })).toBe('<99.09')
  expect(trendValue({ ...POINT, value: null, source_value: 'Hemolyzed' })).toBe('Hemolyzed')
  expect([trendRange(POINT), trendRange(CONVERTED), trendRange({ ...POINT, range_max: null }), trendRange({ ...POINT, range_min: null, range_max: null })]).toEqual(['70–99', '<100', '>70', '70-99'])
  // A converted value never stands beside the lab's range as if both were in one unit.
  const words = { ...CONVERTED, range_max: null, source_range: '3.9-5.5' }
  expect([trendRange(words), trendRange({ ...words, source_range: '3.9-5.5 mmol/L' })]).toEqual(['3.9-5.5 mmol/L', '3.9-5.5 mmol/L'])
  // Whether a bound is itself in range is not lost: "<5" and "<=5" are two ranges.
  const upTo = { ...POINT, range_min: null, range_max: 5, source_range: null }
  expect([false, true].map((range_max_inclusive) => trendRange({ ...upTo, range_max_inclusive }))).toEqual(['<5', '≤5'])
  expect([false, true].map((range_min_inclusive) => trendRange({ ...upTo, range_min: 5, range_max: null, range_min_inclusive }))).toEqual(['>5', '≥5'])
  // A source that writes the unit in the value does not make it read twice.
  expect(trendValue({ ...POINT, value: 140, source_value: '140 mmol/L', source_unit: 'mmol/L' })).toBe('140')
  expect([['2.31', '1'], ['11', '1'], ['11 1', '1'], ['2.1', '1']].map(([source_value, source_unit]) => trendValue({ ...POINT, value: 1, source_value: source_value!, source_unit: source_unit! })))
    .toEqual(['2.31', '11', '11', '2.1'])
  expect(reportedAs({ ...CONVERTED, source_value: '5.5 mmol/L' })).toBe('5.5 mmol/L')
  expect([['<5 mg/L', 'mg/L'], ['3 g/L', 'g/L'], ['Positive', 'positive'], [null, 'g/L']].map(([source_value, source_unit]) => sourceReading({ ...POINT, value: null, source_value: source_value!, source_unit: source_unit! })))
    .toEqual(['<5 mg/L', '3 g/L', 'Positive positive', '— g/L'])
  expect([trendUnit('10*3/uL'), trendUnit('ug/dL'), trendUnit('')]).toEqual(['10³/µL', 'µg/dL', ''])
})

it('draws one test, with every reading in a table and what could not be drawn listed', async () => {
  const bound = { ...POINT, result_id: 4, result_ids: [4], at: '2026-03-10 08:00:00', value: 40, comparator: '<', source_value: '<40', range_min: null, range_max: null }
  const unplaced = [
    { ...POINT, result_id: 5, value: null, source_value: 'Hemolyzed', source_unit: null, reason: 'not_numeric' },
    { ...POINT, result_id: 6, value: null, source_value: '3 g/L', source_unit: 'g/L', reason: 'other_unit' },
  ]
  respond({ trend: { ...TREND, points: [POINT, CONVERTED, bound], total_not_comparable: 2, not_comparable: unplaced }, choices: [], series: null, can_manage: true })
  const onDrill = jest.fn()
  render(<LabTrend patientId={42} recordId="glucose" onDrill={onDrill} />)

  const table = await screen.findByRole('table', { name: 'Glucose readings' })
  expect(within(table).getAllByRole('row').slice(1).map((row) => row.textContent)).toEqual([
    expect.stringContaining('<40'), expect.stringContaining('99.09 H'), expect.stringContaining('99'),
  ])
  expect(table).toHaveTextContent('5.5 mmol/L')
  const rows = JSON.parse(screen.getByTestId('rows').dataset.rows!) as { measured: number | null, bound: number | null }[]
  expect(rows.map((row) => [row.measured, row.bound])).toEqual([[99, null], [99.09, null], [null, 40]])
  // The newest stated range, one-sided here, and not the older lab's band.
  expect(screen.getByTestId('limit')).toHaveTextContent('100')
  expect(screen.queryByTestId('band')).not.toBeInTheDocument()
  expect(within(screen.getByRole('region', { name: 'Results not on the chart' })).getAllByRole('listitem').map((item) => item.textContent)).toEqual([
    expect.stringMatching(/: Hemolyzed\s*Not a number$/), expect.stringMatching(/: 3 g\/L\s*Unit PHR cannot convert$/),
  ])

  fireEvent.click(within(table).getAllByRole('button')[1]!)
  expect(onDrill).toHaveBeenCalledWith({ id: 'lab-panel-detail', instance: '2' })
  fireEvent.click(screen.getByRole('button', { name: 'CMP over time' }))
  expect(onDrill).toHaveBeenCalledWith({ id: 'lab-panel-history', instance: 'cmp' })
})

it('lets a person say which test an unrecognized one is, on all of its results at once', async () => {
  respond({ trend: { ...TREND, key: null, name: 'Glukose', panels: [] }, choices: [{ loinc_code: '2345-7', name: 'Glucose', unit: 'mg/dL' }], series: 'seen', can_manage: true })
  const patch = jest.spyOn(fetchWrapper, 'patch').mockRejectedValueOnce('One of these results changed').mockResolvedValue(null)
  const changed = jest.fn()
  window.addEventListener(RECORD_CHANGED_EVENT, changed)
  render(<LabTrend patientId={42} recordId="1" />)
  fireEvent.change(await screen.findByLabelText(/It is the same test as/), { target: { value: '2345-7' } })
  fireEvent.click(screen.getByRole('button', { name: 'Apply to 3 results' }))
  expect(await screen.findByRole('alert')).toHaveTextContent('One of these results changed')
  expect(changed).not.toHaveBeenCalled()
  fireEvent.click(screen.getByRole('button', { name: 'Apply to 3 results' }))
  await waitFor(() => expect(changed).toHaveBeenCalledTimes(3))
  const request = ['/api/phr/patients/42/lab-results/loinc-code', { loinc_code: '2345-7', series: 'seen', result_ids: [1, 2, 3] }]
  expect(patch.mock.calls).toEqual([request, request])
  window.removeEventListener(RECORD_CHANGED_EVENT, changed)
})

it('shows a panel as tests down the side and dates across the top', async () => {
  respond({ panel: {
    key: 'bmp', name: 'BMP', title: 'Basic metabolic panel', total_draws: 12,
    tests: [{ key: 'glucose', name: 'Glucose', unit: 'mg/dL' }, { key: 'sodium', name: 'Sodium', unit: 'mmol/L' }],
    draws: [
      { at: '2026-02-10 08:00:00', results: { glucose: { ...CONVERTED, other_result_ids: [] } } },
      { at: '2026-01-10 08:00:00', results: { glucose: { ...POINT, other_result_ids: [] }, sodium: { ...POINT, result_id: 9, value: 140, source_value: '140', other_result_ids: [] } } },
      { at: '2025-12-10 08:00:00', results: { sodium: { ...POINT, result_id: 10, value: null, source_value: '3 g/L', source_unit: 'g/L', other_result_ids: [] } } },
    ],
  } })
  const onDrill = jest.fn()
  render(<LabPanelHistory patientId={42} recordId="bmp" onDrill={onDrill} />)
  const table = await screen.findByRole('table')
  expect(within(table).getAllByRole('columnheader').map((cell) => cell.textContent)).toEqual(['Test', '2026-02-10', '2026-01-10', '2025-12-10'])
  expect(within(table).getAllByRole('row').slice(1).map((row) => within(row).getAllByRole('cell').map((cell) => cell.textContent))).toEqual([['99.09 H', '99', '—'], ['—', '140', '3 g/L']])
  // A value left in the lab's unit is not given the test's.
  expect(within(table).getByRole('cell', { name: '3 g/L' }).title.split('\n')[0]).toBe('3 g/L')
  expect(within(table).getByRole('cell', { name: '140' }).title.split('\n')[0]).toBe('140 mmol/L')
  expect(screen.getByText(/Newest 3 of 12 dates/)).toBeInTheDocument()
  fireEvent.click(screen.getByRole('button', { name: 'Sodium' }))
  expect(onDrill).toHaveBeenCalledWith({ id: 'lab-trend', instance: 'sodium' })
})

it('opens trends and panels from the Labs page, and one panel from two labs is one group', async () => {
  const lab = (id: number, test: string): Record<string, unknown> => ({
    ...Object.fromEntries(['collection_datetime', 'result_datetime', 'result_status', 'ordering_provider', 'resulting_lab', 'value', 'value_numeric', 'unit', 'range_min', 'range_max', 'range_unit', 'reference_range_text', 'normal_value', 'abnormal_flag', 'message_from_provider', 'result_comment', 'lab_director', 'source', 'notes', 'created_at', 'updated_at'].map((key) => [key, null])),
    id, patient_id: 42, user_id: 1, test_name: test, analyte: `WBC ${id}`, panel_group: 'Complete blood count',
  })
  jest.spyOn(fetchWrapper, 'get').mockImplementation(async (url: string) => {
    if (url.endsWith('/lab-results')) return { lab_results: [lab(1, 'CBC'), lab(2, 'Complete Blood Count w/ Diff')], can_manage: false }
    if (url.endsWith('/lab-trends')) {
      return {
        tests: [{ key: 'glucose', name: 'Glucose', unit: 'mg/dL', panels: ['bmp'], count: 2, latest: CONVERTED }],
        unmatched: [{ name: 'Zinc', panel: null, unit: 'ug/dL', count: 1, latest: { ...POINT, result_id: 7, value: 80, source_value: '80' } }],
        panels: [{ key: 'bmp', name: 'BMP', title: 'Basic metabolic panel' }],
      }
    }
    return { count: 0 }
  })
  const onDrill = jest.fn()
  render(<LabsPage patientId={42} onDrill={onDrill} />)
  fireEvent.click(await screen.findByRole('button', { name: 'BMP' }))
  expect(onDrill).toHaveBeenLastCalledWith({ id: 'lab-panel-history', instance: 'bmp' })
  // Each test once, by its latest result: one out of range is a card, the other a row.
  expect(screen.getByRole('link', { name: /^Glucose/ })).toHaveAttribute('href', '/phr/patient/42/labs/trend/glucose')
  fireEvent.click(screen.getByText('Zinc'))
  expect(onDrill).toHaveBeenLastCalledWith({ id: 'lab-trend', instance: '7' })

  fireEvent.click(screen.getByRole('radio', { name: 'Every result' }))
  expect(screen.getByRole('region', { name: 'Complete blood count lab results' })).toHaveTextContent('2 results')
})
