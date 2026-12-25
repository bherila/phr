import '@testing-library/jest-dom'

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'

import { fetchWrapper } from '@/fetchWrapper'
import LabPanelDetail from '@/phr/labs/LabPanelDetail'

const mockFetch = jest.fn()

beforeEach(() => {
  mockFetch.mockReset()
  globalThis.fetch = ((input: RequestInfo | URL, init?: RequestInit) => {
    const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url
    const id = /\/lab-results\/(\d+)$/.exec(url)?.[1]
    if (id) {
      return Promise.resolve({ ok: true, status: 200, statusText: 'OK', text: async () => JSON.stringify({
        lab_result: {
          id: Number(id), patient_id: 42, user_id: 7, test_name: null, analyte: 'Synthetic selected result',
          collection_datetime: null, result_datetime: null, result_status: null, ordering_provider: null,
          resulting_lab: null, value: null, value_numeric: null, unit: null, range_min: null, range_max: null,
          range_unit: null, reference_range_text: null, normal_value: null, abnormal_flag: null,
          message_from_provider: null, result_comment: null, lab_director: null, source: null, notes: null,
          created_at: null, updated_at: null,
        }, can_manage: false,
      }) } as Response)
    }
    return mockFetch(input, init) as Promise<Response>
  }) as typeof fetch
})

