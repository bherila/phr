import '@testing-library/jest-dom'

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'

import type { AppChange, AppChangesResponse, DeletedRecord, DeletedRecordsResponse } from './historyApi'
import { recordUrl } from './historyApi'
import HistoryPage from './HistoryPage'

const mockGet = jest.fn()
const mockPost = jest.fn()

jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: {
    get: (...args: unknown[]) => mockGet(...args),
    post: (...args: unknown[]) => mockPost(...args),
  },
  getCsrfToken: () => null,
}))

const PATIENT = 7
const CHANGES_URL = `/api/phr/patients/${PATIENT}/app-changes`
const DELETED_URL = `/api/phr/patients/${PATIENT}/deleted-records`
const VERSION = 'a'.repeat(64)

function change(overrides: Partial<AppChange> = {}): AppChange {
  return {
    id: 1,
    resource_type: 'allergies',
    record_id: 3,
    action: 'created',
    related_resource_type: null,
    related_record_id: null,
    client_id: 'client-1',
    client_name: 'Synthetic Assistant',
    acting_user_name: 'Pat Example',
    created_at: '2026-03-04T05:06:07Z',
    restorable: false,
    version: null,
    ...overrides,
  }
}

function changes(rows: AppChange[], overrides: Partial<AppChangesResponse> = {}): AppChangesResponse {
  return {
    changes: rows,
    apps: [{ client_id: 'client-1', name: 'Synthetic Assistant' }, { client_id: 'client-2', name: 'Synthetic Other App' }],
    actions: ['created', 'updated', 'deleted', 'restored'],
    next_before_id: null,
    ...overrides,
  }
}

function deleted(overrides: Partial<DeletedRecord> = {}): DeletedRecord {
  return {
    resource_type: 'conditions',
    id: 5,
    label: 'Synthetic condition',
    deleted_at: '2026-03-04T05:06:07Z',
    purge_at: '2026-04-03T05:06:07Z',
    deleted_by: { kind: 'app', name: 'Synthetic Assistant', client_id: 'client-1' },
    version: VERSION,
    health_log_id: null,
    entries_deleted_with: null,
    blocked_reason: null,
    ...overrides,
  }
}

function deletedList(records: DeletedRecord[], retentionDays = 30): DeletedRecordsResponse {
  return { records, truncated: false, limit: 200, retention_days: retentionDays }
}

beforeEach(() => {
  mockGet.mockReset()
  mockPost.mockReset()
})

it('lists what connected apps changed, links each record, and filters by app and action', async () => {
  mockGet.mockImplementation((url: string) => Promise.resolve(
    url.startsWith(CHANGES_URL) ? changes([change(), change({ id: 2, action: 'linked', resource_type: 'lab-results', record_id: 9, related_resource_type: 'office-visits', related_record_id: 4 })]) : { summary: {} },
  ))
  render(<HistoryPage patientId={PATIENT} />)

  const list = await screen.findByRole('list', { name: 'Connected app changes' })
  const rows = await within(list).findAllByRole('listitem')
  expect(rows).toHaveLength(2)
  expect(within(rows[0]!).getByRole('link', { name: 'Allergy #3' })).toHaveAttribute('href', recordUrl(PATIENT, 'allergies', 3))
  expect(rows[0]).toHaveTextContent('Synthetic Assistant for Pat Example')
  expect(rows[1]).toHaveTextContent('Visit #4')

  fireEvent.change(screen.getByLabelText('Filter by app'), { target: { value: 'client-2' } })
  await waitFor(() => expect(mockGet).toHaveBeenLastCalledWith(`${CHANGES_URL}?client_id=client-2`))
  fireEvent.change(screen.getByLabelText('Filter by action'), { target: { value: 'deleted' } })
  await waitFor(() => expect(mockGet).toHaveBeenLastCalledWith(`${CHANGES_URL}?client_id=client-2&action=deleted`))
})

it('restores a record a connected app deleted, by the version of that delete', async () => {
  let restored = false
  mockGet.mockImplementation((url: string) => Promise.resolve(
    url.startsWith(CHANGES_URL)
      ? changes([change({ action: 'deleted', restorable: !restored, version: restored ? null : VERSION })])
      : { summary: { total: 0, sections: {}, ai_results: 0 }, can_manage: true },
  ))
  mockPost.mockImplementation(() => {
    restored = true
    return Promise.resolve({ outcome: 'restored', resource_type: 'allergies', id: 3, review_status: 'pending_review', restored_with: [] })
  })
  render(<HistoryPage patientId={PATIENT} />)

  fireEvent.click(await screen.findByRole('button', { name: 'Restore Allergy #3' }))

  expect(await screen.findByRole('status')).toHaveTextContent('Allergy restored. It is waiting for review.')
  expect(mockPost).toHaveBeenCalledWith(`/api/phr/patients/${PATIENT}/deleted-records/allergies/3/restore`, { expected_version: VERSION })
  await waitFor(() => expect(screen.queryByRole('button', { name: 'Restore Allergy #3' })).not.toBeInTheDocument())
})

