import { changeFrom, labStanding, type LabStandingFacts, resultStanding, type StoredLabResult } from '@/phr/labs/labStanding'

const FACTS: LabStandingFacts = { flag: null, value: 90, comparator: null, min: 70, max: 99, minInclusive: null, maxInclusive: null }

function read(facts: Partial<LabStandingFacts>): string {
  const standing = labStanding({ ...FACTS, ...facts })
  return `${standing.state}: ${standing.label}${standing.critical ? '!' : ''}`
}

describe('labStanding', () => {
  it.each<[string, Partial<LabStandingFacts>, string]>([
    ['a value inside its range', {}, 'in: In range'],
    ['a high flag, with the bound it is above', { flag: 'H', value: 111 }, 'out: Above 99'],
    ['a low flag in words', { flag: 'Low', value: 60 }, 'out: Below 70'],
    ['a value outside its range that nobody flagged', { value: 111 }, 'out: Above 99'],
    ['a flag for normal, over the range', { flag: 'N', value: 111 }, 'out: Above 99'],
    ['a flag for normal, inside the range', { flag: 'N' }, 'in: In range'],
    ['a flag for normal without a range', { flag: 'normal', min: null, max: null }, 'in: In range'],
    ['a generic flag, read against the range', { flag: 'A', value: 60 }, 'out: Below 70'],
    ['a generic flag on a word', { flag: 'A', value: null }, 'out: Abnormal'],
    ['a flag PHR does not know', { flag: 'POS', value: null }, 'out: Flagged POS'],
    ['a critical flag', { flag: 'HH', value: 400 }, 'out: Above 99, critical!'],
    ['a high flag the range does not bear out', { flag: 'H', value: 90 }, 'out: High'],
    ['a high flag where the bound stands for none', { flag: 'H', value: 111, max: 9999999 }, 'out: High'],
    ['a value on its bound', { value: 99 }, 'in: In range'],
    ['a value on a bound that is itself out', { value: 99, maxInclusive: false }, 'out: Above 99'],
    ['no flag and no range', { min: null, max: null }, 'unknown: '],
    ['a word with no flag', { value: null }, 'unknown: '],
    // A bound is out, or in, only where every value it stands for is.
    ['less than the lower bound', { comparator: '<', value: 70 }, 'out: Below 70'],
    ['less than a value inside the range', { comparator: '<', value: 80 }, 'unknown: '],
    ['less than an upper limit alone', { comparator: '<', value: 5, min: null, max: 10 }, 'in: In range'],
    ['more than an upper limit', { comparator: '>', value: 1000 }, 'out: Above 99'],
    // "≤70" may be 70, which is in a range that starts there.
    ['at most the lower bound', { comparator: '<=', value: 70 }, 'unknown: '],
    ['at most the lower bound, itself out', { comparator: '<=', value: 70, minInclusive: false }, 'out: Below 70'],
    ['at most a value under the lower bound', { comparator: '≤', value: 69 }, 'out: Below 70'],
    ['at least the upper bound', { comparator: '>=', value: 99 }, 'unknown: '],
    ['at least the upper bound, itself out', { comparator: '>=', value: 99, maxInclusive: false }, 'out: Above 99'],
    ['at most an upper limit alone', { comparator: '<=', value: 10, min: null, max: 10 }, 'in: In range'],
    ['at most an upper limit that is itself out', { comparator: '<=', value: 10, min: null, max: 10, maxInclusive: false }, 'unknown: '],
    ['less than an upper limit that is itself out', { comparator: '<', value: 10, min: null, max: 10, maxInclusive: false }, 'in: In range'],
    ['at least a lower limit that is itself out', { comparator: '>=', value: 60, min: 60, max: null, minInclusive: false }, 'unknown: '],
    ['at least a lower limit alone', { comparator: '>=', value: 60, min: 60, max: null }, 'in: In range'],
  ])('reads %s', (_, facts, expected) => {
    expect(read(facts)).toBe(expected)
  })
})

it('reads a stored result, whose numbers are text', () => {
  const stored: StoredLabResult = { value: '111 mg/dL', value_numeric: null, unit: 'mg/dL', range_min: '70.0', range_max: '99.0', range_unit: 'mg/dL', abnormal_flag: null }
  expect(resultStanding(stored).label).toBe('Above 99')
  expect(resultStanding({ ...stored, value: '<70' }).label).toBe('Below 70')
  // Its range in another unit says nothing about the value.
  expect(resultStanding({ ...stored, value: '5.5', unit: 'mmol/L' }).state).toBe('unknown')
  expect(resultStanding({ ...stored, value: 'Negative', range_min: null, range_max: null }).state).toBe('unknown')
})

it('says how a measurement moved', () => {
  expect([changeFrom(6, 6.4), changeFrom(6.4, 6), changeFrom(6, 6), changeFrom(1, 0.1 + 0.2)]).toEqual(['Down from 6.4', 'Up from 6', 'Same as 6', 'Up from 0.3'])
})

it.each<[string, Partial<StoredLabResult>, string]>([
  ['an inequality in words, as the server does', { value: '< or = 70', value_numeric: '70' }, 'unknown: '],
  ['an inequality in more words', { value: '> or equal to 100', value_numeric: null }, 'out: Above 99'],
  ['thousands', { value: '1,234', value_numeric: null }, 'out: Above 99'],
  ['a decimal comma an import dropped', { value: '5,4', value_numeric: '54' }, 'unknown: '],
  ['a decimal comma on its own', { value: '5,4', value_numeric: null }, 'unknown: '],
])('reads %s', (_, stored, expected) => {
  const { state, label } = resultStanding({ value: null, value_numeric: null, unit: 'mg/dL', range_min: '70', range_max: '99', range_unit: 'mg/dL', abnormal_flag: null, ...stored })
  expect(`${state}: ${label}`).toBe(expected)
})