describe('LabPanelDetail', () => {
  it('renders panel metadata, row table, abnormal flag, trend, and source link', async () => {
    mockFetch.mockResolvedValue({
      ok: true,
      status: 200,
      statusText: 'OK',
      text: async () => JSON.stringify({
        panel: {
          id: 321,
          panel_name: 'Comprehensive Metabolic Panel',
          collection_datetime: '2026-05-19 08:00:00',
          ordering_provider: 'Dr. Rivera',
          resulting_lab: 'Quest Diagnostics',
          source: 'MyChart',
          source_document_id: 77,
          source_document_url: '/api/phr/patients/42/documents/77/file',
          rows: [
            {
              id: 1,
              analyte: 'Glucose',
              value: '111',
              value_numeric: '111',
              unit: 'mg/dL',
              range_min: '70.0000000000',
              range_max: '9999999.0000000000',
              range_unit: 'mg/dL',
              reference_range_text: null,
              abnormal_flag: 'H',
              result_datetime: '2026-05-19 09:00:00',
              collection_datetime: '2026-05-19 08:00:00',
              trend: 'up',
            },
          ],
        },
      }),
    } as Response)

    render(<LabPanelDetail patientId={42} recordId="321" />)

    expect(await screen.findByText('Comprehensive Metabolic Panel')).toBeInTheDocument()
    expect(screen.getByText(/Ordering provider:\s*Dr. Rivera/)).toBeInTheDocument()
    expect(screen.getByText(/Lab\/source:\s*Quest Diagnostics · MyChart/)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'View source document' })).toHaveAttribute(
      'href',
      '/api/phr/patients/42/documents/77/file',
    )
    const table = within(screen.getByRole('table'))
    expect(table.getByText('70–∞ mg/dL')).toBeInTheDocument()
    expect(table.getByText('H')).toBeInTheDocument()
    expect(table.getByText('↑')).toBeInTheDocument()
  })

  it('stacks each result on two lines below 520px of panel width and keeps the sized table above it', async () => {
    mockFetch.mockResolvedValue({
      ok: true,
      status: 200,
      statusText: 'OK',
      text: async () => JSON.stringify({
        panel: {
          id: 5, panel_name: 'Synthetic Respiratory Panel', collection_datetime: null, ordering_provider: null, resulting_lab: null,
          source: null, source_document_id: null, source_document_url: null,
          rows: [
            { id: 1, analyte: 'Influenza A RNA', value: 'Not Detected', value_numeric: null, unit: null, range_min: null, range_max: null, range_unit: null, reference_range_text: 'Not Detected', abnormal_flag: 'N', result_datetime: null, collection_datetime: null, trend: null },
            { id: 2, analyte: 'Potassium', value: '3.3', value_numeric: '3.3', unit: 'mmol/L', range_min: '3.5', range_max: '5.1', range_unit: 'mmol/L', reference_range_text: null, abnormal_flag: 'L', result_datetime: null, collection_datetime: null, trend: 'down' },
          ],
        },
      }),
    } as Response)

    const { container } = render(<LabPanelDetail patientId={42} recordId="5" />)
    const stacked = await screen.findByRole('list', { name: 'Results' })

    // The component is its own size container, so it adapts in a panel or on a page.
    expect(container.firstElementChild).toHaveClass('@container')
    expect(stacked).toHaveClass('@min-[520px]:hidden')
    expect(container.querySelector('[data-layout="table"]')).toHaveClass('hidden', '@min-[520px]:block')
    const [first, second] = within(stacked).getAllByRole('listitem')
    const [firstLine, secondLine] = Array.from(second!.children)
    expect(firstLine).toHaveTextContent('Potassium3.3mmol/L')
    expect(secondLine).toHaveTextContent('3.5–5.1 mmol/L')
    expect(secondLine).toHaveTextContent('L')
    expect(within(first!).getByText('Not Detected', { selector: 'span[data-lab-value]' })).not.toHaveClass('tabular-nums')

    const value = within(screen.getByRole('table')).getByText('3.3').closest('td')
    expect(value).toHaveClass('w-[1%]', 'whitespace-nowrap', 'text-right', 'tabular-nums')
    const [textValue] = within(screen.getByRole('table')).getAllByText('Not Detected', { selector: 'td' })
    expect(textValue).not.toHaveClass('text-right')
  })

  it('shows a unit the source wrote in the value once', async () => {
    mockFetch.mockResolvedValue({
      ok: true, status: 200, statusText: 'OK',
      text: async () => JSON.stringify({ panel: {
        id: 5, panel_name: 'Synthetic BMP', collection_datetime: null, ordering_provider: null, resulting_lab: null, source: null, source_document_id: null, source_document_url: null,
        rows: [{ id: 1, analyte: 'Sodium', value: '140 mmol/L', value_numeric: '140.0000000000', unit: 'mmol/L', range_min: null, range_max: null, range_unit: null, reference_range_text: null, abnormal_flag: null, result_datetime: null, collection_datetime: null, trend: null }],
      } }),
    } as Response)

    render(<LabPanelDetail patientId={42} recordId="5" />)

    const [stacked] = within(await screen.findByRole('list', { name: 'Results' })).getAllByRole('listitem')
    expect(stacked!.firstElementChild).toHaveTextContent(/^Sodium140mmol\/L$/)
    expect(within(screen.getByRole('table')).getByText('140').closest('td')).toHaveTextContent(/^140mmol\/L$/)
  })

  it('opens a trend only for a result that is in one', async () => {
    const row = { value: '3.3', value_numeric: '3.3', unit: 'mmol/L', range_min: null, range_max: null, range_unit: null, reference_range_text: null, abnormal_flag: null, result_datetime: null, collection_datetime: null, trend: null }
    mockFetch.mockResolvedValue({
      ok: true,
      status: 200,
      statusText: 'OK',
      text: async () => JSON.stringify({
        panel: {
          id: 5, panel_name: 'Synthetic Panel', collection_datetime: null, ordering_provider: null, resulting_lab: null,
          source: null, source_document_id: null, source_document_url: null,
          rows: [{ ...row, id: 1, analyte: 'Potassium', has_trend: true }, { ...row, id: 2, analyte: 'Rejected sodium', has_trend: false }],
        },
      }),
    } as Response)

    render(<LabPanelDetail patientId={42} recordId="5" onDrill={jest.fn()} />)
    const table = await screen.findByRole('table')
    expect(within(table).getAllByRole('button', { name: /over time/ }).map((button) => button.getAttribute('aria-label'))).toEqual(['Potassium over time'])
  })

  it('shows the notes of the selected result, which may say its source withdrew it', async () => {
    const lab = { ...Object.fromEntries(['test_name', 'collection_datetime', 'result_datetime', 'result_status', 'ordering_provider', 'resulting_lab', 'value', 'value_numeric', 'unit', 'range_min', 'range_max', 'range_unit', 'reference_range_text', 'normal_value', 'abnormal_flag', 'message_from_provider', 'result_comment', 'lab_director', 'source', 'created_at', 'updated_at'].map((key) => [key, null])), id: 5, patient_id: 42, user_id: 7, analyte: 'Sodium', notes: 'The source says this was entered in error.' }
    const panel = { id: 5, panel_name: 'Synthetic Panel', collection_datetime: null, ordering_provider: null, resulting_lab: null, source: null, source_document_id: null, source_document_url: null, rows: [] }
    globalThis.fetch = ((input: string) => Promise.resolve({ ok: true, status: 200, statusText: 'OK', text: async () => JSON.stringify(input.endsWith('/lab-results/5') ? { lab_result: lab, can_manage: true } : { panel, count: 0 }) } as Response)) as typeof fetch

    render(<LabPanelDetail patientId={42} recordId="5" />)

    expect(within(await screen.findByRole('region', { name: 'Selected result review' })).getByText('The source says this was entered in error.')).toBeInTheDocument()
  })

  it('keeps a typed LOINC code when saving it fails', async () => {
    const lab = { ...Object.fromEntries(['test_name', 'collection_datetime', 'result_datetime', 'result_status', 'ordering_provider', 'resulting_lab', 'value', 'value_numeric', 'unit', 'range_min', 'range_max', 'range_unit', 'reference_range_text', 'normal_value', 'abnormal_flag', 'message_from_provider', 'result_comment', 'lab_director', 'source', 'notes', 'created_at', 'updated_at'].map((key) => [key, null])), id: 5, patient_id: 42, user_id: 7, analyte: 'Natrium' }
    const panel = { id: 5, panel_name: 'Synthetic Panel', collection_datetime: null, ordering_provider: null, resulting_lab: null, source: null, source_document_id: null, source_document_url: null, rows: [] }
    globalThis.fetch = ((input: string) => Promise.resolve({ ok: true, status: 200, statusText: 'OK', text: async () => JSON.stringify(input.endsWith('/lab-results/5') ? { lab_result: lab, can_manage: true } : { panel, count: 0 }) } as Response)) as typeof fetch
    const patch = jest.spyOn(fetchWrapper, 'patch').mockRejectedValueOnce('Server unavailable').mockResolvedValue({})

    render(<LabPanelDetail patientId={42} recordId="5" />)
    fireEvent.click(await screen.findByRole('button', { name: 'Add' }))
    fireEvent.change(screen.getByRole('textbox', { name: 'LOINC code' }), { target: { value: '2951-2' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Server unavailable')
    expect(screen.getByRole('textbox', { name: 'LOINC code' })).toHaveValue('2951-2')

    fireEvent.click(screen.getByRole('button', { name: 'Save' }))
    await waitFor(() => expect(screen.queryByRole('textbox', { name: 'LOINC code' })).not.toBeInTheDocument())
    expect(patch).toHaveBeenCalledTimes(2)
    patch.mockRestore()
  })

  it('shows a panel-shaped skeleton while the panel loads', () => {
    mockFetch.mockReturnValue(new Promise(() => undefined))
    render(<LabPanelDetail patientId={42} recordId="321" />)

    const skeleton = screen.getByTestId('detail-skeleton')
    expect(skeleton).toHaveAttribute('aria-busy', 'true')
    expect(within(skeleton).getByRole('status')).toHaveTextContent('Loading lab panel')
    expect(skeleton.querySelectorAll('[data-skeleton-row]')).toHaveLength(6)
    expect(screen.queryByText(/Loading panel/)).not.toBeInTheDocument()
  })

  it('renders shared not-found column on 404', async () => {
    mockFetch.mockResolvedValue({
      ok: false,
      status: 404,
      statusText: 'Not Found',
      text: async () => JSON.stringify({ message: 'Not Found' }),
    } as Response)

    render(<LabPanelDetail patientId={42} recordId="999" />)

    expect(
      await screen.findByText('Record not found. It may belong to a different patient.'),
    ).toBeInTheDocument()
  })
})
