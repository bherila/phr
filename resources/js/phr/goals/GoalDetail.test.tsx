import '@testing-library/jest-dom'

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'

import { GoalDetail } from './GoalDetail'
import { calendarDay, type GoalDetail as Goal } from './goals'
import { answer, detail, LDL, reading } from './testGoals'

const mockGet = jest.fn()
const mockGetRaw = jest.fn()
const mockPost = jest.fn()
const mockPatch = jest.fn()
const mockDelete = jest.fn()
const mockPush = jest.fn()

jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: {
    get: (...args: unknown[]) => mockGet(...args),
    getRaw: (...args: unknown[]) => mockGetRaw(...args),
    postRaw: (...args: unknown[]) => mockPost(...args),
    patchRaw: (...args: unknown[]) => mockPatch(...args),
    delete: (...args: unknown[]) => mockDelete(...args),
  },
}))
jest.mock('@/phr/review/reviewSummary', () => ({ reviewStateChanged: jest.fn() }))
jest.mock('@/phr/shell/phrLocation', () => ({ pushPhrLocation: (...args: unknown[]) => mockPush(...args) }))

const url = '/api/phr/patients/7/goals/5'
const medication = { id: 21, name: 'Synthetic Statin', dose: '20', dose_unit: 'mg', route: 'oral', frequency: 'nightly', as_needed: false, as_needed_reason: null, rate: null, status: 'active' }

async function show(goal: Goal, canManage = true): Promise<void> {
  mockGetRaw.mockResolvedValue({ ok: true, status: 200, text: () => Promise.resolve(JSON.stringify({ goal, can_manage: canManage })) })
  render(<GoalDetail patientId={7} recordId="5" />)
  await screen.findByRole('heading', { level: 1, name: goal.name })
}

beforeEach(() => {
  for (const mock of [mockGet, mockGetRaw, mockPost, mockPatch, mockDelete, mockPush]) mock.mockReset()
  mockGet.mockImplementation((path: string) => Promise.resolve(path.endsWith('/choices') ? { measures: [], clinicians: [] } : { medications: [{ ...medication, id: 22, patient_id: 7, user_id: 1, name: 'Synthetic Tablet', rxnorm_code: null, dose: null, dose_unit: null, frequency: null, started_on: null, ended_on: null, prescriber_name: null, reason_for_use: null, raw_text: null, created_at: null, updated_at: null }], can_manage: true }))
})

