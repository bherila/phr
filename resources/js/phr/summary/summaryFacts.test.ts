import type { LatestLab } from '@/phr/labs/labTests'
import type { PhrDicomStudy, PhrOfficeVisit, PhrVital } from '@/phr/types'

import { headlineLabs, headlineVitals, recentItems } from './summaryFacts'

function lab(trend: string, state: 'in' | 'out', at: string, count = 2, recent: string[] = []): LatestLab {
  return {
    trend, name: trend, unit: '', value: '1', count, previous: null, recent: recent.map((date, index) => ({ result_id: index, at: date, value: 1 })),
    latest: { at, value: 1, resulting_lab: 'Lab A' } as LatestLab['latest'], standing: { state, critical: false, label: '' },
  }
}

function vital(id: number, name: string, value: string, at: string, extra: Partial<PhrVital> = {}): PhrVital {
  return {
    id, patient_id: 7, user_id: 1, vital_name: name, vital_date: at, observed_at: null, vital_value: value, value_numeric: value, value_numeric_secondary: null, unit: 'lb', secondary_unit: null,
    body_site: null, source: null, notes: null, created_at: null, updated_at: null, ...extra,
  }
}

it('leads with what is out of range, newest first, then what is measured most', () => {
  const labs = [lab('once', 'in', '2026-01-01', 1), lab('old-out', 'out', '2025-01-01', 1), lab('often', 'in', '2026-01-01', 9), lab('new-out', 'out', '2026-01-01', 1), lab('twice', 'in', '2026-01-01', 2)]
  expect(headlineLabs(labs, 9).map((item) => item.trend)).toEqual(['new-out', 'old-out', 'often', 'twice', 'once'])
  expect(headlineLabs(labs, 1).map((item) => item.trend)).toEqual(['new-out'])
})

it('reads blood pressure as one number and never compares two units', () => {
  const [pressure, weight] = headlineVitals([
    vital(1, 'Blood Pressure', '128', '2026-01-01', { unit: 'mmHg', value_numeric_secondary: '82' }),
    vital(2, 'Blood Pressure', '122', '2026-02-01', { unit: 'mmHg', value_numeric_secondary: '76' }),
    vital(3, 'Weight', '76', '2026-02-01', { unit: 'kg' }),
    vital(4, 'Weight', '170', '2026-03-01'),
    vital(5, 'Weight', '999', '2026-04-01', { review_status: 'rejected' }),
    vital(6, 'Birth weight percentile', '40', '2026-05-01'),
  ])
  expect([pressure?.value, pressure?.unit, pressure?.previous?.value]).toEqual(['122/76', 'mmHg', '128/82'])
  expect([weight?.value, weight?.unit, weight?.previous]).toEqual(['170', 'lb', null])
  expect(headlineVitals([])).toEqual([])
})

it('names both units of a blood pressure given in two', () => {
  const mixed = { unit: 'mmHg', secondary_unit: 'kPa' }
  const [pressure] = headlineVitals([
    vital(1, 'Blood Pressure', '118', '2026-01-01', { ...mixed, value_numeric_secondary: '10.4' }),
    vital(2, 'Blood Pressure', '125', '2026-01-15', { unit: 'mmHg', value_numeric_secondary: '80' }),
    vital(3, 'Blood Pressure', '120', '2026-02-01', { ...mixed, value_numeric_secondary: '10.7' }),
  ])
  expect([pressure?.value, pressure?.unit, pressure?.previous?.value]).toEqual(['120 mmHg / 10.7 kPa', null, '118 mmHg / 10.4 kPa'])
})

it('lists what happened, not what is still to come or was cancelled', () => {
  const visit = (id: number, date: string, state: string | null = null): PhrOfficeVisit => ({ id, visit_date: date, visit_started_at: null, visit_type: `Visit ${id}`, provider_name: 'Dr. Synthetic', facility_name: null, encounter_state: state }) as PhrOfficeVisit
  const items = recentItems({
    patientId: 7,
    labs: [lab('a', 'in', '2026-05-01 08:00:00', 2, ['2025-05-01 08:00:00', '2026-05-01 08:00:00']), lab('b', 'in', '2026-05-01 09:00:00')],
    visits: [visit(1, '2026-06-01'), visit(2, '2027-01-01'), visit(3, '2026-06-02', 'cancelled')],
    studies: [{ id: 4, study_date: '2026-05-15', description: null, modalities: 'CT' } as PhrDicomStudy],
    today: '2026-07-01',
    limit: 6,
  })
  expect(items.map(({ date, title, detail, href }) => [date, title, detail, href])).toEqual([
    ['2026-06-01', 'Visit 1', 'Dr. Synthetic', '/phr/patient/7/office-visits/1'],
    ['2026-05-15', 'Imaging study', 'CT', '/phr/patient/7/imaging/4'],
    ['2026-05-01', 'Lab results', 'Lab A', '/phr/patient/7/labs?view=reports'],
    ['2025-05-01', 'Lab results', null, '/phr/patient/7/labs?view=reports'],
  ])
})
