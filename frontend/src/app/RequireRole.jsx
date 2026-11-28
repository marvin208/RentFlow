import { Navigate, Outlet, useLocation } from 'react-router-dom'
import { useState } from 'react'
import useAuth from './useAuth.js'

export default function RequireRole({ role }) {
  const { user, loading, authError, refresh } = useAuth()
  const [retrying, setRetrying] = useState(false)
  const location = useLocation()
  const dashboardFor = (account) => account?.role === 'administrator' ? '/admin' : account?.role === 'landlord' ? '/landlord' : account?.role === 'tenant' ? '/tenant' : '/login'
  if (loading) return <div className="grid min-h-svh place-items-center text-sm text-burgundy">Loading your RentFlow account…</div>
  if (!user && authError) return <main className="grid min-h-svh place-items-center p-6"><section role="alert" className="max-w-md rounded-2xl bg-white p-6 text-center shadow"><p className="text-sm text-red-800">{authError}</p><button type="button" disabled={retrying} className="mt-4 rounded-lg bg-burgundy px-4 py-2 text-white disabled:opacity-60" onClick={async () => { setRetrying(true); await refresh(); setRetrying(false) }}>{retrying ? 'Checking…' : 'Try again'}</button></section></main>
  if (!user) return <Navigate to="/login" replace />
  if (user.must_change_password && location.pathname !== '/change-password') return <Navigate to="/change-password" replace />
  if (user.role !== role) return <Navigate to={dashboardFor(user)} replace />
  return <Outlet />
}
