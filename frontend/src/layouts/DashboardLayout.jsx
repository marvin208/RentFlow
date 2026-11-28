import { useEffect, useRef, useState } from 'react'
import { Link, NavLink, Outlet, useLocation } from 'react-router-dom'
import useAuth from '../app/useAuth.js'
import { confirmInApp, notifySuccess } from '../components/ui/toastActions.js'

const navigation = {
  administrator: [['Dashboard', '/admin'], ['User Management', '/admin/users'], ['User Privileges', '/admin/permissions'], ['Activity Logs', '/admin/activity'], ['Database Backup & Restore', '/admin/database-backups'], ['System Settings', '/admin/settings'], ['Announcements', '/admin/announcements']],
  landlord: [['Dashboard', '/landlord'], ['Room Management', '/landlord/rooms'], ['Tenant Management', '/landlord/tenants'], ['Payment Report', '/landlord/payment-report'], ['Calendar', '/landlord/calendar'], ['Announcements', '/landlord/announcements'], ['Tenant Concerns', '/landlord/concerns'], ['Records', '/landlord/records'], ['Trash', '/landlord/trash']],
  tenant: [['Dashboard', '/tenant'], ['My Rental', '/tenant/rental'], ['Payments', '/tenant/payments'], ['Payment History', '/tenant/payment-history'], ['Announcements', '/tenant/announcements'], ['Tenant Concerns', '/tenant/concerns']],
}

