import { aimText, endedText, type Goal, goalStanding, meetsTarget, previewText, readingText, savedText, setByText, targetText, typedFor, typedNumber } from './goals'
import { goal, LDL, PRESSURE, reading } from './testGoals'

const words = (value: Goal): string[] => {
  const { tone, label, detail } = goalStanding(value)
  return [tone, label, detail]
}

describe('what a goal says', () => {
  it('names the target the way it is counted: a weight includes its number, the rest do not', () => {
    expect(targetText(goal())).toBe('160 lb or less')
    expect(targetText(goal({ direction: 'over', target_low: 120, target_high: null }))).toBe('120 lb or more')
    expect(targetText(goal(LDL))).toBe('under 100 mg/dL')
    expect(targetText(goal(PRESSURE))).toBe('under 130/80')
    expect(targetText(goal({ direction: 'between', target_low: 150, target_high: 160.5 }))).toBe('between 150 and 160.5 lb')
    expect(targetText(goal({ measure: 'lab', name: 'Hemoglobin A1c', unit: '%', target_high: 5.7 }))).toBe('under 5.7%')
  })

  it('aims to get somewhere, or to stay there when it started on target', () => {
    expect(aimText(goal({ target_date: '2027-06-01' }))).toBe('Get to 160 lb by 2027-06-01')
    expect(aimText(goal(LDL))).toBe('Get under 100 mg/dL')
    expect(aimText(goal({ ...PRESSURE, progress: { aim: 'keep' } }))).toBe('Stay under 130/80')
    expect(aimText(goal({ progress: { aim: 'keep' } }))).toBe('Stay at 160 lb or less')
  })

  it('says whose target it is', () => {
    expect(setByText(goal())).toBe('Personal goal, set 2026-07-18')
    expect(setByText(goal({ clinician_name: 'Synthetic Doctor, MD' }))).toBe('Set with Synthetic Doctor, MD on 2026-07-18')
  })

  it('says how far there is to go and how far it has come', () => {
    expect(words(goal())).toEqual(['primary', '8 to go', 'Down 6 since the goal was set'])
  })

  it('says a number moving away as plainly, in the same tone', () => {
    expect(words(goal({ progress: { change: { primary: 2, secondary: null }, gap: { primary: 16, secondary: null }, moving: 'away' } })))
      .toEqual(['primary', '16 to go', 'Up 2 since the goal was set'])
  })

  it('gives a blood pressure no single distance', () => {
    expect(words(goal({ ...PRESSURE, progress: { change: { primary: -4, secondary: 2 }, gap: { primary: 5, secondary: null } } })))
      .toEqual(['primary', 'Not there yet', 'Top down 4, bottom up 2 since the goal was set'])
  })

  it('does not say "0 to go" for a number that sits on an excluded target', () => {
    expect(words(goal({ ...LDL, progress: { gap: { primary: 0, secondary: null } } }))[1]).toBe('Not there yet')
  })

  it('says what is on target, reached, old, missing or paused', () => {
    expect(words(goal({ ...PRESSURE, progress: { state: 'on_target', streak: 2 } }))).toEqual(['success', 'On target', 'Last 2 readings under 130/80'])
    expect(words(goal({ progress: { state: 'reached', reached_on: '2026-12-20' } }))).toEqual(['success', 'Reached on 2026-12-20', 'Finish it, keep it going, or set a new target'])
    expect(words(goal({ progress: { state: 'stale' } }))).toEqual(['neutral', 'No reading since 2026-12-20', 'Down 6 since the goal was set'])
    expect(words(goal({ progress: { state: 'no_readings', latest: null, baseline: null, change: null } }))).toEqual(['neutral', 'No readings yet', 'Your first reading is the starting point'])
    expect(words(goal({ status: 'paused', progress: { state: 'paused' } }))).toEqual(['neutral', 'Paused', 'Readings are still saved'])
  })

  it('says why a result cannot be compared, and converts nothing', () => {
    const blocked = { type: 'lab', id: 1, at: '2026-12-20 08:00:00', written: '3.1', unit: 'mmol/L' } as const
    const say = (problem: 'other_unit' | 'no_unit' | 'not_numeric' | 'limit', written = '3.1'): string => goalStanding(goal({ ...LDL, progress: { state: 'not_comparable', blocked: { ...blocked, problem, written } } })).detail
    expect(say('other_unit')).toBe('Latest result is in mmol/L, the goal is in mg/dL')
    expect(say('no_unit')).toBe('Latest result has no unit')
    expect(say('limit', '>90')).toBe('Latest result is only a limit, >90 mg/dL')
    expect(say('not_numeric', 'pending')).toBe('Latest result is “pending”, not a number')
  })

  it('says how a finished goal ended', () => {
    expect(endedText(goal({ status: 'finished', readings: [reading(159.5, '2026-12-20')], progress: { state: 'finished', reached_on: '2026-12-20' } }))).toBe('Reached 159.5 lb on 2026-12-20')
    expect(endedText(goal({ status: 'finished', progress: { state: 'finished' } }))).toBe('Ended at 168 lb')
    expect(endedText(goal({ status: 'finished', progress: { state: 'finished', latest: null } }))).toBe('Ended with no readings')
  })

  it('says what a reading just saved means, and does not judge one reading', () => {
    expect(savedText(goal())).toBe('8 lb to go to your goal, 160 lb or less.')
    expect(savedText(goal({ progress: { state: 'reached' } }))).toBe('You reached your goal, 160 lb or less.')
    expect(savedText(goal(PRESSURE))).toBe('Not under 130/80. One reading is only one reading.')
  })
})

