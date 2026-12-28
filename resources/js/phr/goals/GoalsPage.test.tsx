import '@testing-library/jest-dom'

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'

import type { Goal, GoalChoices } from './goals'
import { GoalsPage } from './GoalsPage'
import { answer, detail, goal, LDL, PRESSURE, reading } from './testGoals'

const mockGet = jest.fn()
const mockPost = jest.fn()
const mockPostRaw = jest.fn()
const mockDelete = jest.fn()
const mockPush = jest.fn()

jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: {
    get: (...args: unknown[]) => mockGet(...args),
    post: (...args: unknown[]) => mockPost(...args),
    postRaw: (...args: unknown[]) => mockPostRaw(...args),
    delete: (...args: unknown[]) => mockDelete(...args),
  },
}))
jest.mock('@/phr/review/reviewSummary', () => ({ reviewStateChanged: jest.fn() }))
jest.mock('@/phr/shell/phrLocation', () => ({ pushPhrLocation: (...args: unknown[]) => mockPush(...args) }))

const base = '/api/phr/patients/7'
const ldl = goal({ ...LDL, id: 3, clinician_name: 'Synthetic Doctor, MD', recheck_every: '6_months', progress: { recheck_by: '2027-05-18' } })

function choice(overrides: Partial<GoalChoices['measures'][number]>): GoalChoices['measures'][number] {
  return { measure: 'lab', analyte: 'hba1c', name: 'Hemoglobin A1c', unit: '%', latest: reading(6, '2026-11-18', { type: 'lab' }), count: 4, readings: [reading(6.4, '2025-12-02'), reading(6, '2026-11-18')], range: null, goal_id: null, ...overrides }
}

function serve(goals: Goal[], canManage = true, choices: GoalChoices['measures'] = [choice({})], clinicians: string[] = ['Synthetic Doctor, MD']): void {
  mockGet.mockImplementation((url: string) => {
    if (url === `${base}/goals`) return Promise.resolve({ goals, can_manage: canManage })
    if (url === `${base}/goals/choices`) return Promise.resolve({ measures: choices, clinicians })
    return Promise.reject(new Error(`unexpected ${url}`))
  })
}

function show(): void {
  render(<GoalsPage patientId={7} />)
}

beforeEach(() => {
  for (const mock of [mockGet, mockPost, mockPostRaw, mockDelete, mockPush]) mock.mockReset()
})

