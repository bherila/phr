import '@testing-library/jest-dom'

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'

import type { Reminder } from './reminders'
import { addDays, dueWhen } from './reminders'
import { UpcomingPanel } from './UpcomingPanel'

const mockGet = jest.fn()
const mockPut = jest.fn()
const mockDelete = jest.fn()

jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: {
    get: (...args: unknown[]) => mockGet(...args),
    put: (...args: unknown[]) => mockPut(...args),
    delete: (...args: unknown[]) => mockDelete(...args),
  },
}))

type Refill = Extract<Reminder, { kind: 'refill' }>

function reminder(overrides: Partial<Refill> = {}): Reminder {
  return {
    key: 'refill-41',
    kind: 'refill',
    title: 'Refill Synthetic Statin',
    due_on: '2026-12-05',
    remind_on: '2026-11-28',
    due_in_days: 5,
    status: 'upcoming',
    state: 'open',
    snoozed_until: null,
    medication: { id: 12, name: 'Synthetic Statin' },
    fill: { id: 41, filled_on: '2026-11-05', days_supply: 30, pharmacy_name: 'Synthetic Pharmacy' },
    ...overrides,
  }
}

function serve(open: Reminder[], hidden: Reminder[] = [], canManage = true): void {
  mockGet.mockImplementation((url: string) => Promise.resolve({
    reminders: url.endsWith('include_hidden=1') ? [...open, ...hidden] : open,
    hidden_count: hidden.length,
    as_of: '2026-11-30',
    refill_lead_days: 7,
    can_manage: canManage,
  }))
}

beforeEach(() => {
  mockGet.mockReset()
  mockPut.mockReset()
  mockDelete.mockReset()
})

