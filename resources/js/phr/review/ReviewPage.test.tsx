import '@testing-library/jest-dom'

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'

import ReviewPage from './ReviewPage'
import { resetReviewSummaries } from './reviewSummary'

const mockGet = jest.fn()
const mockPost = jest.fn()
const mockPatch = jest.fn()

jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: {
    get: (...args: unknown[]) => mockGet(...args),
    post: (...args: unknown[]) => mockPost(...args),
    patch: (...args: unknown[]) => mockPatch(...args),
  },
  getCsrfToken: () => null,
}))

const PATIENT = 4
const VERSION = 'a'.repeat(64)

function record(id: number, section: string, title: string, change: 'new' | 'update' = 'new') {
  return { type: 'record', key: `record:${section}:${id}`, id, section, review_segment: section, title, detail: 'Synthetic detail', change, version: VERSION, updated_at: null }
}

function ehi(id: number, kind: string, vaccine: string, before: Record<string, unknown> | null = null) {
  return {
    type: 'ehi_proposal', key: `ehi_proposal:${id}`, id, package_id: 9, section: 'immunizations',
    proposal: {
      id, package_id: 9, mapping: 'immunization', mapping_version: '1', kind, status: 'pending', reviewable: true,
      allowed_decisions: ['accept', 'reject'], target: null, candidate_ids: [], candidate_total: 0, candidates_truncated: false,
      proposed: { vaccine_name: vaccine, lot_number: 'L2' }, before, preview_digest: `digest-${id}`, decided_at: null,
    },
  }
}

function group(key: string, origin: string, label: string, items: unknown[], extra: Record<string, unknown> = {}) {
  return { key, origin, label, name: null, parsed_by_phr: origin !== 'ai', ai_read: origin === 'ai', document_id: null, date: '2026-03-02T10:00:00+00:00', total: items.length, truncated_sections: [], items, ...extra }
}

function queue(groups: unknown[], canManage = true) {
  const total = groups.reduce((sum: number, candidate) => sum + (candidate as { items: unknown[] }).items.length, 0)
  return { summary: { total, sections: {}, ai_results: 0 }, groups, item_limit: 200, can_manage: canManage }
}

const ccda = group('records:ccda:', 'records', 'C-CDA import', [
  record(11, 'conditions', 'Synthetic rhinitis'),
  record(12, 'medications', 'Synthetic lisinopril', 'update'),
], { name: 'visit-summary.xml' })
const ai = group('ai:5', 'ai', 'AI extraction', [{
  type: 'ai_result', key: 'ai_result:31', id: 31, import_id: 5, job_type: 'phr_medication',
  result: { id: 31, status: 'pending_review', result_index: 0, data: { name: 'Synthetic amoxicillin', dose: '500 mg' } },
}], { execution_mode: 'external', document_id: 77 })
const export_ = group('ehi:9', 'ehi', 'EHI export', [
  ehi(41, 'create', 'Synthetic vaccine A'),
  ehi(42, 'possible_duplicate', 'Synthetic vaccine B'),
  { ...ehi(43, 'update', 'Synthetic vaccine C', { vaccine_name: 'Synthetic vaccine C', lot_number: 'L1' }) },
])

// A document's AI proposal: accepting it imports every nested record.
const letter = group('ai:6', 'ai', 'AI extraction', [{
  type: 'ai_result', key: 'ai_result:32', id: 32, import_id: 6, job_type: 'phr_document',
  result: { id: 32, status: 'pending_review', result_index: 0, data: {
    title: 'Synthetic letter',
    medications: [{ name: 'Synthetic amoxicillin', dose: '500 mg' }, { name: 'Synthetic ibuprofen', dose: '200 mg' }],
  } },
}], { name: 'letter.pdf', execution_mode: 'external', document_id: 78 })

beforeEach(() => {
  resetReviewSummaries()
  mockGet.mockReset()
  mockPost.mockReset()
  mockPatch.mockReset()
})

function section(name: string): HTMLElement {
  return screen.getByRole('region', { name })
}

