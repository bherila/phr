import '@testing-library/jest-dom'

import { act, fireEvent, render, screen, within } from '@testing-library/react'

import { fetchWrapper } from '@/fetchWrapper'
import { resetDisplayPreferences } from '@/lib/displayPreferences'
import { recordChanged } from '@/phr/clinical/recordChanges'
import type { PhrImmunization } from '@/phr/types'

import OfficeVisitsPage from './OfficeVisitsPage'

jest.mock('@/phr/imports/ehi/EhiPendingBanner', () => ({ EhiPendingBanner: () => null }))

const VISIT = {
  id: 8, patient_id: 42, user_id: 7, visit_type: 'Synthetic follow-up', visit_date: '2030-04-15', visit_started_at: null, visit_ended_at: null,
  provider_name: 'Synthetic clinician', provider_specialty: null, facility_name: 'Synthetic clinic',
  chief_complaint: 'Synthetic complaint', assessment: null, plan: null, subjective: null, objective: null,
  icd10_codes: null, cpt_codes: null, review_status: 'pending_review', created_at: null, updated_at: null,
}
const SHOT = {
  id: 27, patient_id: 42, user_id: 7, name: 'Synthetic shot', performed_on: '2030-04-14', performed_at: null,
  status: 'completed', review_status: 'confirmed', cpt_code: '95115', snomed_code: null,
  performer_name: 'Synthetic clinician', performer_specialty: null, facility_name: 'Synthetic clinic',
  reason: null, outcome: null, notes: null, raw_text: null, created_at: null, updated_at: null,
}
const IMMUNIZATION: PhrImmunization = {
  id: 31, patient_id: 42, user_id: 7, vaccine_name: 'Synthetic initial vaccine',
  cvx_code: null, manufacturer: 'Synthetic manufacturer', lot_number: null,
  administered_on: '2030-04-14', dose_number: 1, series_doses: 3,
  site: null, route: null, administered_by: null, facility_name: null,
  notes: null, raw_text: null, review_status: 'pending_review', created_at: null, updated_at: null,
}

beforeEach(() => resetDisplayPreferences())
afterEach(() => jest.restoreAllMocks())

it('uses the timeline width, preserves dates and review at compact sizes, and opens each record kind', async () => {
  jest.spyOn(fetchWrapper, 'get').mockImplementation(async (url) => {
    if (url.includes('/office-visits')) return { office_visits: [VISIT], can_manage: false }
    if (url.includes('/procedures')) return { procedures: [SHOT], can_manage: false }
    if (url.includes('/immunizations')) return { immunizations: [], can_manage: false }
    throw new Error(`Unexpected request: ${url}`)
  })
  const onDrill = jest.fn()
  render(<OfficeVisitsPage patientId={42} onDrill={onDrill} />)
  const title = await screen.findByText('Synthetic follow-up')
  const list = screen.getByRole('list', { name: 'Visit timeline' })
  expect(list).toHaveClass('@container/record-list')
  const row = title.closest('li')!
  expect(row.querySelector('.grid')).toHaveClass('@[960px]/record-list:grid-cols-[190px_minmax(0,1fr)_auto]')
  const compact = within(row).getByText(/2030-04-15 · Office Visit · 1 day since previous encounter/)
  expect(compact).toHaveClass('@[960px]/record-list:hidden')
  expect(within(row).getByRole('img', { name: 'Pending review' })).toHaveClass('@[560px]/record-list:hidden')
  expect(within(row).getByText('Synthetic complaint', { exact: false })).toHaveClass('hidden', '@[960px]/record-list:block')
  expect(title.closest('[class*="wrap-anywhere"]')).toBeInTheDocument()
  fireEvent.keyDown(row, { key: 'Enter' })
  expect(onDrill).toHaveBeenLastCalledWith({ id: 'office-visit-detail', instance: '8' })
  fireEvent.keyDown(screen.getByText('Single allergy injection').closest('li')!, { key: 'Enter' })
  expect(onDrill).toHaveBeenLastCalledWith({ id: 'procedure-detail', instance: '27' })
})