describe('UpcomingPanel', () => {
  it('lists a refill coming due, linked to the fill it follows from', async () => {
    serve([reminder()])
    render(<UpcomingPanel patientId={7} />)

    const link = await screen.findByRole('link', { name: 'Refill Synthetic Statin' })
    expect(link).toHaveAttribute('href', '/phr/patient/7/medication-fills/41')
    expect(screen.getByText('Due 2026-12-05 (in 5 days)')).toBeInTheDocument()
    expect(screen.getByText("Filled 2026-11-05 · 30 days' supply · Synthetic Pharmacy")).toBeInTheDocument()
    expect(mockGet).toHaveBeenCalledWith('/api/phr/patients/7/reminders')
  })

  it('says when nothing is coming up', async () => {
    serve([])
    const { rerender } = render(<UpcomingPanel patientId={7} pendingReview={null} />)
    // What waits for review is not known yet, so it is not said to be nothing.
    expect(await screen.findByText(/No refills or rechecks coming up\. A refill shows here 7 days before/)).toBeInTheDocument()
    rerender(<UpcomingPanel patientId={7} pendingReview={0} />)
    expect(screen.getByText(/Nothing coming up\. A refill shows here 7 days before/)).toBeInTheDocument()
  })

  it('lists a goal to measure again, linked to the goal, without calling a late one a warning', async () => {
    const { medication: _medication, fill: _fill, ...shared } = reminder() as Refill
    serve([{
      ...shared,
      key: 'recheck-3-20261127',
      kind: 'recheck',
      title: 'Recheck LDL cholesterol',
      due_on: '2026-11-27',
      due_in_days: -3,
      status: 'overdue',
      goal: { id: 3, name: 'LDL cholesterol', measure: 'lab', unit: 'mg/dL', direction: 'under', target_low: null, target_high: 100, target_secondary: null },
    }])
    render(<UpcomingPanel patientId={7} />)

    expect(await screen.findByRole('link', { name: 'Recheck LDL cholesterol' })).toHaveAttribute('href', '/phr/patient/7/goals/3')
    expect(screen.getByText('By 2026-11-27 (3 days ago)')).toBeInTheDocument()
    expect(screen.getByText('For your goal, under 100 mg/dL')).toBeInTheDocument()
    expect(document.querySelector('.bg-warning')).toBeNull()
  })

  it('dismisses an item and reloads the list', async () => {
    serve([reminder()])
    mockPut.mockImplementation(() => {
      serve([], [reminder({ state: 'dismissed' })])
      return Promise.resolve({ reminder: reminder({ state: 'dismissed' }) })
    })
    render(<UpcomingPanel patientId={7} />)

    fireEvent.click(await screen.findByRole('button', { name: 'More actions for Refill Synthetic Statin' }))
    fireEvent.click(await screen.findByRole('menuitem', { name: 'Dismiss' }))

    await waitFor(() => expect(screen.queryByRole('link', { name: 'Refill Synthetic Statin' })).toBeNull())
    expect(mockPut).toHaveBeenCalledWith('/api/phr/patients/7/reminders/refill-41', { status: 'dismissed' })
    expect(screen.getByRole('button', { name: 'Show 1 snoozed or dismissed' })).toBeInTheDocument()
  })

  it('snoozes an item for a week or until a chosen date', async () => {
    serve([reminder()])
    mockPut.mockResolvedValue({ reminder: reminder({ state: 'snoozed', snoozed_until: '2026-12-07' }) })
    render(<UpcomingPanel patientId={7} />)

    fireEvent.click(await screen.findByRole('button', { name: 'More actions for Refill Synthetic Statin' }))
    fireEvent.click(await screen.findByRole('menuitem', { name: 'Snooze for a week' }))
    await waitFor(() => expect(mockPut).toHaveBeenCalledWith('/api/phr/patients/7/reminders/refill-41', { status: 'snoozed', snoozed_until: '2026-12-07' }))

    fireEvent.click(await screen.findByRole('button', { name: 'More actions for Refill Synthetic Statin' }))
    fireEvent.click(await screen.findByRole('menuitem', { name: 'Snooze until…' }))
    const dialog = await screen.findByRole('dialog', { name: 'Snooze until' })
    const date = within(dialog).getByLabelText('Date')
    expect(date).toHaveValue('2026-12-07')
    expect(date).toHaveAttribute('min', '2026-12-01')
    fireEvent.change(date, { target: { value: '2026-12-20' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Snooze' }))
    await waitFor(() => expect(mockPut).toHaveBeenLastCalledWith('/api/phr/patients/7/reminders/refill-41', { status: 'snoozed', snoozed_until: '2026-12-20' }))
  })

  it('shows hidden items with a way to bring them back', async () => {
    serve([], [reminder({ state: 'snoozed', snoozed_until: '2026-12-10' })])
    mockDelete.mockResolvedValue({ reminder: reminder() })
    render(<UpcomingPanel patientId={7} />)

    fireEvent.click(await screen.findByRole('button', { name: 'Show 1 snoozed or dismissed' }))
    expect(await screen.findByText(/Snoozed until 2026-12-10/)).toBeInTheDocument()
    expect(mockGet).toHaveBeenLastCalledWith('/api/phr/patients/7/reminders?include_hidden=1')
    fireEvent.click(screen.getByRole('button', { name: 'Show again' }))
    await waitFor(() => expect(mockDelete).toHaveBeenCalledWith('/api/phr/patients/7/reminders/refill-41', {}))
  })

  it('offers no actions to someone who can only read the patient', async () => {
    serve([reminder({ status: 'overdue', due_in_days: -3, due_on: '2026-11-27' })], [], false)
    render(<UpcomingPanel patientId={7} />)

    expect(await screen.findByText('Ran out 2026-11-27 (3 days ago)')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /More actions/ })).toBeNull()
  })
})

describe('reminder dates', () => {
  it('adds calendar days without a timezone moving them', () => {
    expect(addDays('2026-11-30', 1)).toBe('2026-12-01')
    expect(addDays('2026-12-31', 1)).toBe('2027-01-01')
    expect(addDays('2026-03-08', 7)).toBe('2026-03-15')
  })

  it('says when an item is due in words', () => {
    expect(dueWhen(reminder({ due_in_days: 0 }))).toBe('today')
    expect(dueWhen(reminder({ due_in_days: 1 }))).toBe('tomorrow')
    expect(dueWhen(reminder({ due_in_days: -1 }))).toBe('yesterday')
    expect(dueWhen(reminder({ due_in_days: -4 }))).toBe('4 days ago')
  })
})
