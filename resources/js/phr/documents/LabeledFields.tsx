import type { ReactNode } from 'react'

import { Input } from '@/components/ui/input'

interface LabeledInputProps {
  label: string
  value: string
  type?: string
  onChange: (value: string) => void
}

export function LabeledInput({ label, value, type = 'text', onChange }: LabeledInputProps) {
  return (
    <label className="grid min-w-0 gap-1 text-sm font-medium text-foreground">
      {label}
      <Input type={type} value={value} onChange={(event) => onChange(event.target.value)} />
    </label>
  )
}

interface LabeledSelectProps {
  label: string
  value: string
  children: ReactNode
  onChange: (value: string) => void
}

export function LabeledSelect({ label, value, children, onChange }: LabeledSelectProps) {
  return (
    <label className="grid min-w-0 gap-1 text-sm font-medium text-foreground">
      {label}
      <select
        className="h-9 w-full min-w-0 rounded-md border border-input bg-background px-3 text-sm text-foreground"
        value={value}
        onChange={(event) => onChange(event.target.value)}
      >
        {children}
      </select>
    </label>
  )
}