it('reloads changed procedures so a detail save reaches the combined timeline', async () => {
  let shotName = '95115'
  const get = jest.spyOn(fetchWrapper, 'get').mockImplementation(async (url) => {
    if (url.includes('/office-visits')) return { office_visits: [VISIT], can_manage: false }
    if (url.includes('/procedures')) return { procedures: [{ ...SHOT, cpt_code: shotName }], can_manage: false }
    if (url.includes('/immunizations')) return { immunizations: [], can_manage: false }
    throw new Error(`Unexpected request: ${url}`)
  })
  render(<OfficeVisitsPage patientId={42} />)
  await screen.findByText('Single allergy injection')
  act(() => recordChanged({ resource: 'procedures', patientId: 99, recordId: 27, origin: 'detail' }))
  expect(get).toHaveBeenCalledTimes(3)
  shotName = '95117'
  act(() => recordChanged({ resource: 'procedures', patientId: 42, recordId: 27, origin: 'detail' }))
  expect(await screen.findByText('Multiple allergy injections')).toBeInTheDocument()
  expect(screen.queryByText('Single allergy injection')).not.toBeInTheDocument()
  expect(get).toHaveBeenCalledTimes(6)
})

it('reloads immunizations after a detail edit and updates clinical text and timeline order', async () => {
  const other = { ...IMMUNIZATION, id: 32, vaccine_name: 'Synthetic other vaccine', administered_on: '2030-04-13' }
  let immunizations = [IMMUNIZATION, other]
  const get = jest.spyOn(fetchWrapper, 'get').mockImplementation(async (url) => {
    if (url.includes('/office-visits')) return { office_visits: [VISIT], can_manage: false }
    if (url.includes('/procedures')) return { procedures: [], can_manage: false }
    if (url.includes('/immunizations')) return { immunizations, can_manage: false }
    throw new Error(`Unexpected request: ${url}`)
  })
  const { unmount } = render(<OfficeVisitsPage patientId={42} />)
  await screen.findByText(IMMUNIZATION.vaccine_name)
  const rowOrder = () => within(screen.getByRole('list', { name: 'Visit timeline' }))
    .getAllByRole('listitem').map((row) => row.getAttribute('data-record-row'))
  expect(rowOrder()).toEqual(['office-8', 'immunization-31', 'immunization-32'])

  await act(async () => {
    recordChanged({ resource: 'immunizations', patientId: 99, recordId: 31, origin: 'detail' })
    recordChanged({ resource: 'medications', patientId: 42, recordId: 31, origin: 'detail' })
    recordChanged({ resource: 'immunizations', patientId: 42, recordId: 31, origin: 'list' })
  })
  expect(get).toHaveBeenCalledTimes(3)

  immunizations = [{ ...IMMUNIZATION, vaccine_name: 'Updated synthetic vaccine', administered_on: '2030-04-16', dose_number: 2 }, other]
  act(() => recordChanged({ resource: 'immunizations', patientId: 42, recordId: 31, origin: 'detail' }))
  const updatedRow = (await screen.findByText('Updated synthetic vaccine')).closest('li')!
  expect(screen.queryByText(IMMUNIZATION.vaccine_name)).not.toBeInTheDocument()
  expect(within(updatedRow).getByText('2030-04-16')).toBeInTheDocument()
  expect(within(updatedRow).getByText('Dose 2 of 3')).toBeInTheDocument()
  expect(rowOrder()).toEqual(['immunization-31', 'office-8', 'immunization-32'])
  expect(get).toHaveBeenCalledTimes(6)

  unmount()
  act(() => recordChanged({ resource: 'immunizations', patientId: 42, recordId: 31, origin: 'detail' }))
  expect(get).toHaveBeenCalledTimes(6)
})

