import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { useLocation, useNavigate } from 'react-router-dom'
import AuthContext from './AuthContext.js'
import { api, refreshCsrf, ApiError } from '../services/api.js'
import { notifyNeutral } from '../components/ui/toastActions.js'

const publicAuthPaths = new Set([
  '/login',
  '/forgot-password',
  '/reset-password',
  '/register',
  '/register/landlord',
  '/register/tenant',
  '/reactivate-account',
  '/request-reactivation',
])
const sessionEndedMessage = 'Your session ended or you signed in somewhere else. Please log in again.'

export function AuthProvider({ children }) {
  const [user, setUserState] = useState(null)
  const [loading, setLoading] = useState(true)
  const [authError, setAuthError] = useState('')
  const userRef = useRef(null)
  const refreshPromise = useRef(null)
  const navigate = useNavigate()
  const location = useLocation()

  const setUser = useCallback((nextUser) => {
    const resolvedUser = typeof nextUser === 'function' ? nextUser(userRef.current) : nextUser
    userRef.current = resolvedUser
    setUserState(resolvedUser)
  }, [])

  const refresh = useCallback(() => {
    if (refreshPromise.current) return refreshPromise.current
    refreshPromise.current = (async () => {
      try {
        const result = await api('/auth/me')
        setUser(result.user)
        setAuthError('')
        return result.user
      } catch (failure) {
        if (failure instanceof ApiError && failure.status === 401) setUser(null)
        else setAuthError(failure.message || 'Your account could not be checked. Please try again.')
        return null
      } finally {
        setLoading(false)
        refreshPromise.current = null
      }
    })()
    return refreshPromise.current
  }, [setUser])

  useEffect(() => { queueMicrotask(() => { void refresh() }) }, [refresh])

  useEffect(() => {
    function handleUnauthorized() {
      if (!userRef.current || publicAuthPaths.has(location.pathname)) return
      setUser(null)
      window.dispatchEvent(new Event('rentflow:clear-authenticated-data'))
      notifyNeutral(sessionEndedMessage)
      navigate('/login', { replace: true })
    }
    window.addEventListener('rentflow:unauthorized', handleUnauthorized)
    return () => window.removeEventListener('rentflow:unauthorized', handleUnauthorized)
  }, [location.pathname, navigate, setUser])

  const logout = useCallback(async () => {
    let serverSucceeded = false
    try {
      await refreshCsrf()
      await api('/auth/logout', { method: 'POST' })
      serverSucceeded = true
    } catch {
      notifyNeutral('You have been logged out on this device.')
    } finally {
      setUser(null)
      window.dispatchEvent(new Event('rentflow:clear-authenticated-data'))
      navigate('/login', { replace: true })
    }
    return serverSucceeded
  }, [navigate, setUser])

  const value = useMemo(() => ({ user, setUser, loading, authError, refresh, logout }), [user, setUser, loading, authError, refresh, logout])
  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>
}