describe('ReviewPage', () => {
  it('opens the withdrawing document separately from the original record', async () => {
    const withdrawn = { ...record(11, 'conditions', 'Synthetic rhinitis'), withdrawal_document_ids: [72] }
    mockGet.mockResolvedValue(queue([group('records:fhir:12', 'records', 'FHIR import', [withdrawn], { document_id: 12 })]))
    render(<ReviewPage patientId={PATIENT} />)
    expect(await screen.findByRole('link', { name: 'Open withdrawal document' })).toHaveAttribute('href', `/phr/patient/${PATIENT}/documents/72`)
    expect(screen.getByRole('link', { name: 'Open Synthetic rhinitis' })).toHaveAttribute('href', `/phr/patient/${PATIENT}/conditions/11`)
  })

  it('groups proposals by source with what each one changes', async () => {
    mockGet.mockResolvedValue(queue([ccda, ai, export_]))
    render(<ReviewPage patientId={PATIENT} />)

    expect(await screen.findByText('6 proposed changes from 3 sources. Nothing here changes the record until you approve it.')).toBeInTheDocument()
    const imported = section('C-CDA import · visit-summary.xml')
    expect(within(imported).getByText('1 condition')).toBeInTheDocument()
    expect(within(imported).getByText('1 medication')).toBeInTheDocument()
    expect(within(imported).getByText(/parsed by PHR, no AI/)).toBeInTheDocument()
    expect(within(imported).getByRole('button', { name: 'Approve 2 selected' })).toBeEnabled()
    expect(within(imported).getByRole('link', { name: 'Open Synthetic rhinitis' })).toHaveAttribute('href', `/phr/patient/${PATIENT}/conditions/11`)
    expect(within(imported).getAllByText('Updates existing')).toHaveLength(2)

    const extracted = section('AI extraction')
    expect(within(extracted).getByText('AI-read: check against the document')).toBeInTheDocument()
    expect(within(extracted).getByText(/Processed from the AI Agent Inbox/)).toBeInTheDocument()
    expect(within(imported).queryByText('AI-read: check against the document')).toBeNull()

    // Possible duplicates start unchecked; an update says what it changes.
    const exported = section('EHI export')
    expect(within(exported).getByRole('checkbox', { name: 'Select Synthetic vaccine B' })).not.toBeChecked()
    expect(within(exported).getByRole('checkbox', { name: 'Select Synthetic vaccine A' })).toBeChecked()
    expect(within(exported).getByRole('button', { name: 'Approve 2 selected' })).toBeInTheDocument()
    expect(within(exported).getAllByText('Lot number L1 → L2')).toHaveLength(2)
    expect(within(exported).getByRole('link', { name: 'Compare Synthetic vaccine B' })).toHaveAttribute('href', `/phr/imports?patient_id=${PATIENT}&ehi_package=9`)
  })

  it('uses the list width while keeping one workflow action and every selectable checkbox reachable', async () => {
    mockGet.mockResolvedValue(queue([ccda, ai, export_]))
    render(<ReviewPage patientId={PATIENT} />)
    const imported = await screen.findByRole('region', { name: 'C-CDA import · visit-summary.xml' })
    const table = within(imported).getByRole('table')
    expect(table).not.toHaveClass('min-w-[760px]')
    expect(table.parentElement).toHaveClass('@container/record-list')
    expect(within(table).getByRole('columnheader', { name: 'Section' })).toHaveClass('hidden', '@[960px]/record-list:table-cell')
    expect(within(table).getByRole('columnheader', { name: 'Change' })).toHaveClass('hidden', '@[560px]/record-list:table-cell')
    const action = within(table).getByRole('link', { name: 'Open Synthetic rhinitis' })
    expect(action.closest('td')).not.toHaveClass('hidden')
    expect(within(table).getAllByRole('link', { name: 'Open Synthetic rhinitis' })).toHaveLength(1)
    expect(within(table).getByRole('checkbox', { name: 'Select Synthetic rhinitis' })).toBeChecked()
    const summary = within(table).getAllByText('Updates existing').find((element) => element.parentElement?.className.includes('@[560px]/record-list:hidden'))
    expect(summary).toBeDefined()
    const extracted = section('AI extraction')
    expect(within(extracted).queryByRole('checkbox')).not.toBeInTheDocument()
    expect(within(extracted).getByRole('button', { name: 'Review Synthetic amoxicillin' }).closest('td')).not.toHaveClass('hidden')
  })

  it('confirms the count, batches clinical decisions, and reports refusals per row', async () => {
    mockGet.mockResolvedValueOnce(queue([ccda, ai, export_]))
    // The condition changed after the page loaded: its route refuses it.
    mockPost.mockResolvedValue({ done: [{ segment: 'medications', id: 12 }], failed: [{ segment: 'conditions', id: 11, error: 'This record changed since it was loaded. Reload and review it again.' }] })
    render(<ReviewPage patientId={PATIENT} />)

    const imported = await screen.findByRole('region', { name: 'C-CDA import · visit-summary.xml' })
    fireEvent.click(within(imported).getByRole('button', { name: 'Approve 2 selected' }))
    const dialog = await screen.findByRole('alertdialog')
    expect(within(dialog).getByText('Approve 2 items?')).toBeInTheDocument()

    mockGet.mockResolvedValueOnce(queue([group('records:ccda:', 'records', 'C-CDA import', [record(11, 'conditions', 'Synthetic rhinitis')], { name: 'visit-summary.xml' }), ai, export_]))
    fireEvent.click(within(dialog).getByRole('button', { name: 'Approve 2' }))

    expect(await screen.findByText('Approved 1. 1 could not be approved; each says why below.')).toBeInTheDocument()
    expect(mockPost).toHaveBeenCalledTimes(1)
    expect(mockPost).toHaveBeenCalledWith(`/api/phr/patients/${PATIENT}/review/records`, { review_status: 'confirmed', items: [
      { segment: 'conditions', id: 11, version: VERSION },
      { segment: 'medications', id: 12, version: VERSION },
    ] })
    expect(mockPatch).not.toHaveBeenCalled()
    const refused = await screen.findByRole('region', { name: 'C-CDA import · visit-summary.xml' })
    expect(within(refused).getByRole('alert')).toHaveTextContent('This record changed since it was loaded.')
    expect(mockGet).toHaveBeenCalledTimes(2)
  })

  it('sends AI proposals and EHI proposals to their own review routes', async () => {
    mockGet.mockResolvedValue(queue([ai, export_]))
    mockPost.mockImplementation((url: string) => Promise.resolve(url.includes('/ehi/')
      ? { proposal: (export_.items[0] as { proposal: unknown }).proposal, record: null }
      : { outcome: 'rejected', result: { id: 31, status: 'skipped' } }))
    render(<ReviewPage patientId={PATIENT} />)

    fireEvent.click(within(await screen.findByRole('region', { name: 'AI extraction' })).getByRole('button', { name: 'Reject all' }))
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Reject 1' }))
    await waitFor(() => expect(mockPost).toHaveBeenCalledWith(`/api/phr/patients/${PATIENT}/ai-imports/5/results/31/reject`, {}))

    await screen.findByText('Rejected 1.')
    fireEvent.click(within(section('EHI export')).getByRole('button', { name: 'Approve 2 selected' }))
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Approve 2' }))
    await waitFor(() => expect(mockPost).toHaveBeenCalledWith(`/api/phr/patients/${PATIENT}/ehi/proposals/43/review`, { decision: 'approve_update', preview_digest: 'digest-43' }))
    expect(mockPost).toHaveBeenCalledWith(`/api/phr/patients/${PATIENT}/ehi/proposals/41/review`, { decision: 'accept', preview_digest: 'digest-41' })
    expect(mockPost).not.toHaveBeenCalledWith(`/api/phr/patients/${PATIENT}/ehi/proposals/42/review`, expect.anything())
  })

  it('lets a view-only reader see the queue without deciding', async () => {
    mockGet.mockResolvedValue(queue([ccda], false))
    render(<ReviewPage patientId={PATIENT} />)

    const imported = await screen.findByRole('region', { name: 'C-CDA import · visit-summary.xml' })
    expect(screen.getByRole('note')).toHaveTextContent('View only')
    expect(within(imported).getByRole('button', { name: 'Approve 2 selected' })).toBeDisabled()
    expect(within(imported).getByRole('button', { name: 'Reject all' })).toBeDisabled()
    expect(within(imported).getByRole('checkbox', { name: 'Select Synthetic rhinitis' })).toBeDisabled()
  })

  it('groups by section on request', async () => {
    mockGet.mockResolvedValue(queue([ccda, export_]))
    render(<ReviewPage patientId={PATIENT} />)
    await screen.findByRole('region', { name: 'EHI export' })

    fireEvent.click(screen.getByRole('radio', { name: 'By section' }))
    expect(screen.getByRole('radio', { name: 'By section' })).toHaveAttribute('aria-checked', 'true')
    const immunizations = section('Immunizations')
    expect(within(immunizations).getAllByRole('row')).toHaveLength(4)
    expect(within(immunizations).getAllByText('EHI export')).toHaveLength(6)
    expect(section('Conditions')).toBeInTheDocument()
  })

  it('says when nothing waits', async () => {
    mockGet.mockResolvedValue(queue([]))
    render(<ReviewPage patientId={PATIENT} />)

    expect(await screen.findByRole('heading', { name: 'Nothing waiting for review' })).toBeInTheDocument()
    expect(screen.queryByRole('table')).toBeNull()
  })

  it('approves an AI proposal only from its own view, after every value it adds is shown', async () => {
    mockGet.mockResolvedValue(queue([letter]))
    mockPost.mockResolvedValue({ outcome: 'accepted', result: { id: 32, status: 'imported' } })
    render(<ReviewPage patientId={PATIENT} />)

    const extracted = await screen.findByRole('region', { name: 'AI extraction · letter.pdf' })
    expect(within(extracted).getByText('2 medications')).toBeInTheDocument()
    // Not selectable for a batch, and nothing approves it before it is opened.
    expect(within(extracted).queryByRole('checkbox')).toBeNull()
    expect(within(extracted).queryByRole('button', { name: /^Approve/ })).toBeNull()
    expect(within(extracted).queryByText('Synthetic amoxicillin')).toBeNull()

    const open = within(extracted).getByRole('button', { name: 'Review Synthetic letter' })
    expect(open).toHaveAttribute('aria-expanded', 'false')
    fireEvent.click(open)
    expect(open).toHaveAttribute('aria-expanded', 'true')
    expect(within(extracted).getByText('Synthetic amoxicillin')).toBeInTheDocument()
    expect(within(extracted).getByText(/500 mg/)).toBeInTheDocument()
    expect(within(extracted).getByText('Synthetic ibuprofen')).toBeInTheDocument()

    fireEvent.click(within(extracted).getByRole('button', { name: 'Approve Synthetic letter' }))
    await waitFor(() => expect(mockPost).toHaveBeenCalledWith(`/api/phr/patients/${PATIENT}/ai-imports/6/results/32/accept`, {}))
  })

  it('never includes an AI proposal in a batch approval', async () => {
    mockGet.mockResolvedValue(queue([ccda, ai]))
    mockPatch.mockResolvedValue({})
    render(<ReviewPage patientId={PATIENT} />)
    await screen.findByRole('region', { name: 'AI extraction' })

    // By section, the Medications group mixes a record and an AI proposal.
    fireEvent.click(screen.getByRole('radio', { name: 'By section' }))
    const medications = section('Medications')
    fireEvent.click(within(medications).getByRole('button', { name: 'Approve 1 selected' }))
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Approve 1' }))

    await screen.findByText('Approved 1.')
    expect(mockPatch).toHaveBeenCalledWith(`/api/phr/patients/${PATIENT}/medications/12/review`, { review_status: 'confirmed', version: VERSION })
    expect(mockPost).not.toHaveBeenCalled()
  })

  it('follows the record-list keyboard model: Space checks a record, never an AI proposal, and Enter opens an AI proposal', async () => {
    mockGet.mockResolvedValue(queue([ccda, ai]))
    render(<ReviewPage patientId={PATIENT} />)
    await screen.findByRole('region', { name: 'AI extraction' })
    fireEvent.click(screen.getByRole('radio', { name: 'By section' }))
    const medications = section('Medications')
    const table = within(medications).getByRole('table', { name: 'Medications' })
    const [recordRow, aiRow] = Array.from(table.querySelectorAll<HTMLElement>('tbody tr[data-record-row]'))
    expect(recordRow).toHaveAttribute('tabindex', '0')
    expect(recordRow).toHaveAttribute('aria-selected', 'true')
    expect(aiRow).toHaveAttribute('tabindex', '-1')

    const checkbox = within(medications).getByRole('checkbox', { name: 'Select Synthetic lisinopril' })
    expect(checkbox).toBeChecked()
    recordRow!.focus()
    fireEvent.keyDown(recordRow!, { key: ' ' })
    expect(checkbox).not.toBeChecked()
    expect(within(medications).getByRole('button', { name: 'Approve 0 selected' })).toBeDisabled()

    fireEvent.keyDown(recordRow!, { key: 'ArrowDown' })
    expect(aiRow).toHaveFocus()
    fireEvent.keyDown(aiRow!, { key: ' ' })
    expect(within(table.querySelector('tbody')!).getAllByRole('checkbox')).toHaveLength(1)
    expect(checkbox).not.toBeChecked()
    fireEvent.keyDown(aiRow!, { key: 'Enter' })
    expect(within(medications).getByRole('button', { name: 'Review Synthetic amoxicillin' })).toHaveAttribute('aria-expanded', 'true')
  })

  it('shows skeleton rows instead of Loading text while the queue loads', () => {
    mockGet.mockReturnValue(new Promise(() => undefined))
    render(<ReviewPage patientId={PATIENT} />)
    const region = screen.getByRole('region', { name: 'Waiting for review' })
    expect(within(region).getByRole('status')).toHaveTextContent('Loading waiting for review')
    expect(region.querySelectorAll('tr[data-skeleton-row]')).toHaveLength(5)
  })
})