describe('GoalDetail', () => {
  it('shows the number against its target, what happened, the plan and the details', async () => {
    await show(detail({
      ...LDL,
      id: 5,
      clinician_name: 'Synthetic Doctor, MD',
      plan: [{ medication, text: null }, { medication: null, text: 'Fish twice a week' }],
      range: { at: '2026-11-18', range_min: null, range_max: 100, range_min_inclusive: null, range_max_inclusive: false, source_range: null, source_unit: 'mg/dL', converted: false },
      events: [
        { kind: 'reading', on: '2026-11-18', reading: reading(168, '2026-11-18', { type: 'lab' }), met: false, reached: false },
        { kind: 'visit', on: '2026-06-09', id: 31, name: 'Follow-up' },
        { kind: 'medication', on: '2026-01-05', id: 21, name: 'Synthetic Statin' },
        { kind: 'set', on: '2025-12-10', reading: reading(174, '2025-12-02', { type: 'lab' }) },
      ],
    }))

    expect(screen.getByText('8 to go')).toBeInTheDocument()
    expect(screen.getByRole('img', { name: /LDL cholesterol: 174 mg\/dL on 2026-07-17, now 168 mg\/dL on 2026-12-20\. The target is under 100 mg\/dL\./ })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'All LDL cholesterol results' })).toHaveAttribute('href', '/phr/patient/7/labs/trend/ldl')
    expect(screen.getByRole('link', { name: 'Synthetic Statin 20 mg, nightly' })).toHaveAttribute('href', '/phr/patient/7/medications/21')
    expect(screen.getByText('Fish twice a week')).toBeInTheDocument()
    const events = within(screen.getByRole('region', { name: 'Along the way' })).getAllByRole('listitem')
    expect(events).toHaveLength(4)
    expect(events[0]).toHaveTextContent('168 mg/dLDown 6')
    expect(within(events[1]!).getByRole('link', { name: 'Follow-up' })).toHaveAttribute('href', '/phr/patient/7/office-visits/31')
    expect(events[3]).toHaveTextContent('Goal set at 174 mg/dLWith Synthetic Doctor, MD')
    expect(within(screen.getByRole('region', { name: 'Details' })).getByText('<100 mg/dL')).toBeInTheDocument()
  })

  it('finishes a goal today, and offers to reopen it', async () => {
    await show(detail())
    mockPatch.mockResolvedValue(answer({ goal: detail({ status: 'finished', finished_on: '2026-12-28', progress: { state: 'finished' } }) }))
    fireEvent.click(screen.getByRole('button', { name: 'Finish goal' }))
    expect(await screen.findByRole('button', { name: 'Reopen goal' })).toBeInTheDocument()
    expect(mockPatch).toHaveBeenCalledWith(url, { status: 'finished', finished_on: calendarDay() })
    expect(screen.getByText('Ended at 168 lb')).toBeInTheDocument()
  })

  it('asks what next once a goal is reached, and starts the next one in its place', async () => {
    await show(detail({ progress: { state: 'reached', reached_on: '2026-12-20', gap: null } }))
    fireEvent.click(screen.getByRole('button', { name: /^Set a new target/ }))
    const dialog = await screen.findByRole('dialog', { name: 'New target: Weight' })
    expect(within(dialog).getByLabelText('Target')).toHaveValue('')
    fireEvent.change(within(dialog).getByLabelText('Target'), { target: { value: '155' } })
    mockPost.mockResolvedValue(answer({ goal: detail({ id: 14 }) }))
    fireEvent.click(within(dialog).getByRole('button', { name: 'Add goal' }))
    await waitFor(() => expect(mockPush).toHaveBeenCalledWith('/phr/patient/7/goals/14'))
    expect(mockPost).toHaveBeenCalledWith('/api/phr/patients/7/goals', expect.objectContaining({ measure: 'weight', unit: 'lb', target_high: 155, set_on: calendarDay(), replaces_goal_id: 5 }))
  })

  it('keeps a reached goal going from the same target', async () => {
    await show(detail({ progress: { state: 'reached', reached_on: '2026-12-20', gap: null } }))
    fireEvent.click(screen.getByRole('button', { name: /^Keep it going/ }))
    expect(within(await screen.findByRole('dialog', { name: 'Keep it up: Weight' })).getByLabelText('Target')).toHaveValue('160')
  })

  it('edits the target and who set it', async () => {
    await show(detail({ clinician_name: 'Synthetic Doctor, MD' }))
    fireEvent.click(screen.getByRole('button', { name: 'Edit goal' }))
    const dialog = await screen.findByRole('dialog', { name: 'Edit goal: Weight' })
    expect(within(dialog).getByLabelText('Doctor')).toHaveValue('Synthetic Doctor, MD')
    fireEvent.change(within(dialog).getByLabelText('Target'), { target: { value: '158' } })
    mockPatch.mockResolvedValue(answer({ goal: detail({ target_high: 158 }) }))
    fireEvent.click(within(dialog).getByRole('button', { name: 'Save goal' }))
    expect(await screen.findByText('Get to 158 lb')).toBeInTheDocument()
    expect(mockPatch).toHaveBeenCalledWith(url, { direction: 'under', target_low: null, target_high: 158, target_secondary: null, clinician_name: 'Synthetic Doctor, MD', set_on: '2026-07-18', target_date: null, recheck_every: 'week' })
  })

  it('links a medication and a step to the plan', async () => {
    await show(detail())
    fireEvent.click(screen.getByRole('button', { name: 'Add a plan' }))
    const dialog = await screen.findByRole('dialog', { name: 'My plan: Weight' })
    fireEvent.click(await within(dialog).findByRole('checkbox', { name: 'Synthetic Tablet' }))
    fireEvent.change(within(dialog).getByLabelText('Step 1'), { target: { value: ' Walk after dinner ' } })
    mockPatch.mockResolvedValue(answer({ goal: detail({ plan: [{ medication: null, text: 'Walk after dinner' }] }) }))
    fireEvent.click(within(dialog).getByRole('button', { name: 'Save plan' }))
    expect(await screen.findByText('Walk after dinner')).toBeInTheDocument()
    expect(mockPatch).toHaveBeenCalledWith(url, { plan: [{ medication_id: 22 }, { text: 'Walk after dinner' }] })
  })

  it('saves the note for the next visit, and keeps what was typed when that fails', async () => {
    await show(detail())
    const note = screen.getByRole('textbox', { name: 'For my next visit' })
    expect(screen.queryByRole('button', { name: 'Save note' })).toBeNull()
    fireEvent.change(note, { target: { value: 'Synthetic question?' } })
    mockPatch.mockResolvedValueOnce(answer({ message: 'Synthetic failure' }, 500))
    fireEvent.click(screen.getByRole('button', { name: 'Save note' }))
    expect(await screen.findByText('Synthetic failure')).toBeInTheDocument()
    expect(note).toHaveValue('Synthetic question?')
    mockPatch.mockResolvedValue(answer({ goal: detail({ visit_note: 'Synthetic question?' }) }))
    fireEvent.click(screen.getByRole('button', { name: 'Save note' }))
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Save note' })).toBeNull())
    expect(mockPatch).toHaveBeenLastCalledWith(url, { visit_note: 'Synthetic question?' })
  })

  it('keeps what is typed while the note is being saved', async () => {
    await show(detail())
    const note = screen.getByRole('textbox', { name: 'For my next visit' })
    fireEvent.change(note, { target: { value: 'First question?' } })
    let finish = (_: unknown): void => undefined
    mockPatch.mockReturnValue(new Promise((resolve) => { finish = resolve }))
    fireEvent.click(screen.getByRole('button', { name: 'Save note' }))
    fireEvent.change(note, { target: { value: 'First question? And another?' } })
    finish(answer({ goal: detail({ visit_note: 'First question?' }) }))
    expect(await screen.findByRole('button', { name: 'Save note' })).toBeEnabled()
    expect(note).toHaveValue('First question? And another?')
  })

  it('sends one change at a time, so the last one made is the one shown', async () => {
    await show(detail())
    fireEvent.change(screen.getByRole('textbox', { name: 'For my next visit' }), { target: { value: 'Synthetic question?' } })
    let finish = (_: unknown): void => undefined
    mockPatch.mockReturnValueOnce(new Promise((resolve) => { finish = resolve }))
    fireEvent.click(screen.getByRole('button', { name: 'Save note' }))
    fireEvent.click(screen.getByRole('button', { name: 'Finish goal' }))
    expect(mockPatch).toHaveBeenCalledTimes(1)
    mockPatch.mockResolvedValue(answer({ goal: detail({ visit_note: 'Synthetic question?', status: 'finished', finished_on: '2026-12-28', progress: { state: 'finished' } }) }))
    finish(answer({ goal: detail({ visit_note: 'Synthetic question?' }) }))
    expect(await screen.findByRole('button', { name: 'Reopen goal' })).toBeInTheDocument()
    expect(mockPatch).toHaveBeenCalledTimes(2)
  })

  it('counts no change from a start that was only a limit', async () => {
    const start = reading(5, '2026-01-05', { type: 'lab', comparator: '<' })
    await show(detail({ progress: { baseline: start }, events: [{ kind: 'reading', on: '2026-02-05', reading: reading(4, '2026-02-05', { type: 'lab' }), met: null, reached: false }] }))
    expect(screen.queryByText(/Down 1/)).toBeNull()
  })

  it('carries over a doctor no visit names when a new target is set, and lets another be named', async () => {
    await show(detail({ clinician_name: 'Synthetic Doctor, MD', progress: { state: 'reached', reached_on: '2026-12-20', gap: null } }))
    fireEvent.click(screen.getByRole('button', { name: /Set a new target/ }))
    const dialog = await screen.findByRole('dialog', { name: 'New target: Weight' })
    expect(within(dialog).getByLabelText('Doctor')).toHaveValue('Synthetic Doctor, MD')
  })

  it('opens a target for editing exactly as it is stored', async () => {
    await show(detail({ target_high: 1.234567 }))
    fireEvent.click(screen.getByRole('button', { name: 'Edit goal' }))
    expect(within(await screen.findByRole('dialog')).getByLabelText('Target')).toHaveValue('1.234567')
  })

  it('shows a viewer the goal with nothing to change', async () => {
    await show(detail({ visit_note: 'Synthetic question?' }), false)
    expect(screen.getByText('Synthetic question?')).toBeInTheDocument()
    expect(screen.queryByRole('button')).toBeNull()
  })

  it('says when there is no such goal', async () => {
    mockGetRaw.mockResolvedValue({ ok: false, status: 404, text: () => Promise.resolve('') })
    render(<GoalDetail patientId={7} recordId="5" />)
    expect(await screen.findByText(/Record not found/)).toBeInTheDocument()
  })
})
