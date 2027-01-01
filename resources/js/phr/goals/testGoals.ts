import type { Goal, GoalDetail, GoalReading } from './goals'

/** Goals for tests, with the server's shapes. Every value is made up. */
export function reading(value: number, at: string, overrides: Partial<GoalReading> = {}): GoalReading {
  return { type: 'vital', id: Math.round(value * 100), at: `${at} 08:00:00`, date_only: false, value, secondary: null, comparator: null, review_status: null, ...overrides }
}

export function goal(overrides: Partial<Omit<Goal, 'progress'>> & { progress?: Partial<Goal['progress']> } = {}): Goal {
  const { progress, ...rest } = overrides
  const latest = reading(168, '2026-12-20')
  return {
    id: 5,
    measure: 'weight',
    analyte: null,
    name: 'Weight',
    unit: 'lb',
    direction: 'under',
    target_low: null,
    target_high: 160,
    target_secondary: null,
    clinician_name: null,
    set_on: '2026-07-18',
    target_date: null,
    recheck_every: 'week',
    status: 'active',
    finished_on: null,
    visit_note: null,
    readings: [reading(174, '2026-07-17'), latest],
    ...rest,
    progress: {
      state: 'not_yet',
      aim: 'reach',
      latest,
      baseline: reading(174, '2026-07-17'),
      change: { primary: -6, secondary: null },
      moving: 'toward',
      gap: { primary: 8, secondary: null },
      reached_on: null,
      streak: 0,
      reading_count: 2,
      recheck_by: '2026-12-27',
      blocked: null,
      ...progress,
    },
  }
}

export const LDL = { measure: 'lab', analyte: 'ldl', name: 'LDL cholesterol', unit: 'mg/dL', target_high: 100 } as const
export const PRESSURE = { measure: 'blood_pressure', name: 'Blood pressure', unit: 'mmHg', target_high: 130, target_secondary: 80 } as const

export function detail(overrides: Parameters<typeof goal>[0] & Partial<Pick<GoalDetail, 'plan' | 'range' | 'events'>> = {}): GoalDetail {
  const { plan = [], range = null, events = [], ...rest } = overrides
  return { ...goal(rest), plan, range, events }
}

/** A raw response, as fetchWrapper's Raw requests give one. */
export function answer(body: unknown, status = 200): Pick<Response, 'ok' | 'status' | 'statusText' | 'json'> {
  return { ok: status < 400, status, statusText: '', json: () => Promise.resolve(body) }
}
