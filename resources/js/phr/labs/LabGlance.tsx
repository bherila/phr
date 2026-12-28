import type { ReactElement } from 'react'

import { StatusDot } from '@/components/record-list/StatusDot'
import { formatDate } from '@/lib/dateFormat'
import { cn } from '@/lib/utils'
import { changeFrom, type LabStanding } from '@/phr/labs/labStanding'

/** "Above 5.6" with a dot. A result in range, or with no range, says nothing unless asked. */
export function LabStandingLabel({ standing, showInRange = false }: { standing: LabStanding, showInRange?: boolean }): ReactElement | null {
  if (standing.state === 'out') return <StatusDot tone={standing.critical ? 'danger' : 'warning'} label={standing.label} />
  return showInRange && standing.state === 'in' ? <StatusDot tone="success" label={standing.label} /> : null
}

/** "Up from 5.7 on 2025-10-03", or nothing when there is no measurement to compare with. */
export function LabChange({ current, previous, className }: { current: number | null, previous: { value: number, at: string | null } | null, className?: string }): ReactElement | null {
  if (current === null || previous === null) return null
  return (
    <span className={className}>
      {changeFrom(current, previous.value)}
      {previous.at && <span className="whitespace-nowrap"> on {formatDate(previous.at)}</span>}
    </span>
  )
}

function clamp(percent: number): number {
  return Math.min(98, Math.max(2, percent))
}

/** Where the band starts and ends, and where the value falls, in percent of the bar. */
export function rangeBarGeometry(value: number, min: number | null, max: number | null): { from: number, to: number, at: number } | null {
  if (min !== null && max !== null) {
    if (max <= min) return null
    // The range is the middle half, so there is as much room to be out on either side.
    return { from: 25, to: 75, at: clamp(25 + ((value - min) / (max - min)) * 50) }
  }
  if (max !== null && max > 0) return { from: 0, to: 65, at: clamp((value / max) * 65) }
  if (min !== null && min > 0) return { from: 35, to: 100, at: clamp((value / min) * 35) }
  return null
}

/** The stated range as a band with the value on it. It repeats the numbers beside it, so it is hidden from a screen reader. */
export function RangeBar({ value, min, max, out, className }: { value: number | null, min: number | null, max: number | null, out: boolean, className?: string }): ReactElement | null {
  const geometry = value === null ? null : rangeBarGeometry(value, min, max)
  if (geometry === null) return null
  return (
    <span aria-hidden="true" data-range-bar="" className={cn('relative block h-1.5 rounded-full bg-muted', className)}>
      <span className="absolute inset-y-0 rounded-full bg-success/40" style={{ left: `${geometry.from}%`, width: `${geometry.to - geometry.from}%` }} />
      <span className={cn('absolute top-1/2 size-3 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-card', out ? 'bg-warning' : 'bg-foreground')} style={{ left: `${geometry.at}%` }} />
    </span>
  )
}

/** When a point was measured, as local time. A date alone is the start of its day here too, not of the day in UTC. */
function localTime(at: string | null): number {
  const text = (at ?? '').replace(' ', 'T')
  return new Date(/^\d{4}-\d{2}-\d{2}$/.test(text) ? `${text}T00:00:00` : text).getTime()
}

const WIDTH = 160
const HEIGHT = 40
const INSET = 5

/** The last few measurements as a line. It links to nothing itself: what it sits in opens the full chart. */
export function Sparkline({ points, min = null, max = null, className }: { points: { at: string | null, value: number | null }[], min?: number | null, max?: number | null, className?: string }): ReactElement | null {
  const drawn = points
    .map((point) => ({ time: localTime(point.at), value: point.value }))
    .filter((point): point is { time: number, value: number } => Number.isFinite(point.time) && point.value !== null)
  if (drawn.length < 2) return null
  const values = drawn.map((point) => point.value)
  const [low, high] = [Math.min(...values), Math.max(...values)]
  const pad = (high - low || Math.abs(high) || 1) * 0.1
  const [bottom, top] = [low - pad, high + pad]
  const [start, end] = [drawn[0]!.time, drawn.at(-1)!.time]
  const x = (time: number): number => INSET + (end === start ? 1 : (time - start) / (end - start)) * (WIDTH - INSET * 2)
  const y = (value: number): number => INSET + (1 - (Math.min(top, Math.max(bottom, value)) - bottom) / (top - bottom)) * (HEIGHT - INSET * 2)
  const last = drawn.at(-1)!
  const [bandTop, bandBottom] = [max === null ? INSET : y(max), min === null ? HEIGHT - INSET : y(min)]

  return (
    <svg aria-hidden="true" data-sparkline="" viewBox={`0 0 ${WIDTH} ${HEIGHT}`} className={cn('h-10 w-full max-w-40', className)}>
      {(min !== null || max !== null) && bandBottom - bandTop > 1 && <rect x={0} y={bandTop} width={WIDTH} height={bandBottom - bandTop} rx={2} className="fill-success/15" />}
      <polyline points={drawn.map((point) => `${x(point.time)},${y(point.value)}`).join(' ')} fill="none" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" className="stroke-primary" />
      <circle cx={x(last.time)} cy={y(last.value)} r={4} strokeWidth={2} className="fill-primary stroke-card" />
    </svg>
  )
}