export default function DashboardLayout({ role }) {
  const { user, logout } = useAuth()
  const [open, setOpen] = useState(false)
  const [collapsed, setCollapsed] = useState(false)
  const [profileOpen, setProfileOpen] = useState(false)
  const profileGroupRef = useRef(null)
  const [profileDetailsOpen, setProfileDetailsOpen] = useState(false)
  const [settingsOpen, setSettingsOpen] = useState(true)
  const [appearance, setAppearance] = useState(() => localStorage.getItem('rentflow-admin-appearance') === 'dark' ? 'dark' : 'light')
  const location = useLocation()
  const admin = role === 'administrator'
  const roleLabel = role === 'landlord' ? (user?.gender === 'Female' ? 'Landlady' : 'Landlord') : admin ? 'Administrator' : 'Tenant'
  const links = navigation[role] || []

  async function signOut() {
    if (!await confirmInApp({ title: 'Log Out', message: 'Are you sure you want to log out?', confirmLabel: 'Log Out' })) return
    const serverSucceeded = await logout()
    if (serverSucceeded) {
      notifySuccess('Logged out successfully.', true)
    }
  }

  useEffect(() => { localStorage.setItem('rentflow-admin-appearance', appearance) }, [appearance])
  useEffect(() => {
    if (!profileOpen) return
    function closeOnEscape(event) {
      if (event.key === 'Escape') {
        setProfileOpen(false)
        setProfileDetailsOpen(false)
        setSettingsOpen(false)
      }
    }
    function closeOnOutsidePointer(event) {
      if (profileGroupRef.current?.contains(event.target)) return
      if (event.target instanceof Element && event.target.closest('.rf-role-sidebar')) return
      setProfileOpen(false)
      setProfileDetailsOpen(false)
    }
    window.addEventListener('keydown', closeOnEscape)
    document.addEventListener('pointerdown', closeOnOutsidePointer)
    return () => {
      window.removeEventListener('keydown', closeOnEscape)
      document.removeEventListener('pointerdown', closeOnOutsidePointer)
    }
  }, [profileOpen])

  const homePath = admin ? '/admin' : `/${role}`
  const initials = (user?.name || roleLabel).trim().split(/\s+/).slice(0, 2).map(part => part[0]).join('')

  return <div data-theme={appearance} className={`rf-role-shell min-h-svh lg:flex ${admin ? 'rf-admin-shell bg-[#f6efe8] text-[#34252a]' : 'bg-[#f6efe8] text-[#34252a]'}`}>
    {open && <button aria-label="Close navigation" className="fixed inset-0 z-40 bg-black/40 lg:hidden" onClick={() => setOpen(false)} />}
    <aside className={`${open ? 'translate-x-0' : '-translate-x-full'} ${collapsed ? 'lg:w-0 lg:-translate-x-full lg:overflow-hidden' : 'lg:w-64 lg:translate-x-0'} rf-role-sidebar fixed inset-y-0 left-0 z-50 w-72 overflow-y-auto bg-burgundy text-white transition-all duration-200 lg:static lg:shrink-0`}>
      <div className="flex min-h-full flex-col px-5 py-5 lg:min-h-svh">
        <div className="mb-7 flex items-center justify-between">
          <Link to={homePath} className="inline-flex items-center gap-3"><img src="/image/rentflow-logo.png" alt="RentFlow" className="h-10 w-10 rounded-lg object-contain" /><span className="font-display text-2xl font-semibold">RentFlow</span></Link>
          <button onClick={() => setOpen(false)} className="rounded-lg px-3 py-2 text-white hover:bg-white/10 lg:hidden" aria-label="Close navigation">Close</button>
        </div>
        <p className="mb-3 px-3 text-[10px] font-bold uppercase tracking-[0.2em] text-white/60">{roleLabel} workspace</p>
        <nav className="flex-1 space-y-1">{links.map(([label, to, reason]) => to
          ? admin
            ? <Link key={to} to={to} onClick={() => setOpen(false)} aria-current={location.pathname.replace(/\/$/, '') === to ? 'page' : undefined} className={`block rounded-xl px-3 py-2.5 text-sm transition ${location.pathname.replace(/\/$/, '') === to ? 'bg-white text-burgundy shadow-sm' : 'text-white/85 hover:bg-white/10 hover:text-white'}`}>{label}</Link>
            : <NavLink key={to} end={to === homePath} to={to} onClick={() => setOpen(false)} className={({ isActive }) => `block rounded-xl px-3 py-2.5 text-sm transition ${isActive ? 'bg-white text-burgundy shadow-sm' : 'text-white/85 hover:bg-white/10 hover:text-white'}`}>{label}</NavLink>
          : <span key={label} aria-disabled="true" title={reason} className="block cursor-not-allowed rounded-xl px-3 py-2.5 text-sm text-white/45">{label} · unavailable</span>)}</nav>
        <div className="mt-5 border-t border-white/15 pt-4"><p className="truncate px-3 text-xs text-white/70">{user?.name}</p></div>
      </div>
    </aside>

    <div className="min-w-0 flex-1">
      <header className="rf-dashboard-header sticky top-0 z-30 flex h-[4.5rem] items-center justify-between border-b border-[#702f4318] bg-white/90 px-4 shadow-[0_2px_12px_rgba(76,31,48,0.04)] backdrop-blur sm:px-7">
        <div className="flex min-w-0 items-center gap-3">
          <button onClick={() => { if (window.matchMedia('(min-width: 1024px)').matches) setCollapsed(value => !value); else setOpen(true) }} className="grid size-10 shrink-0 place-items-center rounded-xl border border-[#702f4330] text-burgundy transition hover:bg-cream" aria-label="Toggle navigation" aria-expanded={window.matchMedia('(min-width: 1024px)').matches ? !collapsed : open}>
            <span className="flex w-5 flex-col gap-1"><span className="h-0.5 w-full bg-current" /><span className="h-0.5 w-full bg-current" /><span className="h-0.5 w-full bg-current" /></span>
          </button>
          <span className="truncate font-semibold text-burgundy">{roleLabel} Dashboard</span>
        </div>

        <div className="flex items-center gap-3">
          <div className="relative" ref={profileGroupRef}>
            <button type="button" onClick={() => { setProfileOpen(value => !value); setProfileDetailsOpen(false) }} aria-expanded={profileOpen} aria-haspopup="menu" className="flex max-w-[min(19rem,52vw)] items-center gap-2 rounded-xl border border-[#702f4318] bg-white px-2.5 py-1.5 text-left transition hover:border-[#702f4360] hover:bg-[#fbf5f1] focus-visible:outline-2 focus-visible:outline-burgundy sm:gap-3 sm:px-3">
              <span className="grid size-9 shrink-0 place-items-center rounded-full bg-[#d8a0a866] text-xs font-bold uppercase text-burgundy">{initials}</span>
              <span className="min-w-0"><span className="block truncate text-sm font-semibold text-burgundy">{user?.name || roleLabel}</span><span className="hidden text-xs text-[#806f72] sm:block">{roleLabel}</span></span>
              <svg aria-hidden="true" viewBox="0 0 20 20" fill="currentColor" className="size-4 shrink-0 text-[#806f72]"><path fillRule="evenodd" d="M5.2 7.4a.75.75 0 0 1 1.06 0L10 11.14l3.74-3.74a.75.75 0 0 1 1.06 1.06l-4.27 4.27a.75.75 0 0 1-1.06 0L5.2 8.46a.75.75 0 0 1 0-1.06Z" clipRule="evenodd" /></svg>
            </button>
            {profileOpen && <>
              <div role="menu" className="rf-profile-menu absolute right-0 z-50 mt-2 w-[min(19rem,calc(100vw-2rem))] overflow-hidden rounded-2xl border border-[#702f4320] bg-white p-2 shadow-xl shadow-[#4c1f3020]">
                <div className="border-b border-[#702f4318] px-3 py-3"><p className="truncate text-sm font-semibold text-burgundy">{user?.name || roleLabel}</p>{(user?.email || user?.username) && <p className="truncate text-xs text-[#806f72]">{user?.email || user?.username}</p>}</div>
                {admin
                  ? <button role="menuitem" type="button" aria-expanded={profileDetailsOpen} onClick={() => setProfileDetailsOpen(value => !value)} className="w-full rounded-lg px-3 py-2.5 text-left text-sm font-medium text-[#4e3b40] hover:bg-cream">My Profile</button>
                  : <Link role="menuitem" to={`/${role}/profile`} onClick={() => setProfileOpen(false)} className="block w-full rounded-lg px-3 py-2.5 text-left text-sm font-medium text-[#4e3b40] hover:bg-cream">My Profile</Link>}
                {admin && profileDetailsOpen && <div className="rf-profile-details mx-2 mb-2 space-y-2 rounded-xl bg-[#f8f1ea] p-3 text-xs text-[#5f4c50]"><p>Name <strong className="block break-words text-burgundy">{user?.name || '—'}</strong></p><p>Username <strong className="block break-words text-burgundy">{user?.username || '—'}</strong></p><p>Email <strong className="block break-words text-burgundy">{user?.email || '—'}</strong></p><p>Account type <strong className="block text-burgundy">Administrator</strong></p></div>}
                <div className="my-1 border-t border-[#702f4318]" />
                <button role="menuitem" type="button" aria-expanded={settingsOpen} onClick={() => setSettingsOpen(value => !value)} className="flex w-full items-center justify-between rounded-lg px-3 py-2 text-left text-xs font-semibold text-[#806f72] hover:bg-cream"><span>Account Settings</span><span aria-hidden="true">{settingsOpen ? '−' : '+'}</span></button>
                {settingsOpen && <div className="rf-appearance-row flex items-center justify-between gap-2 px-3 pb-2"><span className="text-sm font-medium text-[#4e3b40]">Appearance</span><div className="flex rounded-lg bg-cream p-1" role="group" aria-label="Appearance"><button role="menuitemradio" aria-checked={appearance === 'light'} type="button" onClick={() => setAppearance('light')} className={`rounded-md px-2 py-1 text-xs font-semibold transition ${appearance === 'light' ? 'bg-white text-burgundy shadow-sm' : 'text-[#806f72] hover:text-burgundy'}`}>Light</button><button role="menuitemradio" aria-checked={appearance === 'dark'} type="button" onClick={() => setAppearance('dark')} className={`rounded-md px-2 py-1 text-xs font-semibold transition ${appearance === 'dark' ? 'bg-burgundy text-white shadow-sm' : 'text-[#806f72] hover:text-burgundy'}`}>Dark</button></div></div>}
                <div className="my-1 border-t border-[#702f4318]" />
                <button role="menuitem" type="button" onClick={signOut} className="w-full rounded-lg px-3 py-2.5 text-left text-sm font-semibold text-burgundy hover:bg-[#f7e8e7]">Log Out</button>
              </div>
            </>}
          </div>
        </div>
      </header>
      <main className={`mx-auto max-w-7xl px-4 py-5 sm:px-7 lg:px-10 lg:py-7 ${admin ? 'rf-admin-content' : 'rf-role-content'}`}><Outlet /></main>
    </div>
  </div>
}