describe('GoalsPage', () => {
  it('shows each goal with its target, number and standing, and the finished ones apart', async () => {
    serve([ldl, goal({ ...PRESSURE, id: 4, progress: { state: 'on_target', streak: 2 } }), goal({ id: 9, target_high: 175, status: 'finished', finished_on: '2026-07-18', progress: { state: 'finished' } })])
    show()

    const card = await screen.findByRole('article', { name: 'LDL cholesterol' })
    expect(within(card).getByRole('link', { name: 'LDL cholesterol' })).toHaveAttribute('href', '/phr/patient/7/goals/3')
    for (const text of ['Get under 100 mg/dL', '8 to go', 'Recheck by 2027-05-18']) expect(within(card).getByText(text)).toBeInTheDocument()
    // A lab result arrives with its report, so there is nothing to log.
    expect(within(card).queryByRole('button')).toBeNull()
    expect(screen.getByText(/^2 goals, 1 on target\./)).toBeInTheDocument()
    expect(within(screen.getByRole('region', { name: 'Finished goals' })).getByRole('link', { name: 'Weight, 175 lb or less' })).toHaveAttribute('href', '/phr/patient/7/goals/9')
  })

  it('logs a reading in place, says what it means, and takes it back', async () => {
    serve([goal()])
    show()
    fireEvent.click(await screen.findByRole('button', { name: 'Add a Weight reading' }))
    const form = screen.getByRole('form', { name: 'Add a Weight reading' })
    fireEvent.click(within(form).getByRole('button', { name: 'Save' }))
    expect(within(form).getByRole('alert')).toHaveTextContent('Enter a number.')
    expect(mockPost).not.toHaveBeenCalled()

    mockPost.mockResolvedValue({ vital: { id: 88, patient_id: 7, vital_name: 'Weight' } })
    serve([goal({ progress: { latest: reading(167, '2026-12-28', { id: 88 }), gap: { primary: 7, secondary: null } } })])
    fireEvent.change(within(form).getByLabelText('Weight in lb'), { target: { value: '167' } })
    fireEvent.click(within(form).getByRole('button', { name: 'Save' }))

    expect(await screen.findByText('167 lb saved')).toBeInTheDocument()
    expect(await screen.findByText('7 lb to go to your goal, 160 lb or less.')).toBeInTheDocument()
    expect(mockPost).toHaveBeenCalledWith(`${base}/vitals`, { vital_name: 'Weight', value_numeric: 167, unit: 'lb', observed_at: expect.stringMatching(/^\d{4}-\d\d-\d\dT\d\d:\d\d$/) })

    mockDelete.mockResolvedValue(null)
    fireEvent.click(screen.getByRole('button', { name: 'Undo' }))
    await waitFor(() => expect(screen.queryByText('167 lb saved')).toBeNull())
    expect(mockDelete).toHaveBeenCalledWith(`${base}/vitals/88`, {})
  })

  it('does not say of a reading for an earlier day what the newest one means', async () => {
    serve([goal()])
    show()
    fireEvent.click(await screen.findByRole('button', { name: 'Add a Weight reading' }))
    mockPost.mockResolvedValue({ vital: { id: 88 } })
    const newest = reading(150, '2026-12-28', { id: 90 })
    serve([goal({ progress: { state: 'on_target', latest: newest, gap: null }, readings: [reading(200, '2026-12-01', { id: 88 }), newest] })])
    const form = screen.getByRole('form', { name: 'Add a Weight reading' })
    fireEvent.change(within(form).getByLabelText('Weight in lb'), { target: { value: '200' } })
    fireEvent.click(within(form).getByRole('button', { name: 'Save' }))
    expect(await screen.findByText('Your goal goes by a newer reading.')).toBeInTheDocument()
    expect(screen.queryByText(/^That is/)).toBeNull()
  })

  it('takes both numbers of a blood pressure, on the day it was measured, from a phone', async () => {
    serve([goal(), goal({ ...PRESSURE, id: 4 })])
    show()
    fireEvent.click(await screen.findByRole('button', { name: 'Add reading', description: '' }).catch(() => screen.getAllByRole('button', { name: 'Add reading' }).at(-1)!))
    const dialog = await screen.findByRole('dialog', { name: 'Add reading' })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Blood pressure' }))
    fireEvent.change(within(dialog).getByLabelText('Top number'), { target: { value: '78' } })
    fireEvent.change(within(dialog).getByLabelText('Bottom number'), { target: { value: '126' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Save' }))
    expect(within(dialog).getByRole('alert')).toHaveTextContent('The top number is the larger one.')

    mockPost.mockResolvedValue({ vital: { id: 89, patient_id: 7, vital_name: 'Blood pressure' } })
    fireEvent.change(within(dialog).getByLabelText('Top number'), { target: { value: '126' } })
    fireEvent.change(within(dialog).getByLabelText('Bottom number'), { target: { value: '78' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Another day' }))
    fireEvent.change(within(dialog).getByLabelText('Day it was taken'), { target: { value: '2026-01-05' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Save' }))
    await waitFor(() => expect(mockPost).toHaveBeenCalledWith(`${base}/vitals`, { vital_name: 'Blood pressure', value_numeric: 126, value_numeric_secondary: 78, unit: 'mmHg', secondary_unit: 'mmHg', vital_date: '2026-01-05' }))
  })

  it('sets a goal from what the record measures, without filling in a target', async () => {
    serve([])
    show()
    expect(await screen.findByText(/Pick a number to work on/)).toBeInTheDocument()
    expect(await screen.findByText('6% on 2026-11-18, 4 results')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Set a goal for Hemoglobin A1c' }))

    const dialog = await screen.findByRole('dialog', { name: 'Add a goal' })
    const target = await within(dialog).findByLabelText('Target')
    expect(target).toHaveValue('')
    expect(within(dialog).getByText('Enter a target to see how far it is.')).toBeInTheDocument()
    fireEvent.click(within(dialog).getByRole('button', { name: 'Add goal' }))
    expect(within(dialog).getByText('Enter a number, like 100.')).toBeInTheDocument()
    expect(mockPostRaw).not.toHaveBeenCalled()

    fireEvent.change(target, { target: { value: '5.7' } })
    expect(within(dialog).getByText('0.3 to go')).toBeInTheDocument()
    fireEvent.change(within(dialog).getByLabelText('Set on'), { target: { value: '2026-01-05' } })
    mockPostRaw.mockResolvedValue(answer({ goal: detail({ id: 12 }) }))
    fireEvent.click(within(dialog).getByRole('button', { name: 'Add goal' }))
    await waitFor(() => expect(mockPush).toHaveBeenCalledWith('/phr/patient/7/goals/12'))
    expect(mockPostRaw).toHaveBeenCalledWith(`${base}/goals`, {
      measure: 'lab', analyte: 'hba1c', name: 'Hemoglobin A1c', unit: '%', direction: 'under', target_low: null, target_high: 5.7, target_secondary: null,
      clinician_name: null, set_on: '2026-01-05', target_date: null, recheck_every: '6_months',
    })
  })

  it('puts a refusal by the field it is about', async () => {
    serve([])
    show()
    fireEvent.click(await screen.findByRole('button', { name: 'Set a goal for Hemoglobin A1c' }))
    const dialog = await screen.findByRole('dialog')
    fireEvent.change(await within(dialog).findByLabelText('Target'), { target: { value: '5.7' } })
    mockPostRaw.mockResolvedValue(answer({ message: 'Refused', errors: { target_high: ['That target is too high.'] } }, 422))
    fireEvent.click(within(dialog).getByRole('button', { name: 'Add goal' }))
    expect(await within(dialog).findByText('That target is too high.')).toBeInTheDocument()
    expect(within(dialog).getByLabelText('Target')).toHaveAttribute('aria-invalid', 'true')
  })

  it('offers weight and blood pressure before the first reading, and something named by hand', async () => {
    serve([], true, [], [])
    show()
    fireEvent.click(await screen.findByRole('button', { name: 'Add goal' }))
    const dialog = await screen.findByRole('dialog')
    fireEvent.click(await within(dialog).findByRole('button', { name: /^Weight/ }))
    expect(within(dialog).getByRole('radiogroup', { name: 'Weight unit' })).toBeInTheDocument()
    fireEvent.click(within(dialog).getByRole('button', { name: /^Something else/ }))
    fireEvent.change(within(dialog).getByLabelText('Name'), { target: { value: 'Synthetic steps' } })
    fireEvent.change(within(dialog).getByLabelText('Target'), { target: { value: '9000' } })
    mockPostRaw.mockResolvedValue(answer({ goal: detail({ id: 13 }) }))
    fireEvent.click(within(dialog).getByRole('button', { name: 'Add goal' }))
    await waitFor(() => expect(mockPostRaw).toHaveBeenCalledWith(`${base}/goals`, expect.objectContaining({ measure: 'vital', analyte: null, name: 'Synthetic steps', unit: null, target_high: 9000, recheck_every: 'week' })))
  })

  it('shows a viewer the goals with nothing to change', async () => {
    serve([goal()], false)
    show()
    await screen.findByRole('article', { name: 'Weight' })
    expect(screen.queryByRole('button', { name: /add/i })).toBeNull()
  })

  it('says when goals could not be loaded, and tries again', async () => {
    mockGet.mockRejectedValue('Synthetic failure')
    show()
    expect(await screen.findByRole('alert')).toHaveTextContent('Synthetic failure')
    serve([goal()])
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }))
    expect(await screen.findByRole('article', { name: 'Weight' })).toBeInTheDocument()
  })
})
