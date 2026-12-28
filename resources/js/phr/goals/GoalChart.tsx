import { type PointerEvent, type ReactElement, useEffect, useRef, useState } from 'react'

import { formatDate, formatDateTime } from '@/lib/dateFormat'
import { cn } from '@/lib/utils'

import { type GoalAim, type GoalReading, meetsTarget, numberText, readingText, targetText } from './goals'

/** Room at the right for the target's label and the last value. */
const RIGHT = 92
const LEFT = 12
const TOP = 14
const BOTTOM = 24
/** Closer than this, two labels would touch. */
const LABEL_GAP = 16

function time(at: string): number {
  return new Date(at.replace(' ', 'T')).getTime()
}

/** The width it is drawn at, so text and dots keep their size on every screen. */
function useWidth(): { ref: React.RefObject<HTMLDivElement | null>, width: number } {
  const ref = useRef<HTMLDivElement>(null)
  const [width, setWidth] = useState(440)
  useEffect(() => {
    const element = ref.current
    if (!element || typeof ResizeObserver === 'undefined') return undefined
    const observer = new ResizeObserver(([entry]) => {
      const next = Math.round(entry?.contentRect.width ?? 0)
      if (next > 0) setWidth(next)
    })
    observer.observe(element)
    return () => observer.disconnect()
  }, [])
  return { ref, width }
}

interface GoalChartProps {
  goal: GoalAim & { name: string }
  readings: GoalReading[]
  height?: number
  /** The day the goal was set, marked on the chart where its readings go further back. */
  setOn?: string | undefined
  /** Read a point's value and date by pointing at it. */
  interactive?: boolean
  className?: string
}

interface Point {
  reading: GoalReading
  x: number
  lines: { value: number, y: number }[]
}

/**
 * A goal's readings against its target: the target as a dashed line, with the side that meets it
 * shaded. Every number in it is also written beside it or on the goal's page.
 */