it('lists deleted records with who deleted them, and restores one', async () => {
  let records = [
    deleted(),
    deleted({ resource_type: 'health-logs', id: 6, label: 'Synthetic log', deleted_by: { kind: 'person', name: null, client_id: null }, entries_deleted_with: 2 }),
    deleted({ resource_type: 'health-log-entries', id: 8, label: null, blocked_reason: 'parent_deleted', health_log_id: 2 }),
  ]
  mockGet.mockImplementation((url: string) => Promise.resolve(
    url === DELETED_URL ? deletedList(records) : url.startsWith(CHANGES_URL) ? changes([]) : { summary: { total: 0, sections: {}, ai_results: 0 }, can_manage: true },
  ))
  mockPost.mockImplementation(() => {
    records = records.slice(1)
    return Promise.resolve({ outcome: 'restored', resource_type: 'conditions', id: 5, review_status: 'pending_review', restored_with: [] })
  })
  render(<HistoryPage patientId={PATIENT} />)
  fireEvent.click(await screen.findByRole('tab', { name: 'Deleted records' }))

  const list = await screen.findByRole('list', { name: 'Deleted records list' })
  const rows = await within(list).findAllByRole('listitem')
  expect(rows[0]).toHaveTextContent('by Synthetic Assistant')
  expect(rows[1]).toHaveTextContent('by a person in PHR')
  expect(rows[1]).toHaveTextContent('with 2 entries')
  expect(within(rows[2]!).getByRole('button', { name: 'Restore Health log entry #8' })).toBeDisabled()
  expect(rows[2]).toHaveTextContent('Restore the log to bring it back.')

  fireEvent.click(within(rows[0]!).getByRole('button', { name: 'Restore Synthetic condition' }))

  expect(await screen.findByRole('status')).toHaveTextContent('Synthetic condition restored. It is waiting for review.')
  expect(mockPost).toHaveBeenCalledWith(`/api/phr/patients/${PATIENT}/deleted-records/conditions/5/restore`, { expected_version: VERSION })
  await waitFor(() => expect(within(screen.getByRole('list', { name: 'Deleted records list' })).getAllByRole('listitem')).toHaveLength(2))
})

it('says when each deleted record is removed for good, and that one past it cannot be restored', async () => {
  mockGet.mockImplementation((url: string) => Promise.resolve(url === DELETED_URL
    ? deletedList([deleted(), deleted({ resource_type: 'allergies', id: 7, label: 'Synthetic allergy', purge_at: '2026-02-01T00:00:00Z', blocked_reason: 'purged' })])
    : changes([])))
  render(<HistoryPage patientId={PATIENT} />)
  fireEvent.click(await screen.findByRole('tab', { name: 'Deleted records' }))

  expect(await screen.findByText('Deleted records are kept for 30 days, then removed for good with their files.')).toBeInTheDocument()
  const rows = await within(await screen.findByRole('list', { name: 'Deleted records list' })).findAllByRole('listitem')
  expect(rows[0]).toHaveTextContent('Removed for good')
  expect(rows[0]).toHaveTextContent('unless restored')
  expect(within(rows[0]!).getByRole('button', { name: 'Restore Synthetic condition' })).toBeEnabled()
  expect(rows[1]).toHaveTextContent('is being removed for good')
  expect(rows[1]).not.toHaveTextContent('unless restored')
  expect(within(rows[1]!).getByRole('button', { name: 'Restore Synthetic allergy' })).toBeDisabled()
})

it('says deleted records are kept while the purge is off', async () => {
  mockGet.mockImplementation((url: string) => Promise.resolve(url === DELETED_URL ? deletedList([deleted({ purge_at: null })], 0) : changes([])))
  render(<HistoryPage patientId={PATIENT} />)
  fireEvent.click(await screen.findByRole('tab', { name: 'Deleted records' }))

  expect(await screen.findByText('Deleted records are kept until you restore them.')).toBeInTheDocument()
  const rows = await within(await screen.findByRole('list', { name: 'Deleted records list' })).findAllByRole('listitem')
  expect(rows[0]).not.toHaveTextContent('Removed for good')
})

it('shows why a restore was refused', async () => {
  mockGet.mockImplementation((url: string) => Promise.resolve(url === DELETED_URL ? deletedList([deleted({ resource_type: 'health-logs', id: 6, label: 'Synthetic log' })]) : changes([])))
  mockPost.mockRejectedValue({ message: 'Another health log of this patient now has this name. Rename or delete that log first.', reason: 'name_reserved' })
  render(<HistoryPage patientId={PATIENT} />)
  fireEvent.click(await screen.findByRole('tab', { name: 'Deleted records' }))

  fireEvent.click(await screen.findByRole('button', { name: 'Restore Synthetic log' }))

  expect(await screen.findByRole('alert')).toHaveTextContent('Another health log of this patient now has this name.')
})

it('says when nothing was changed or deleted, and shows a refusal for a viewer', async () => {
  mockGet.mockImplementation((url: string) => (url === DELETED_URL ? Promise.reject({ message: 'You do not have write access to this patient.' }) : Promise.resolve(changes([]))))
  render(<HistoryPage patientId={PATIENT} />)
  expect(await screen.findByText('No connected app has changed this patient\'s records.')).toBeInTheDocument()
  fireEvent.click(screen.getByRole('tab', { name: 'Deleted records' }))
  expect(await screen.findByRole('alert')).toHaveTextContent('You do not have write access to this patient.')
})

it('links each record type to where it opens', () => {
  expect(recordUrl(PATIENT, 'eobs', 4)).toBe(`/phr/patient/${PATIENT}/eobs/4`)
  expect(recordUrl(PATIENT, 'episodes', 2)).toBe(`/phr/patient/${PATIENT}/office-visits/episode/2`)
  expect(recordUrl(PATIENT, 'health-log-entries', 2)).toBe(`/phr/patient/${PATIENT}/health-log`)
  expect(recordUrl(PATIENT, 'import-results', 2)).toBe(`/phr/imports?patient_id=${PATIENT}`)
  expect(recordUrl(PATIENT, 'allergies', null)).toBeNull()
})
