import '@testing-library/jest-dom'

import { render } from '@testing-library/react'

import { RangeBar, rangeBarGeometry, Sparkline } from '@/phr/labs/LabGlance'

it('places a value on its range, and keeps one far outside on the bar', () => {
  expect(rangeBarGeometry(85, 70, 100)).toEqual({ from: 25, to: 75, at: 50 })
  expect(rangeBarGeometry(70, 70, 100)?.at).toBe(25)
  expect(rangeBarGeometry(900, 70, 100)?.at).toBe(98)
  expect(rangeBarGeometry(100, null, 200)).toEqual({ from: 0, to: 65, at: 32.5 })
  expect(rangeBarGeometry(60, 60, null)).toEqual({ from: 35, to: 100, at: 35 })
  expect([rangeBarGeometry(1, null, null), rangeBarGeometry(1, 5, 5), rangeBarGeometry(1, null, 0)]).toEqual([null, null, null])
})

it('draws only what can be drawn', () => {
  const { container, rerender } = render(<RangeBar value={null} min={1} max={2} out={false} />)
  expect(container).toBeEmptyDOMElement()
  rerender(<Sparkline points={[{ at: '2026-01-01', value: 1 }, { at: null, value: 2 }, { at: '2026-02-01', value: null }]} />)
  expect(container).toBeEmptyDOMElement()
  rerender(<Sparkline points={[{ at: '2026-01-01 08:00:00', value: 5 }, { at: '2026-03-01 08:00:00', value: 5 }]} max={6} />)
  expect(container.querySelector('polyline')?.getAttribute('points')).not.toMatch(/NaN|Infinity/)
  expect(container.querySelector('svg')).toHaveAttribute('aria-hidden', 'true')
})

it('places a date without a time in the same clock as one with a time', () => {
  const { container } = render(<Sparkline points={[{ at: '2026-01-01 22:00:00', value: 1 }, { at: '2026-01-01 23:00:00', value: 2 }, { at: '2026-01-02', value: 3 }]} />)
  const across = container.querySelector('polyline')!.getAttribute('points')!.split(' ').map((point) => Number(point.split(',')[0]))
  expect(across).toEqual([5, 80, 155])
})