describe('a goal still being typed', () => {
  it('reads a decimal comma and refuses what is not a positive number', () => {
    expect([typedNumber(' 5.7 '), typedNumber('5,7'), typedNumber('.5'), typedNumber('0')]).toEqual([5.7, 5.7, 0.5, 0])
    expect([typedFor('vital', '0'), typedFor('weight', '0'), typedFor('blood_pressure', '0')]).toEqual([0, null, null])
    expect(['', '12a', '-4', '1,000', '1e3'].map(typedNumber)).toEqual([null, null, null, null, null])
  })

  it('counts the target number only for a weight or a range', () => {
    const at = (value: number): ReturnType<typeof reading> => reading(value, '2026-12-20')
    expect(meetsTarget(goal(), at(160))).toBe(true)
    expect(meetsTarget(goal(LDL), at(100))).toBe(false)
    expect(meetsTarget(goal({ direction: 'between', target_low: 150, target_high: 160 }), at(150))).toBe(true)
    expect(meetsTarget(goal({ direction: 'over', target_low: 160, target_high: null }), at(159))).toBe(false)
    expect(meetsTarget(goal(PRESSURE), { ...at(126), secondary: 82 })).toBe(false)
    expect(meetsTarget(goal(LDL), { ...at(90), comparator: '>' })).toBeNull()
  })

  it('says how far the newest number is from it', () => {
    expect(previewText(goal(LDL), reading(118, '2026-11-18'))).toBe('18 to go')
    expect(previewText(goal(LDL), reading(100, '2026-11-18'))).toBe('Not there yet')
    expect(previewText(goal({ direction: 'between', target_low: 170, target_high: 180 }), reading(168, '2026-12-20'))).toBe('2 to go')
    expect(previewText(goal(), reading(150, '2026-12-20'))).toMatch(/already there/)
    expect(previewText(goal(), null)).toBe('Your first reading is the starting point.')
  })

  it('writes a reading with its unit', () => {
    expect(readingText(goal(PRESSURE), reading(122, '2026-12-20', { secondary: 76 }))).toBe('122/76 mmHg')
    expect(readingText(goal(LDL), reading(5, '2026-12-20', { comparator: '<' }))).toBe('<5 mg/dL')
  })
})
