import { useCallback, useEffect, useRef, useState } from 'react'
import { api } from '../services/api.js'
import { abortAfterUnmount, replaceDataIfChanged } from './backgroundRefresh.js'

export default function useApiResource(path) {
  const [data, setDataState] = useState(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const dataRef = useRef(null)
  const inFlightRef = useRef(null)
  const controllerRef = useRef(null)
  const mountedRef = useRef(false)

  const setData = useCallback((next) => {
    const value = typeof next === 'function' ? next(dataRef.current) : next
    dataRef.current = value
    setDataState(value)
  }, [])

  const reload = useCallback(async () => {
    if (inFlightRef.current?.path === path) return inFlightRef.current.promise
    controllerRef.current?.abort()
    const showLoading = dataRef.current === null
    if (showLoading) setLoading(true)
    const controller = new AbortController()
    controllerRef.current = controller
    const request = (async () => {
      try {
        const result = await api(path, { signal: controller.signal })
        if (!controller.signal.aborted) {
          replaceDataIfChanged(dataRef.current, result, setData)
          setError('')
        }
        return result
      } catch (failure) {
        if (!controller.signal.aborted) setError(failure.message)
        return null
      } finally {
        if (inFlightRef.current?.promise === request) inFlightRef.current = null
        if (controllerRef.current === controller) controllerRef.current = null
        if (showLoading) setLoading(false)
      }
    })()
    inFlightRef.current = { path, promise: request }
    return request
  }, [path, setData])

  const refreshSilently = useCallback(async () => {
    if (inFlightRef.current) return false
    const controller = new AbortController()
    controllerRef.current = controller
    const request = (async () => {
      try {
        const result = await api(path, { background: true, signal: controller.signal })
        if (controller.signal.aborted) return false
        replaceDataIfChanged(dataRef.current, result, setData)
        return true
      } catch (failure) {
        if (controller.signal.aborted) return false
        if (failure.status === 401) throw failure
        return false
      } finally {
        if (inFlightRef.current?.promise === request) inFlightRef.current = null
        if (controllerRef.current === controller) controllerRef.current = null
      }
    })()
    inFlightRef.current = { path, promise: request }
    return request
  }, [path, setData])

  useEffect(() => {
    mountedRef.current = true
    void reload()
    return () => {
      mountedRef.current = false
      const requestController = controllerRef.current
      abortAfterUnmount(requestController, () => !mountedRef.current || (requestController && controllerRef.current !== requestController))
    }
  }, [reload])

  useEffect(() => {
    function clearAuthenticatedData() { dataRef.current = null; setDataState(null); setError(''); setLoading(false) }
    window.addEventListener('rentflow:clear-authenticated-data', clearAuthenticatedData)
    return () => window.removeEventListener('rentflow:clear-authenticated-data', clearAuthenticatedData)
  }, [])

  return { data, setData, loading, error, reload, refreshSilently }
}