function fillSummary(id: number, extra: Record<string, unknown> = {}) {
  return { id, filled_on: '2026-10-28', name: 'Synthetic atorvastatin', strength: '20 mg/1', quantity: '30 tablet', pharmacy: null, rx_number: null, sources: ['Rx label · label.jpg'], review_status: 'pending_review', ...extra }
}

const flaggedFill = {
  ...record(61, 'medication-fills', 'Synthetic atorvastatin'),
  review_segment: 'medication-fills',
  flags: [{ code: 'possible_duplicate', message: 'Possible duplicate of a fill already in the record.' }],
  duplicate: { fill: fillSummary(61, { pharmacy: 'Example Pharmacy', sources: ['Pharmacy Receipt · receipt.pdf'] }), candidates: [fillSummary(60, { review_status: 'confirmed' })] },
}
const eobItem = { ...record(71, 'documents', 'Example Clinic · claim C100'), review_segment: 'eobs', open_path: `/phr/patient/${PATIENT}/eobs/71` }

describe('ReviewPage possible duplicates and EOBs', () => {
  beforeEach(() => {
    mockPost.mockResolvedValue({ outcome: 'merged' })
  })

  it('lists a phone call from an EHI export unchecked, so a batch approval only adds it on request', async () => {
    const encounter = (id: number, type: string, category: string) => {
      const item = ehi(id, 'create', type)
      return { ...item, section: 'office-visits', proposal: { ...item.proposal, mapping: 'encounter', proposed: { attributes: { visit_type: type, visit_date: '2024-05-03', encounter_category: category } } } }
    }
    mockGet.mockResolvedValue(queue([group('ehi:9', 'ehi', 'EHI export', [encounter(71, 'Telephone', 'telephone'), encounter(72, 'Office Visit', 'clinical')], { package_id: 9 })]))
    render(<ReviewPage patientId={PATIENT} />)

    const exported = await screen.findByRole('region', { name: /EHI export/ })
    expect(within(exported).getByRole('checkbox', { name: 'Select Telephone' })).not.toBeChecked()
    expect(within(exported).getAllByText(/approve it only if you want it as a visit/)).toHaveLength(2)
    expect(within(exported).getByRole('checkbox', { name: 'Select Office Visit' })).toBeChecked()
  })

  it('lists a flagged fill unchecked, with the existing fill beside it', async () => {
    mockGet.mockResolvedValue(queue([group('records:agent:', 'records', 'Agent', [flaggedFill, record(62, 'conditions', 'Synthetic rhinitis')])]))
    render(<ReviewPage patientId={PATIENT} />)

    const agent = await screen.findByRole('region', { name: 'Agent' })
    expect(within(agent).getByText('Possible duplicate of a fill already in the record.')).toBeInTheDocument()
    expect(within(agent).getAllByText('Possible duplicate')).toHaveLength(2)
    expect(within(agent).getByRole('checkbox', { name: 'Select Synthetic atorvastatin' })).not.toBeChecked()
    expect(within(agent).getByRole('checkbox', { name: 'Select Synthetic rhinitis' })).toBeChecked()

    fireEvent.click(within(agent).getByRole('button', { name: 'Review Synthetic atorvastatin' }))
    const comparison = within(agent).getByRole('table', { name: 'Flagged fill compared with an existing fill' })
    for (const label of ['Date', 'Name', 'Strength', 'Quantity', 'Pharmacy', 'Rx number', 'Sources']) {
      expect(within(comparison).getByRole('rowheader', { name: label })).toBeInTheDocument()
    }
    expect(within(comparison).getByText('Example Pharmacy')).toBeInTheDocument()
    expect(within(comparison).getByText('Pharmacy Receipt · receipt.pdf')).toBeInTheDocument()
    expect(within(comparison).getByText('Rx label · label.jpg')).toBeInTheDocument()
  })

  it('merges a flagged fill into the existing one', async () => {
    mockGet.mockResolvedValue(queue([group('records:agent:', 'records', 'Agent', [flaggedFill])]))
    render(<ReviewPage patientId={PATIENT} />)

    fireEvent.click(await screen.findByRole('button', { name: 'Review Synthetic atorvastatin' }))
    mockGet.mockResolvedValue(queue([]))
    fireEvent.click(screen.getByRole('button', { name: /^Same fill/ }))

    await waitFor(() => expect(mockPost).toHaveBeenCalledWith(`/api/phr/patients/${PATIENT}/medication-fills/61/resolve-duplicate`, { action: 'same', version: VERSION, candidate_fill_id: 60 }))
    expect(await screen.findByText('Merged Synthetic atorvastatin into the existing fill.')).toBeInTheDocument()
    expect(await screen.findByText('Nothing waiting for review')).toBeInTheDocument()
  })

  it('keeps both fills when they differ, and reports a stale version on the row', async () => {
    mockGet.mockResolvedValue(queue([group('records:agent:', 'records', 'Agent', [flaggedFill])]))
    mockPost.mockRejectedValueOnce('This fill changed since it was loaded. Reload it and review it again.')
    render(<ReviewPage patientId={PATIENT} />)

    fireEvent.click(await screen.findByRole('button', { name: 'Review Synthetic atorvastatin' }))
    fireEvent.click(screen.getByRole('button', { name: /^Different fill/ }))
    expect(await screen.findByRole('alert')).toHaveTextContent('This fill changed since it was loaded.')

    fireEvent.click(screen.getByRole('button', { name: /^Different fill/ }))
    await waitFor(() => expect(mockPost).toHaveBeenLastCalledWith(`/api/phr/patients/${PATIENT}/medication-fills/61/resolve-duplicate`, { action: 'different', version: VERSION, candidate_fill_id: 60 }))
  })

  it('approves a pending EOB through its own review route and opens it from its own page', async () => {
    mockGet.mockResolvedValue(queue([group('records:agent:', 'records', 'Agent', [eobItem])]))
    mockPatch.mockResolvedValue({})
    render(<ReviewPage patientId={PATIENT} />)

    const agent = await screen.findByRole('region', { name: 'Agent' })
    expect(within(agent).getByRole('link', { name: 'Open Example Clinic · claim C100' })).toHaveAttribute('href', `/phr/patient/${PATIENT}/eobs/71`)
    fireEvent.click(within(agent).getByRole('button', { name: 'Approve 1 selected' }))
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Approve 1' }))

    await waitFor(() => expect(mockPatch).toHaveBeenCalledWith(`/api/phr/patients/${PATIENT}/eobs/71/review`, { review_status: 'confirmed', version: VERSION }))
  })

  it('finds rejected medications and fills when asked, and approves one through its own route', async () => {
    const rejectedFill = { type: 'record', key: 'record:medication-fills:9', id: 9, section: 'medication-fills', review_segment: 'medication-fills', title: 'Rejected fill', detail: '2026-01-02', flags: [], change: 'new', version: 'v1', updated_at: null }
    let listed = [rejectedFill]
    mockGet.mockImplementation(async (url: string) => {
      if (url === '/api/phr/patients/2/review/rejected') return { items: listed, can_manage: true }
      return queue([])
    })
    mockPatch.mockImplementation(async () => {
      listed = []
      return {}
    })
    render(<ReviewPage patientId={2} />)
    await screen.findByText('Nothing waiting for review')
    expect(mockGet).not.toHaveBeenCalledWith('/api/phr/patients/2/review/rejected')

    const summary = screen.getByText('Rejected medications and fills')
    const details = summary.closest('details') as HTMLDetailsElement
    details.open = true
    fireEvent(details, new Event('toggle'))
    fireEvent.click(await screen.findByRole('button', { name: 'Approve Rejected fill' }))

    await waitFor(() => expect(mockPatch).toHaveBeenCalledWith('/api/phr/patients/2/medication-fills/9/review', expect.objectContaining({ review_status: 'confirmed' })))
    expect(await screen.findByText('None rejected.')).toBeInTheDocument()
  })
})

