import { type ReactElement, useState } from 'react'

import { Button } from '@/components/ui/button'
import { errorMessage } from '@/phr/shared'

import { type Goal, savedText, undoReading } from './goals'
import type { SavedReading } from './ReadingForm'

interface SavedNoticeProps {
  patientId: number
  saved: SavedReading
  /** The goal as it stands with the reading in it. */
  goal: Goal | undefined
  onUndone: () => void
  onDone: () => void
}

/** What was just saved and what it means for its goal, with a way to take it back. */
export function SavedNotice({ patientId, saved, goal, onUndone, onDone }: SavedNoticeProps): ReactElement {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function undo(): Promise<void> {
    setBusy(true)
    setError(null)
    try {
      await undoReading(patientId, saved.vitalId)
      onUndone()
    } catch (caught) {
      setError(errorMessage(caught))
      setBusy(false)
    }
  }

  return (
    <div role="status" className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border bg-card px-4 py-3 text-sm">
      <div className="min-w-0 flex-[1_1_200px]">
        <p className="font-semibold text-foreground">{saved.text} saved</p>
        {/* The goal goes by its newest reading, which one for an earlier day is not. */}
        {goal && <p className="text-muted-foreground">{goal.progress.latest?.id === saved.vitalId ? savedText(goal) : goal.readings.some((reading) => reading.id === saved.vitalId) && 'Your goal goes by a newer reading.'}</p>}
        {error && <p role="alert" className="text-destructive">{error}</p>}
      </div>
      <div className="flex gap-2">
        <Button type="button" size="sm" variant="outline" className="max-sm:h-11" disabled={busy} onClick={() => void undo()}>{busy ? 'Undoing…' : 'Undo'}</Button>
        <Button type="button" size="sm" variant="ghost" className="max-sm:h-11" disabled={busy} onClick={onDone}>Done</Button>
      </div>
    </div>
  )
}
