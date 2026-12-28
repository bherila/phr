import { type ReactElement, useState } from 'react'

import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { cn } from '@/lib/utils'

import type { Goal } from './goals'
import { ReadingForm, type SavedReading } from './ReadingForm'

interface AddReadingDialogProps {
  patientId: number
  /** The goals a reading can be logged for, at least one. */
  goals: Goal[]
  onSaved: (saved: SavedReading) => void
  onClose: () => void
}

/** A phone's own screen for logging a reading: what was measured, its number, and Save. */
export function AddReadingDialog({ patientId, goals, onSaved, onClose }: AddReadingDialogProps): ReactElement | null {
  const [goalId, setGoalId] = useState(goals[0]?.id)
  const goal = goals.find((candidate) => candidate.id === goalId) ?? goals[0]
  if (goal === undefined) return null
  return (
    <Dialog open onOpenChange={(open) => { if (!open) onClose() }}>
      <DialogContent className="max-sm:h-dvh max-sm:max-h-none max-sm:max-w-none max-sm:content-start max-sm:overflow-y-auto max-sm:rounded-none max-sm:border-0">
        <DialogHeader className="text-left">
          <DialogTitle>Add reading</DialogTitle>
          <DialogDescription>It is saved with your vitals and counts toward the goal.</DialogDescription>
        </DialogHeader>
        {goals.length > 1 && (
          <div role="group" aria-label="What did you measure?" className="grid grid-cols-2 gap-2">
            {goals.map((candidate) => (
              <Button
                key={candidate.id}
                type="button"
                variant="outline"
                aria-pressed={candidate.id === goal.id}
                className={cn('h-auto min-h-13 whitespace-normal text-base', candidate.id === goal.id && 'border-primary bg-accent text-accent-foreground dark:border-primary')}
                onClick={() => setGoalId(candidate.id)}
              >
                {candidate.name}
              </Button>
            ))}
          </div>
        )}
        <ReadingForm key={goal.id} patientId={patientId} goal={goal} onSaved={onSaved} large />
      </DialogContent>
    </Dialog>
  )
}
