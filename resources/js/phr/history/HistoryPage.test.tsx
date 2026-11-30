import '@testing-library/jest-dom'

import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'

import type { AccessEvent, AccessEventsResponse, AppChange, AppChangesResponse, DeletedRecord, DeletedRecordsResponse } from './historyApi'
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
const ACCESS_URL = `/api/phr/patients/${PATIENT}/access-events`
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

function accessEvent(overrides: Partial<AccessEvent> = {}): AccessEvent {
  return {
    id: 1,
    user_id: 11,
    user_name: 'Synthetic Viewer',
    kind: 'viewed',
    resource_type: 'allergies',
    resource_id: 3,
    occurred_at: '2026-03-04T15:06:07Z',
    ...overrides,
  }
}

function accessList(events: AccessEvent[], overrides: Partial<AccessEventsResponse> = {}): AccessEventsResponse {
  return {
    events,
    people: [{ user_id: 11, name: 'Synthetic Viewer' }, { user_id: 12, name: 'Synthetic Manager' }],
    kinds: ['viewed', 'downloaded', 'exported', 'backed_up'],
    next_before_id: null,
    retention_days: 365,
    ...overrides,
  }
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

it('lists who opened the patient\'s records by day, and filters by person, kind and dates', async () => {
  mockGet.mockImplementation((url: string) => Promise.resolve(url.includes('before_id=')
    ? accessList([accessEvent({ id: 5, occurred_at: '2026-02-01T12:00:00Z' })])
    : url.startsWith(ACCESS_URL)
    ? accessList([
        accessEvent(),
        accessEvent({ id: 2, kind: 'downloaded', resource_type: 'documents', resource_id: 9, occurred_at: '2026-03-04T14:00:00Z' }),
        accessEvent({ id: 3, user_id: 12, user_name: 'Synthetic Manager', resource_type: 'lab-results', resource_id: null, occurred_at: '2026-03-01T12:00:00Z' }),
        accessEvent({ id: 4, user_id: null, user_name: null, kind: 'exported', resource_type: 'exports', resource_id: 5, occurred_at: '2026-03-01T11:00:00Z' }),
      ], { next_before_id: 4 })
    : changes([])))
  render(<HistoryPage patientId={PATIENT} />)
  fireEvent.click(await screen.findByRole('tab', { name: 'Access' }))

  expect(await screen.findByText(/is kept for 365 days/)).toBeInTheDocument()
  const lists = await screen.findAllByRole('list', { name: /^Access on / })
  expect(lists).toHaveLength(2)
  const first = within(lists[0]!).getAllByRole('listitem')
  expect(first).toHaveLength(2)
  expect(first[0]).toHaveTextContent('Synthetic Viewer')
  expect(first[0]).toHaveTextContent('Viewed')
  expect(within(first[0]!).getByRole('link', { name: 'Allergy #3' })).toHaveAttribute('href', recordUrl(PATIENT, 'allergies', 3))
  expect(first[1]).toHaveTextContent('Opened or downloaded')
  expect(first[1]).toHaveTextContent('Document #9')
  const second = within(lists[1]!).getAllByRole('listitem')
  expect(second[0]).toHaveTextContent('Synthetic Manager')
  expect(second[0]).toHaveTextContent('Lab results')
  expect(second[1]).toHaveTextContent('A former user')
  expect(second[1]).toHaveTextContent('Export #5')

  fireEvent.change(screen.getByLabelText('Filter by person'), { target: { value: '12' } })
  await waitFor(() => expect(mockGet).toHaveBeenLastCalledWith(`${ACCESS_URL}?user_id=12`))
  fireEvent.change(screen.getByLabelText('Filter by kind'), { target: { value: 'downloaded' } })
  await waitFor(() => expect(mockGet).toHaveBeenLastCalledWith(`${ACCESS_URL}?user_id=12&kind=downloaded`))
  fireEvent.change(screen.getByLabelText('From date'), { target: { value: '2026-03-01' } })
  fireEvent.change(screen.getByLabelText('To date'), { target: { value: '2026-03-04' } })
  const from = new Date(2026, 2, 1).toISOString()
  const to = new Date(2026, 2, 5).toISOString()
  await waitFor(() => expect(mockGet).toHaveBeenLastCalledWith(`${ACCESS_URL}?${new URLSearchParams({ user_id: '12', kind: 'downloaded', from, to }).toString()}`))

  fireEvent.click(screen.getByRole('button', { name: 'Show older access' }))
  await waitFor(() => expect(mockGet).toHaveBeenLastCalledWith(`${ACCESS_URL}?${new URLSearchParams({ user_id: '12', kind: 'downloaded', from, to, before_id: '4' }).toString()}`))
  await waitFor(() => expect(screen.getAllByRole('list', { name: /^Access on / })).toHaveLength(3))
})

it('says when nobody opened the records, and shows a refusal for a viewer', async () => {
  mockGet.mockImplementation((url: string) => Promise.resolve(url.startsWith(ACCESS_URL) ? accessList([]) : changes([])))
  const { unmount } = render(<HistoryPage patientId={PATIENT} />)
  fireEvent.click(await screen.findByRole('tab', { name: 'Access' }))
  expect(await screen.findByText('Nobody has opened this patient\'s records since it was shared.')).toBeInTheDocument()
  unmount()

  mockGet.mockImplementation((url: string) => (url.startsWith(ACCESS_URL) ? Promise.reject({ message: 'You do not have write access to this patient.' }) : Promise.resolve(changes([]))))
  render(<HistoryPage patientId={PATIENT} />)
  fireEvent.click(await screen.findByRole('tab', { name: 'Access' }))
  expect(await screen.findByRole('alert')).toHaveTextContent('You do not have write access to this patient.')
})

function deferred<T>(): { promise: Promise<T>, resolve: (value: T) => void } {
  let resolve: (value: T) => void = () => undefined
  const promise = new Promise<T>((settle) => {
    resolve = settle
  })
  return { promise, resolve }
}

type Pending = Map<string, ReturnType<typeof deferred<AccessEventsResponse>>>

function holdAccessRequests(): Pending {
  const pending: Pending = new Map()
  mockGet.mockImplementation((url: string) => {
    if (!url.startsWith(ACCESS_URL)) return Promise.resolve(changes([]))
    const request = deferred<AccessEventsResponse>()
    pending.set(url, request)
    return request.promise
  })
  return pending
}

/** Answers a held request and lets every update it causes render. */
async function answer(pending: Pending, url: string, response: AccessEventsResponse): Promise<void> {
  await act(async () => {
    pending.get(url)!.resolve(response)
    await new Promise((settle) => setTimeout(settle, 0))
  })
}

it('shows only the latest filter\'s events when an earlier answer lands last', async () => {
  const pending = holdAccessRequests()
  render(<HistoryPage patientId={PATIENT} />)
  fireEvent.click(await screen.findByRole('tab', { name: 'Access' }))
  await waitFor(() => expect(pending.has(ACCESS_URL)).toBe(true))
  pending.get(ACCESS_URL)!.resolve(accessList([accessEvent()]))
  expect(await screen.findByRole('link', { name: 'Allergy #3' })).toBeInTheDocument()

  fireEvent.change(screen.getByLabelText('Filter by person'), { target: { value: '12' } })
  const earlier = `${ACCESS_URL}?user_id=12`
  await waitFor(() => expect(pending.has(earlier)).toBe(true))
  fireEvent.change(screen.getByLabelText('Filter by kind'), { target: { value: 'downloaded' } })
  const latest = `${ACCESS_URL}?user_id=12&kind=downloaded`
  await waitFor(() => expect(pending.has(latest)).toBe(true))

  // The latest filter answers first; the earlier one lands after it and is ignored.
  pending.get(latest)!.resolve(accessList([accessEvent({ id: 7, user_id: 12, user_name: 'Synthetic Manager', kind: 'downloaded', resource_type: 'documents', resource_id: 9 })]))
  expect(await screen.findByText('Document #9')).toBeInTheDocument()
  await answer(pending, earlier, accessList([accessEvent({ id: 8, user_id: 12, user_name: 'Synthetic Manager', resource_type: 'conditions', resource_id: 4 })]))
  expect(screen.queryByText('Condition #4')).not.toBeInTheDocument()
  expect(screen.getByText('Document #9')).toBeInTheDocument()
  expect(screen.getAllByRole('list', { name: /^Access on / })).toHaveLength(1)
})

it('drops an older page asked for before the filter changed', async () => {
  const pending = holdAccessRequests()
  render(<HistoryPage patientId={PATIENT} />)
  fireEvent.click(await screen.findByRole('tab', { name: 'Access' }))
  await waitFor(() => expect(pending.has(ACCESS_URL)).toBe(true))
  pending.get(ACCESS_URL)!.resolve(accessList([accessEvent()], { next_before_id: 1 }))

  fireEvent.click(await screen.findByRole('button', { name: 'Show older access' }))
  const older = `${ACCESS_URL}?before_id=1`
  await waitFor(() => expect(pending.has(older)).toBe(true))
  fireEvent.change(screen.getByLabelText('Filter by kind'), { target: { value: 'exported' } })
  const latest = `${ACCESS_URL}?kind=exported`
  await waitFor(() => expect(pending.has(latest)).toBe(true))

  pending.get(latest)!.resolve(accessList([accessEvent({ id: 9, kind: 'exported', resource_type: 'exports', resource_id: 5 })]))
  expect(await screen.findByText('Export #5')).toBeInTheDocument()
  await answer(pending, older, accessList([accessEvent({ id: 10, resource_type: 'vitals', resource_id: 2, occurred_at: '2026-02-01T12:00:00Z' })]))
  expect(screen.queryByText('Vital #2')).not.toBeInTheDocument()
  expect(screen.queryByText('Allergy #3')).not.toBeInTheDocument()
  expect(screen.getByText('Export #5')).toBeInTheDocument()
})