export function GoalChart({ goal, readings, height = 132, setOn, interactive = false, className }: GoalChartProps): ReactElement {
  const { ref, width } = useWidth()
  const [active, setActive] = useState<number | null>(null)
  const drawn = readings.filter((reading): reading is GoalReading & { value: number } => reading.value !== null && Number.isFinite(time(reading.at)))
  const targets = [
    ...(goal.target_low === null ? [] : [{ value: goal.target_low, label: goal.measure === 'weight' ? numberText(goal.target_low) : `Over ${numberText(goal.target_low)}` }]),
    ...(goal.target_high === null ? [] : [{ value: goal.target_high, label: goal.measure === 'weight' ? numberText(goal.target_high) : `Under ${numberText(goal.target_high)}` }]),
    ...(goal.target_secondary === null ? [] : [{ value: goal.target_secondary, label: `Under ${numberText(goal.target_secondary)}` }]),
  ].map((target) => (goal.direction === 'between' ? { ...target, label: numberText(target.value) } : target))

  const values = [...drawn.flatMap((reading) => [reading.value, ...(reading.secondary === null ? [] : [reading.secondary])]), ...targets.map((target) => target.value)]
  const [min, max] = values.length === 0 ? [0, 1] : [Math.min(...values), Math.max(...values)]
  const pad = (max - min || Math.abs(max) || 1) * 0.2
  // More room on the side that is shaded, so it reads as a zone and not a line.
  const single = targets.length === 1
  const low = min - pad * (single && goal.direction === 'under' ? 1.8 : 1)
  const high = max + pad * (single && goal.direction === 'over' ? 1.8 : 1)
  const start = drawn.length === 0 ? 0 : time(drawn[0]!.at)
  const end = drawn.length === 0 ? 0 : time(drawn.at(-1)!.at)
  const plotRight = Math.max(LEFT + 40, width - RIGHT)
  const plotBottom = height - BOTTOM
  const x = (at: number): number => (end === start ? (LEFT + plotRight) / 2 : LEFT + ((at - start) / (end - start)) * (plotRight - LEFT))
  const y = (value: number): number => plotBottom - ((value - low) / (high - low)) * (plotBottom - TOP)

  const points: Point[] = drawn.map((reading) => ({
    reading,
    x: x(time(reading.at)),
    lines: [reading.value, ...(reading.secondary === null ? [] : [reading.secondary])].map((value) => ({ value, y: y(value) })),
  }))
  const last = points.at(-1)
  const marked = setOn === undefined || end === start ? null : time(`${setOn}T00:00:00`)
  const mark = marked !== null && marked >= start && marked <= end ? x(marked) : null
  const shown = active === null ? undefined : points[active]

  const zone = ((): { from: number, to: number } | null => {
    if (goal.direction === 'between' && targets.length === 2) return { from: y(targets[1]!.value), to: y(targets[0]!.value) }
    if (!single) return null
    return goal.direction === 'over' ? { from: TOP - 6, to: y(targets[0]!.value) } : { from: y(targets[0]!.value), to: plotBottom }
  })()

  function point(event: PointerEvent<SVGSVGElement>): void {
    const box = event.currentTarget.getBoundingClientRect()
    const at = event.clientX - box.left
    let nearest = 0
    points.forEach((candidate, index) => {
      if (Math.abs(candidate.x - at) < Math.abs(points[nearest]!.x - at)) nearest = index
    })
    setActive(points.length === 0 ? null : nearest)
  }

  const described = [
    drawn.length === 0 ? `${goal.name}: no readings yet.` : `${goal.name}: ${readingText(goal, drawn[0]!)} on ${formatDate(drawn[0]!.at)}${drawn.length > 1 ? `, now ${readingText(goal, drawn.at(-1)!)} on ${formatDate(drawn.at(-1)!.at)}` : ''}.`,
    targets.length > 0 ? `The target is ${targetText(goal)}.` : '',
  ].filter(Boolean).join(' ')

  return (
    <div ref={ref} className={cn('relative min-w-0', className)}>
      <svg
        role="img"
        aria-label={described}
        width={width}
        height={height}
        viewBox={`0 0 ${width} ${height}`}
        className="block max-w-full"
        {...(interactive ? { onPointerMove: point, onPointerDown: point, onPointerLeave: () => setActive(null) } : {})}
      >
        {zone && <rect x={0} y={zone.from} width={width} height={Math.max(0, zone.to - zone.from)} className="fill-success/15" />}
        {targets.map((target) => {
          const at = y(target.value)
          // Beside the last value it goes on the other side of the line.
          const crowded = last?.lines.some((line) => line.y <= at && at - line.y < LABEL_GAP + 6) ?? false
          return (
            <g key={target.label}>
              <line x1={0} x2={width} y1={at} y2={at} strokeWidth={1.5} strokeDasharray="5 4" className="stroke-success" />
              <text x={width - 6} y={crowded ? at + 15 : at - 6} textAnchor="end" fontSize={12} fontWeight={600} className="fill-foreground">{target.label}</text>
            </g>
          )
        })}
        {mark !== null && (
          <g>
            <line x1={mark} x2={mark} y1={TOP - 4} y2={plotBottom} strokeWidth={1} className="stroke-muted-foreground/60" />
            <text x={mark > plotRight - 60 ? mark - 6 : mark + 6} y={TOP + 6} textAnchor={mark > plotRight - 60 ? 'end' : 'start'} fontSize={12} className="fill-muted-foreground">Goal set</text>
          </g>
        )}
        {shown && <line x1={shown.x} x2={shown.x} y1={TOP - 4} y2={plotBottom} strokeWidth={1} className="stroke-muted-foreground" />}
        {(last?.lines ?? []).map((_, index) => (
          <g key={index}>
            <polyline
              points={points.filter((candidate) => candidate.reading.comparator === null && candidate.lines[index]).map((candidate) => `${candidate.x.toFixed(1)},${candidate.lines[index]!.y.toFixed(1)}`).join(' ')}
              fill="none"
              strokeWidth={2}
              strokeLinecap="round"
              strokeLinejoin="round"
              className="stroke-primary"
            />
            {points.map((candidate, at) => {
              const line = candidate.lines[index]
              const isLast = at === points.length - 1
              if (!line || (!isLast && !interactive && points.length > 8 && candidate.reading.comparator === null)) return null
              return (
                <circle
                  key={`${candidate.reading.type}-${candidate.reading.id}`}
                  cx={candidate.x}
                  cy={line.y}
                  r={isLast || shown === candidate ? 5 : 4}
                  strokeWidth={2}
                  // A limit is an open circle: it is not a measurement.
                  className={candidate.reading.comparator === null ? 'fill-primary stroke-card' : 'fill-card stroke-primary'}
                />
              )
            })}
          </g>
        ))}
        {last && last.lines.map((line, index) => (
          <text key={index} x={last.x + 10} y={line.y + 5} fontSize={13} fontWeight={700} className="fill-foreground">{index === 0 ? last.reading.comparator : ''}{numberText(line.value)}</text>
        ))}
        {drawn.length > 1 && <text x={LEFT - 6} y={height - 6} fontSize={12} className="fill-muted-foreground">{formatDate(drawn[0]!.at)}</text>}
        {last && <text x={last.x} y={height - 6} textAnchor={drawn.length > 1 && width < 300 ? 'start' : 'middle'} fontSize={12} className="fill-muted-foreground">{formatDate(last.reading.at)}</text>}
      </svg>
      {shown && (
        <div
          className="pointer-events-none absolute top-0 z-10 rounded-md border border-border bg-popover px-3 py-2 text-xs text-popover-foreground shadow-md"
          style={shown.x > width / 2 ? { right: width - shown.x + 10 } : { left: shown.x + 10 }}
        >
          <p className="text-sm font-semibold">{readingText(goal, shown.reading)}</p>
          <p className="text-muted-foreground">{shown.reading.date_only ? formatDate(shown.reading.at) : formatDateTime(shown.reading.at)}</p>
          {meetsTarget(goal, shown.reading) === true && <p className="text-muted-foreground">On target</p>}
        </div>
      )}
    </div>
  )
}