const claims = [
  { eob_id: 71, claim_number: 'CLM-1', service_date: '2026-01-05', processed_date: '2026-01-06', total_charges: '100.00', provider_name: 'Example Plan' },
  { eob_id: 72, claim_number: 'CLM-2', service_date: '2026-01-05', processed_date: '2026-01-07', total_charges: '200.00', provider_name: null },
]
const claimFlag = { code: 'eob_link_open', message: 'A pharmacy claim on this date may belong to this fill.' }
const confirmedFill = {
  ...record(81, 'medication-fills', 'Synthetic confirmed fill'),
  review_status: 'confirmed', flags: [claimFlag], eob_candidates: claims,
}
const pendingFill = {
  ...record(82, 'medication-fills', 'Synthetic pending fill'),
  review_status: 'pending_review', flags: [claimFlag], eob_candidates: claims,
}

describe('ReviewPage claims to match', () => {
  it('offers a confirmed fill only its claim, never approval or rejection', async () => {
    mockGet.mockResolvedValue(queue([group('records:claims-to-match', 'records', 'Insurance claims to match', [confirmedFill])]))
    render(<ReviewPage patientId={PATIENT} />)

    const section = await screen.findByRole('region', { name: 'Insurance claims to match' })
    expect(within(section).getByText('A pharmacy claim on this date may belong to this fill.')).toBeInTheDocument()
    expect(within(section).getAllByText('Confirmed; only its insurance claim is unsettled')).toHaveLength(2)
    expect(within(section).queryByRole('button', { name: 'Reject all' })).not.toBeInTheDocument()
    expect(within(section).queryByRole('button', { name: /^Approve/ })).not.toBeInTheDocument()
  })

  it('links the chosen claim and reloads, without touching the review route', async () => {
    mockGet.mockResolvedValue(queue([group('records:claims-to-match', 'records', 'Insurance claims to match', [confirmedFill])]))
    mockPost.mockResolvedValue({ outcome: 'linked' })
    render(<ReviewPage patientId={PATIENT} />)

    fireEvent.click(await screen.findByRole('button', { name: 'Review Synthetic confirmed fill' }))
    expect(screen.getByText(/Claim CLM-1/)).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'This claim: link Synthetic confirmed fill to claim CLM-2' }))

    await waitFor(() => expect(mockPost).toHaveBeenCalledWith(`/api/phr/patients/${PATIENT}/medication-fills/81/eob-link`, { action: 'link', eob_id: 72 }))
    expect(mockPatch).not.toHaveBeenCalled()
    await screen.findByText('Linked Synthetic confirmed fill to the claim.')
  })

  it('says none of these and shows a refusal against the row', async () => {
    mockGet.mockResolvedValue(queue([group('records:claims-to-match', 'records', 'Insurance claims to match', [confirmedFill])]))
    mockPost.mockRejectedValue(new Error('This fill has no claim waiting for an answer.'))
    render(<ReviewPage patientId={PATIENT} />)

    fireEvent.click(await screen.findByRole('button', { name: 'Review Synthetic confirmed fill' }))
    fireEvent.click(screen.getByRole('button', { name: 'None of these claims is Synthetic confirmed fill' }))

    await waitFor(() => expect(mockPost).toHaveBeenCalledWith(`/api/phr/patients/${PATIENT}/medication-fills/81/eob-link`, { action: 'none' }))
    expect(await screen.findByRole('alert')).toBeInTheDocument()
  })

  it('keeps a pending fill approvable by hand while it waits for its claim', async () => {
    mockGet.mockResolvedValue(queue([group('records:agent:', 'records', 'From a connected app', [pendingFill])]))
    render(<ReviewPage patientId={PATIENT} />)

    const section = await screen.findByRole('region', { name: 'From a connected app' })
    expect(within(section).getByRole('button', { name: 'Reject all' })).toBeInTheDocument()
    expect(within(section).getByRole('button', { name: 'Approve 0 selected' })).toBeDisabled()
    expect(within(section).getByRole('button', { name: 'Review Synthetic pending fill' })).toBeInTheDocument()
  })

  it('leaves the confirmed fill out of a batch in a group shared with a pending one', async () => {
    mockGet.mockResolvedValue(queue([group('records:agent:', 'records', 'From a connected app', [record(83, 'conditions', 'Synthetic condition'), confirmedFill])]))
    mockPatch.mockResolvedValue({})
    render(<ReviewPage patientId={PATIENT} />)

    const section = await screen.findByRole('region', { name: 'From a connected app' })
    fireEvent.click(within(section).getByRole('button', { name: 'Reject all' }))
    fireEvent.click(await screen.findByRole('button', { name: 'Reject 1' }))

    await waitFor(() => expect(mockPatch).toHaveBeenCalledTimes(1))
    expect(mockPatch.mock.calls[0][0]).toContain('/conditions/83')
  })

  describe('a lab report', () => {
    function lab(id: number, title: string, value: string, extra: Record<string, unknown> = {}, item: Record<string, unknown> = {}) {
      return {
        ...record(id, 'labs', title), review_segment: 'lab-results', ...item,
        lab: {
          panel: 'BMP', at: '2026-03-01 08:00:00', resulting_lab: 'Lab A', value, value_numeric: value, value_comparator: null, unit: 'mmol/L', range_min: '135', range_max: '145',
          range_min_inclusive: null, range_max_inclusive: null, range_unit: 'mmol/L', reference_range_text: null, abnormal_flag: null, previous: null, ...extra,
        },
      }
    }
    const labs = [
      lab(21, 'Chloride', '140'),
      lab(22, 'Sodium', '150', { abnormal_flag: 'H', previous: { at: '2025-03-01 08:00:00', value: 141, current: 150, unit: 'mmol/L' } }),
      lab(23, 'Appearance', 'Clear', { value_numeric: null, range_min: null, range_max: null }),
    ]
    const report = (): HTMLElement => screen.getByRole('article', { name: 'Lab report, 2026-03-01' })

    beforeEach(() => {
      mockPatch.mockResolvedValue({})
      mockPost.mockResolvedValue({ done: [], failed: {} })
    })

    it('is one card: out of range on top, the rest folded, one button for all of it', async () => {
      mockGet.mockResolvedValue(queue([group('records:fhir:', 'records', 'FHIR import', labs)]))
      render(<ReviewPage patientId={PATIENT} />)
      await screen.findByRole('article', { name: 'Lab report, 2026-03-01' })

      const card = within(report())
      expect(card.getByText('Lab A · BMP · 3 results, 1 out of range')).toBeInTheDocument()
      const rows = card.getAllByRole('row').slice(1)
      expect(rows).toHaveLength(1)
      expect(rows[0]).toHaveTextContent('Above 145')
      expect(rows[0]).toHaveTextContent('Up from 141 on 2025-03-01')
      // A result nothing can be judged by is not counted as in range.
      expect(card.getByRole('button', { name: '1 in range' })).toHaveAttribute('aria-expanded', 'false')
      expect(card.getByRole('button', { name: '1 not compared with a range' })).toBeInTheDocument()
      // The report is all there is, so the source has no second pair of buttons.
      expect(screen.queryByRole('button', { name: /selected$/ })).toBeNull()

      fireEvent.click(card.getByRole('button', { name: 'Approve all 3 in Lab report, 2026-03-01' }))
      expect(await screen.findByRole('alertdialog', { name: 'Approve 3 items?' })).toBeInTheDocument()
    })

    it('names the unit of the result before it where that is not the unit of this one', async () => {
      const glucose = lab(25, 'Glucose', '5.5', { range_min: '3.9', range_max: '5.4', previous: { at: '2025-03-01 08:00:00', value: 90, current: 99.1, unit: 'mg/dL' } })
      mockGet.mockResolvedValue(queue([group('records:fhir:', 'records', 'FHIR import', [glucose])]))
      render(<ReviewPage patientId={PATIENT} />)
      await screen.findByRole('article', { name: 'Lab report, 2026-03-01' })
      expect(within(report()).getAllByRole('row')[1]).toHaveTextContent('Up from 90 mg/dL on 2025-03-01')
    })

    it('leaves out a result a person unchecked, and says so while it is folded away', async () => {
      mockGet.mockResolvedValue(queue([group('records:fhir:', 'records', 'FHIR import', labs)]))
      render(<ReviewPage patientId={PATIENT} />)
      await screen.findByRole('article', { name: 'Lab report, 2026-03-01' })
      const card = within(report())
      fireEvent.click(card.getByRole('button', { name: '1 in range' }))
      fireEvent.click(card.getByRole('checkbox', { name: 'Select Chloride' }))
      fireEvent.click(card.getByRole('button', { name: '1 in range, 1 not selected' }))
      expect(card.queryByRole('checkbox', { name: 'Select Chloride' })).toBeNull()

      fireEvent.click(card.getByRole('button', { name: 'Approve 2 of 3 in Lab report, 2026-03-01' }))
      expect(await screen.findByRole('alertdialog', { name: 'Approve 2 items?' })).toBeInTheDocument()
    })

    it('never folds away or preselects a flagged result', async () => {
      const flagged = lab(24, 'Potassium', '140', {}, { flags: [{ code: 'withdrawn', message: 'Its source has withdrawn this result.' }] })
      mockGet.mockResolvedValue(queue([group('records:fhir:', 'records', 'FHIR import', [...labs, flagged])]))
      render(<ReviewPage patientId={PATIENT} />)
      await screen.findByRole('article', { name: 'Lab report, 2026-03-01' })
      const card = within(report())
      expect(card.getByText('Its source has withdrawn this result.')).toBeInTheDocument()
      expect(card.getByRole('checkbox', { name: 'Select Potassium' })).not.toBeChecked()
      expect(card.getByRole('button', { name: 'Approve 3 of 4 in Lab report, 2026-03-01' })).toHaveTextContent('Approve 3 of 4')
    })

    it('stands beside the other records of its source, which keep their own list', async () => {
      const older = lab(25, 'Sodium', '139', { at: '2025-03-01 08:00:00' })
      mockGet.mockResolvedValue(queue([group('records:fhir:', 'records', 'FHIR import', [record(11, 'conditions', 'Synthetic rhinitis'), ...labs, older])]))
      render(<ReviewPage patientId={PATIENT} />)
      await screen.findByRole('article', { name: 'Lab report, 2026-03-01' })
      expect(screen.getAllByRole('article').map((card) => within(card).getByRole('heading').textContent)).toEqual(['Lab report, 2026-03-01', 'Lab report, 2025-03-01'])
      expect(within(screen.getByRole('table', { name: 'FHIR import' })).getAllByRole('row')).toHaveLength(2)
      // Everything from the source can still be approved at once.
      expect(screen.getByRole('button', { name: 'Approve 5 selected' })).toBeEnabled()

      fireEvent.click(screen.getByRole('radio', { name: 'By section' }))
      expect(screen.queryByRole('article')).toBeNull()
      expect(within(section('Labs')).getAllByRole('row')).toHaveLength(5)
    })
  })
})
