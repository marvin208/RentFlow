import { useEffect, useRef } from 'react'
import { createBackgroundRefreshScheduler } from './backgroundRefresh.js'

export default function useBackgroundRefresh(refresh, enabled, interval = 60000) {
  const latest = useRef({ refresh, enabled })
  const scheduler = useRef(null)

  useEffect(() => { latest.current = { refresh, enabled } })

  useEffect(() => {
    scheduler.current = createBackgroundRefreshScheduler({
      refresh: () => latest.current.refresh(),
      enabled: () => latest.current.enabled,
      interval,
    })
    return () => {
      scheduler.current?.dispose()
      scheduler.current = null
    }
  }, [interval])

  useEffect(() => { scheduler.current?.update() }, [enabled])
}
