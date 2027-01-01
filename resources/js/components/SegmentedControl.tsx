import type { ReactElement } from 'react'

import { cn } from '@/lib/utils'

interface SegmentedControlProps<Value extends string> {
  /** What is being chosen ("Group by"). */
  label: string
  options: readonly { value: Value, label: string }[]
  value: Value
  onChange: (value: Value) => void
}

/** A choice between a few ways to see the same page, all of them on screen. */
export function SegmentedControl<Value extends string>({ label, options, value, onChange }: SegmentedControlProps<Value>): ReactElement {
  return (
    <div role="radiogroup" aria-label={label} className="flex rounded-lg bg-secondary p-0.5 max-sm:w-full">
      {options.map((option) => (
        <button
          key={option.value}
          type="button"
          role="radio"
          aria-checked={value === option.value}
          onClick={() => onChange(option.value)}
          className={cn(
            'h-8 rounded-md px-3 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring max-sm:h-11 max-sm:flex-1',
            value === option.value ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground',
          )}
        >
          {option.label}
        </button>
      ))}
    </div>
  )
}
