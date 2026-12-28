import { useCallback, useEffect, useState } from 'react'
import type { ZodType } from 'zod'

import { fetchWrapper } from '@/fetchWrapper'

/** One part of the Summary page, loaded on its own so a slow or failed one never hides the others. */
export type Section<T> = { state: 'loading' } | { state: 'failed', retry: () => void } | { state: 'ready', data: T }

export function useSection<T>(url: string, schema: ZodType<T>): Section<T> {
  const [loaded, setLoaded] = useState<{ url: string, result: { data: T } | null } | null>(null)

  const load = useCallback(async (): Promise<void> => {
    let result: { data: T } | null = null
    try {
      result = { data: schema.parse(await fetchWrapper.get(url)) }
    } catch {
      // The section says that it could not be loaded: an empty list would read as "none recorded".
    }
    setLoaded({ url, result })
  }, [url, schema])

  useEffect(() => { void load() }, [load])

  if (loaded === null || loaded.url !== url) return { state: 'loading' }
  if (loaded.result === null) return { state: 'failed', retry: () => { setLoaded(null); void load() } }
  return { state: 'ready', data: loaded.result.data }
}