it.each(['review rejection', 'deletion'] as const)('removes an immunization after a detail %s without losing the visit', async (change) => {
  let immunizations = [IMMUNIZATION]
  const get = jest.spyOn(fetchWrapper, 'get').mockImplementation(async (url) => {
    if (url.includes('/office-visits')) return { office_visits: [VISIT], can_manage: false }
    if (url.includes('/procedures')) return { procedures: [], can_manage: false }
    if (url.includes('/immunizations')) return { immunizations: immunizations.filter((record) => record.review_status !== 'rejected'), can_manage: false }
    throw new Error(`Unexpected request: ${url}`)
  })
  render(<OfficeVisitsPage patientId={42} />)
  await screen.findByText(IMMUNIZATION.vaccine_name)
  immunizations = change === 'deletion' ? [] : [{ ...IMMUNIZATION, review_status: 'rejected' }]

  await act(async () => recordChanged({ resource: 'immunizations', patientId: 42, recordId: 31, origin: 'detail' }))
  const list = screen.getByRole('list', { name: 'Visit timeline' })
  expect(within(list).queryByText(IMMUNIZATION.vaccine_name)).not.toBeInTheDocument()
  expect(within(list).getByText(VISIT.visit_type)).toBeInTheDocument()
  expect(within(list).getAllByRole('listitem')).toHaveLength(1)
  expect(get).toHaveBeenCalledTimes(6)
})

it('adds a visit in a dialog, leaving the timeline where it is, then opens the new visit', async () => {
  jest.spyOn(fetchWrapper, 'get').mockImplementation(async (url) => {
    if (String(url).includes('/office-visits')) return { office_visits: [VISIT], can_manage: true }
    if (String(url).includes('/procedures')) return { procedures: [], can_manage: true }
    return { immunizations: [], can_manage: true }
  })
  const post = jest.spyOn(fetchWrapper, 'post').mockResolvedValue({ office_visit: { ...VISIT, id: 9, visit_type: 'Telehealth', review_status: 'confirmed' } })
  const onDrill = jest.fn()
  render(<OfficeVisitsPage patientId={42} onDrill={onDrill} />)

  fireEvent.click(await screen.findByRole('button', { name: 'Add visit' }))
  const dialog = await screen.findByRole('dialog', { name: 'Add visit' })
  expect(within(dialog).getByLabelText('Type')).toHaveAttribute('maxLength', '100')
  fireEvent.change(within(dialog).getByLabelText('Type'), { target: { value: 'Telehealth' } })
  fireEvent.change(within(dialog).getByLabelText('Chief Complaint'), { target: { value: 'Synthetic cough' } })
  await act(async () => { fireEvent.click(within(dialog).getByRole('button', { name: 'Add visit' })) })

  expect(post).toHaveBeenCalledWith('/api/phr/patients/42/office-visits', expect.objectContaining({ visit_type: 'Telehealth', chief_complaint: 'Synthetic cough', visit_date: null }))
  expect(onDrill).toHaveBeenCalledWith({ id: 'office-visit-detail', instance: '9' })
  expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
})

it('keeps a refused visit in the dialog with the reason', async () => {
  jest.spyOn(fetchWrapper, 'get').mockImplementation(async (url) => {
    if (String(url).includes('/office-visits')) return { office_visits: [], can_manage: true }
    if (String(url).includes('/procedures')) return { procedures: [], can_manage: true }
    return { immunizations: [], can_manage: true }
  })
  jest.spyOn(fetchWrapper, 'post').mockRejectedValue({ message: 'The visit date field must be a valid date.' })
  render(<OfficeVisitsPage patientId={42} />)

  fireEvent.click(await screen.findByRole('button', { name: 'Add visit' }))
  const dialog = await screen.findByRole('dialog', { name: 'Add visit' })
  fireEvent.change(within(dialog).getByLabelText('Provider'), { target: { value: 'Synthetic clinician' } })
  await act(async () => { fireEvent.click(within(dialog).getByRole('button', { name: 'Add visit' })) })

  expect(within(dialog).getByRole('alert')).toHaveTextContent('must be a valid date')
  expect(within(dialog).getByLabelText('Provider')).toHaveValue('Synthetic clinician')
})
