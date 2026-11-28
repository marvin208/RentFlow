import useApiResource from '../hooks/useApiResource.js'
import Panel from '../components/ui/Panel.jsx'
import { formatDate, formatPeso } from '../utils/formatters.js'
import Button from '../components/ui/Button.jsx'
import { api } from '../services/api.js'
import { useEffect, useState } from 'react'
import useAuth from '../app/useAuth.js'
import { Link } from 'react-router-dom'
import useBackgroundRefresh from '../hooks/useBackgroundRefresh.js'

function MetricGrid({ metrics }) {
  return <div className="rf-role-stats grid gap-4 sm:grid-cols-2">{metrics.map(([label, value], index) => <div key={label} className={`rf-role-stat rf-role-stat-${index + 1} flex min-h-40 flex-col justify-between rounded-2xl border border-[#702f4318] p-5 shadow-[0_8px_22px_rgba(76,31,48,0.05)] transition duration-200 hover:-translate-y-0.5 hover:shadow-[0_14px_28px_rgba(76,31,48,0.10)] sm:p-6`}><p className="text-sm font-semibold text-[#6e535a]">{label}</p><p className="font-display text-5xl leading-none text-burgundy">{value ?? 0}</p></div>)}</div>
}

function SystemAnnouncementsPanel({ announcements, loading = false, error = '' }) {
  if (loading) return <Panel title="System announcements">Loading announcements…</Panel>
  if (error) return <Panel title="System announcements"><p role="alert" className="text-sm text-red-700">{error}</p></Panel>
  if (!announcements?.length) return null
  return <Panel title="System announcements" subtitle="Updates from RentFlow administrators."><div className="space-y-3">{announcements.map(announcement => <article key={announcement.id} className="rounded-xl border border-[#702f4318] bg-white p-4"><div className="flex flex-wrap items-start justify-between gap-2"><h2 className="font-semibold text-burgundy">{announcement.title}</h2><time className="text-xs text-[#806f72]">{formatDate(announcement.published_at)}</time></div><p className="mt-2 whitespace-pre-wrap break-words text-sm leading-6 text-[#4e3b40]">{announcement.message}</p></article>)}</div></Panel>
}

export function AdministratorDashboard() {
  const { data, loading, error } = useApiResource('/admin/dashboard')
  const cards = [['Landlords', data?.metrics?.landlords], ['Tenants', data?.metrics?.tenants], ['Active Landlords', data?.metrics?.active_landlords], ['Inactive Landlords', data?.metrics?.inactive_landlords]]
  const distribution = [{ label: 'Tenants', value: Number(data?.distribution?.tenants || 0), color: '#702f43' }, { label: 'Active Landlords', value: Number(data?.distribution?.active_landlords || 0), color: '#d8a0a8' }, { label: 'Inactive Landlords', value: Number(data?.distribution?.inactive_landlords || 0), color: '#f5ebdd' }]
  const total = distribution.reduce((sum, item) => sum + item.value, 0)
  let angle = 0
  const pie = distribution.map(item => { const start = angle; angle += total ? item.value / total * 360 : 0; return `${item.color} ${start}deg ${angle}deg` }).join(', ')
  return <div className="rf-admin-overview space-y-6 sm:space-y-7"><div className="flex flex-wrap items-end justify-between gap-3"><div><p className="text-xs font-bold uppercase tracking-[0.2em] text-[#9a5e70]">System overview</p><h1 className="mt-2 font-display text-3xl text-burgundy sm:text-4xl">Administrator dashboard</h1><p className="mt-2 text-sm text-[#806f72]">A clear view of the RentFlow community.</p></div><span className="rounded-full border border-[#702f4318] bg-white/75 px-3 py-1.5 text-xs font-medium text-[#806f72]">Live account overview</span></div>
    {error && <Panel><p className="text-sm text-red-700">{error}</p></Panel>}{loading ? <p className="text-sm text-[#806f72]">Loading account metrics…</p> : <section className="grid items-stretch gap-5 lg:grid-cols-12 lg:gap-6" aria-label="Account overview and distribution">
      <div className="grid auto-rows-fr grid-cols-1 gap-4 sm:grid-cols-2 lg:col-span-7">{cards.map(([label, value], index) => <div key={label} className={`rf-admin-stat rf-admin-stat-${index + 1} relative flex min-h-36 flex-col justify-between overflow-hidden rounded-2xl border p-5 shadow-[0_8px_22px_rgba(76,31,48,0.05)] transition duration-200 hover:-translate-y-0.5 hover:shadow-[0_14px_28px_rgba(76,31,48,0.10)] sm:min-h-40 sm:p-6`}><span className="absolute right-5 top-5 size-2 rounded-full bg-[#d8a0a8]" /><span className="text-sm font-semibold text-[#6e535a]">{label}</span><span className="font-display text-5xl leading-none text-burgundy sm:text-[3.5rem]">{value ?? 0}</span><span className="text-xs text-[#806f72]">Registered accounts</span></div>)}</div>
      <Panel title="Account Distribution" className="rf-admin-chart lg:col-span-5"><div className="flex h-full flex-col justify-center gap-6 sm:flex-row sm:items-center lg:flex-col xl:flex-row">{total === 0 ? <div className="grid min-h-56 flex-1 place-items-center rounded-xl bg-cream/60 text-center text-sm text-[#806f72]">No tenant or landlord accounts to display.</div> : <div role="img" aria-label={distribution.map(item => `${item.label}: ${item.value}`).join(', ')} className="mx-auto aspect-square w-48 shrink-0 rounded-full border-[5px] border-white shadow-[0_8px_22px_rgba(76,31,48,0.12)]" style={{ background: `conic-gradient(${pie})` }} />}<ul className="w-full space-y-3">{distribution.map(item => <li key={item.label} className="flex items-center justify-between gap-4 rounded-xl border border-[#702f4310] bg-white/70 px-3 py-2.5 text-sm"><span className="flex items-center gap-2 text-[#4e3b40]"><span className="size-3 shrink-0 rounded-full border border-[#702f4330]" style={{ backgroundColor: item.color }} />{item.label}</span><strong className="text-burgundy">{item.value}{total > 0 ? ` · ${Math.round(item.value / total * 100)}%` : ''}</strong></li>)}</ul></div></Panel>
    </section>}
  </div>
}

export function AdminInactivityTestMode() {
  const [landlordSearch, setLandlordSearch] = useState('')
  const landlords = useApiResource(`/admin/landlords?per_page=100${landlordSearch.trim() ? `&q=${encodeURIComponent(landlordSearch.trim())}` : ''}`)
  const [selectedLandlordId, setSelectedLandlordId] = useState('')
  const [draftDate, setDraftDate] = useState('')
  const [testDate, setTestDate] = useState('')
  const [actualDate, setActualDate] = useState('')
  const [stage, setStage] = useState('')
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const rows = landlords.data?.data || []
  const landlordId = selectedLandlordId || String(rows[0]?.id || '')
  useEffect(() => {
    api('/admin/landlord-inactivity/simulate').then(value => {
      setActualDate(value.actual_date)
      setDraftDate(value.actual_date)
      setTestDate(value.actual_date)
    }).catch(failure => setError(failure.message))
  }, [])
  async function run() {
    setError(''); setBusy(true)
    try {
      const params = new URLSearchParams({ landlord_id: landlordId })
      if (stage) params.set('stage', stage)
      else params.set('test_date', testDate)
      const value = await api(`/admin/landlord-inactivity/simulate?${params}`)
      setActualDate(value.actual_date); setResult(value)
    } catch (failure) { setError(failure.message) } finally { setBusy(false) }
  }
  function reset() { setError(''); setResult(null); setDraftDate(actualDate); setTestDate(actualDate); setStage('') }
  const current = rows.find(row => String(row.id) === landlordId)
  return <Panel id="inactivity-test-mode" className="rf-admin-test-mode" title="TEST MODE – ACCOUNT INACTIVITY SIMULATION" subtitle="Test a date safely. This does not change account records or the system date.">
    {error && <p role="alert" className="mb-3 text-sm text-red-700">{error}</p>}
    {landlords.error && <p role="alert" className="mb-3 text-sm text-red-700">{landlords.error}</p>}
    {!landlords.loading && !landlords.error && rows.length === 0 && <p className="mb-3 rounded-xl bg-cream/60 p-3 text-sm text-[#806f72]">No landlord accounts are available to simulate.</p>}
    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
      <p className="text-sm">Current actual system date<strong className="mt-1 block text-burgundy">{actualDate ? formatDate(actualDate) : 'Loading…'}</strong></p>
      <label className="text-sm text-[#806f72]">Find an account<input value={landlordSearch} onChange={event => { setLandlordSearch(event.target.value); setSelectedLandlordId(''); setResult(null) }} placeholder="Search by name, username, or email" className="mt-1 block w-full rounded-lg border border-[#702f4330] bg-white px-3 py-2" /></label>
      <label className="text-sm text-[#806f72]">Landlord/Landlady<select value={landlordId} onChange={event => { setSelectedLandlordId(event.target.value); setResult(null) }} className="mt-1 block w-full rounded-lg border border-[#702f4330] bg-white px-3 py-2" disabled={landlords.loading}><option value="">Select an account</option>{rows.map(row => <option key={row.id} value={row.id}>{row.role_label} · {row.name}</option>)}</select></label>
      <label className="text-sm text-[#806f72]">Test date<input type="date" value={draftDate} onChange={event => setDraftDate(event.target.value)} className="mt-1 block w-full rounded-lg border border-[#702f4330] bg-white px-3 py-2" /></label>
      <label className="text-sm text-[#806f72]">Workflow stage<select value={stage} onChange={event => setStage(event.target.value)} className="mt-1 block w-full rounded-lg border border-[#702f4330] bg-white px-3 py-2"><option value="">Use test date</option><option value="warning">Warning</option><option value="grace">Grace period</option><option value="deactivation">Deactivation</option><option value="recovery">Recovery</option></select></label>
    </div>
    <div className="mt-3 flex flex-wrap gap-2"><Button variant="secondary" onClick={() => setTestDate(draftDate)} disabled={!draftDate || Boolean(stage)}>Update Test Date</Button><Button onClick={run} disabled={busy || !landlordId || (!stage && !testDate)}>{busy ? 'Running…' : 'Run Test'}</Button><Button variant="secondary" onClick={reset} disabled={!actualDate}>Reset to Actual Date</Button></div>
    {result && <p role="status" className="mt-4 rounded-lg border border-amber-300 bg-amber-50 p-3 text-xs font-bold uppercase tracking-wide text-amber-900">SIMULATED DATA — no account, notification, email, or system date was changed.</p>}
    {(current || result) && <div className="mt-4 grid gap-3 rounded-xl bg-cream/60 p-4 text-sm sm:grid-cols-2 lg:grid-cols-3"><p>Registration date<strong className="mt-1 block text-burgundy">{formatDate(result?.landlord?.registered_at || current?.created_at)}</strong></p><p>Last successful login<strong className="mt-1 block text-burgundy">{result?.landlord?.last_login_at || current?.last_login_at ? formatDate(result?.landlord?.last_login_at || current?.last_login_at) : 'No successful login'}</strong></p><p>Current account status<strong className="mt-1 block capitalize text-burgundy">{(result?.landlord?.status || current?.status || '').replace('_', ' ')}</strong></p>{result && <><p>Inactivity period<strong className="mt-1 block text-burgundy">{result.inactivity_days} day(s)</strong></p><p>Grace period<strong className="mt-1 block text-burgundy">{result.simulated_status === 'inactive_warning' ? `${result.grace_days_remaining} day(s) remaining` : result.simulated_status === 'deactivated' ? 'Expired' : 'Not started'}</strong></p><p>Simulated stage<strong className="mt-1 block capitalize text-burgundy">{(result.simulated_stage || result.simulated_status).replaceAll('_', ' ')}</strong></p></>}</div>}
  </Panel>
}

export function LandlordDashboard() {
  const { user } = useAuth()
  const { data, loading, error, reload } = useApiResource('/landlord/dashboard')
  useBackgroundRefresh(reload, true, 60000)
  const roleLabel = user?.gender === 'Female' ? 'Landlady' : 'Landlord'
  const unansweredConcerns = data?.new_concerns || []
  return <div className="rf-role-dashboard space-y-6"><div><p className="text-xs font-bold uppercase tracking-[0.2em] text-burgundy">Your rooms and rentals</p><h1 className="mt-2 font-display text-3xl text-burgundy">{roleLabel} Dashboard</h1></div>{error && <p role="alert" className="text-sm text-red-700">{error}</p>}{loading ? <p className="text-sm text-[#806f72]">Loading your dashboard…</p> : <MetricGrid metrics={[["Total Rooms", data?.metrics?.total_rooms], ["Available Rooms", data?.metrics?.available_rooms], ["Occupied Rooms", data?.metrics?.occupied_rooms], ["Total Tenants", data?.metrics?.total_tenants]]} />}
    {!loading && unansweredConcerns.length > 0 && <Panel title="Tenant Concerns" subtitle="New concerns that have not received a landlord response."><div className="space-y-3">{unansweredConcerns.map(concern => <article key={concern.id} className="rounded-xl border border-[#702f4318] bg-white/70 p-4"><div className="flex flex-wrap items-start justify-between gap-2"><div><h2 className="font-semibold text-burgundy">{concern.subject}</h2><p className="mt-1 text-xs text-[#806f72]">{concern.tenant?.name || 'Tenant'}{concern.rental?.room?.room_number ? ` · Room ${concern.rental.room.room_number}` : ''}</p></div><time className="text-xs text-[#806f72]">{formatDate(concern.created_at)}</time></div><p className="mt-3 whitespace-pre-wrap break-words text-sm leading-6 text-[#4e3b40]">{concern.description}</p></article>)}</div></Panel>}
    {!loading && <SystemAnnouncementsPanel announcements={data?.system_announcements} />}
  </div>
}

export function TenantDashboard() {
  const announcements = useApiResource('/tenant/announcements?per_page=100')
  const notifications = useApiResource('/notifications')
  const dashboard = useApiResource('/tenant/dashboard')
  const refreshDashboard = dashboard.refreshSilently
  const refreshNotifications = notifications.refreshSilently
  const refreshAnnouncements = announcements.refreshSilently
  useBackgroundRefresh(async () => {
    const results = await Promise.all([refreshDashboard(), refreshNotifications(), refreshAnnouncements()])
    return results.every(Boolean)
  }, true, 60000)
  async function markRead(id) { await api(`/tenant/announcements/${id}/read`, { method: 'POST' }); await announcements.reload() }
  async function markNotificationRead(id) { await api(`/notifications/${id}/read`, { method: 'POST' }); await notifications.reload() }
  const notificationRows = notifications.data?.notifications?.data || []
  const reminderEvents = new Set(['rent.reminder', 'rent.due', 'rent.overdue', 'rental.move_in.reminder', 'rental.move_out.reminder'])
  const isReminder = item => reminderEvents.has(item.data?.event) || item.data?.rent_charge_id != null || /^(rent-charge|test-rent)-/.test(item.data?.reminder_key || '')
  const activeReminders = notifications.data?.active_reminders || notificationRows.filter(item => reminderEvents.has(item.data?.event) && !item.data?.resolved_at && !item.data?.superseded_at)
  const ordinaryNotifications = notificationRows.filter(item => !isReminder(item) && !item.read_at)
  return <div className="space-y-6">
    <div><p className="text-xs font-bold uppercase tracking-[0.2em] text-burgundy">Your home</p><h1 className="mt-2 font-display text-3xl text-burgundy">Tenant dashboard</h1></div>
    {(dashboard.data?.rentals || []).some(rental => rental.landlord?.status === 'deactivated') && <p role="status" className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm leading-6 text-amber-900">A landlord account connected to one of your rentals is currently inactive. Your rental records and payment history remain intact. Contact RentFlow support if you need assistance.</p>}
    {(dashboard.data?.rentals || []).some(rental => Number(rental.advance_due) > 0 || Number(rental.deposit_due) > 0) && <Panel title="Advance and deposit due"><div className="space-y-4">{dashboard.data.rentals.filter(rental => Number(rental.advance_due) > 0 || Number(rental.deposit_due) > 0).map(rental => <article key={rental.id} className="space-y-2 text-sm"><strong className="text-burgundy">Room {rental.room?.room_number || '—'}</strong>{[['advance', 'Advance', rental.advance_due], ['security_deposit', 'Deposit', rental.deposit_due]].map(([category, label, due]) => Number(due) > 0 && <div key={category} className="rounded-lg bg-cream/50 p-3"><p>{label}: {formatPeso(due)} due</p>{(rental.advance_deposit_payment_status?.[category] || []).filter(payment => payment.status === 'pending_verification').map(payment => <p key={`pending-${payment.payment_id}`} role="status" className="mt-1 text-amber-900">Payment submitted - waiting for landlord verification: {formatPeso(payment.amount)} · {formatDate(payment.paid_at)}</p>)}{(rental.advance_deposit_payment_status?.[category] || []).filter(payment => payment.status === 'rejected').map(payment => <p key={`rejected-${payment.payment_id}`} role="status" className="mt-1 text-red-800">Payment rejected: {formatPeso(payment.amount)} · {formatDate(payment.paid_at)}. Due again: {formatPeso(due)}.</p>)}</div>)}</article>)}</div></Panel>}
    <SystemAnnouncementsPanel announcements={dashboard.data?.system_announcements} loading={dashboard.loading} error={dashboard.error} />
    {activeReminders.length > 0 && <Panel title="Reminders" subtitle="Rent and scheduled move reminders stay here until they are resolved."><div className="space-y-3">{activeReminders.map(item => { const data = item.data || {}; const date = data.due_date || data.scheduled_date; const dateLabel = data.reminder_stage === 'lead_time' ? `In ${data.reminder_lead_days} days` : data.reminder_stage === 'day_before' ? 'Tomorrow' : data.reminder_stage === 'due_today' ? 'Today' : data.reminder_stage === 'overdue' ? 'Overdue' : 'Scheduled'; return <article key={item.id} className="rounded-xl border border-[#702f4318] bg-white p-4 text-sm"><div className="flex flex-wrap items-center justify-between gap-2"><strong className="text-burgundy">{data.title || 'Reminder'}</strong><span className="rounded-full bg-cream px-2 py-0.5 text-xs text-[#6e535a]">{dateLabel}{date ? ` · ${formatDate(date)}` : ''}</span></div><p className="mt-2 break-words text-[#4e3b40]">{data.message || ''}</p>{item.balance != null && <p className="mt-2 font-semibold text-burgundy">Balance due: {formatPeso(item.balance)}</p>}{data.reminder_type === 'rent_charge' && <Link to={data.url || '/tenant/payments'} className="mt-3 inline-block font-semibold text-burgundy underline">View Monthly Bills</Link>}</article> })}</div></Panel>}
    {ordinaryNotifications.length > 0 && <Panel title={`Notifications · ${ordinaryNotifications.filter(item => !item.read_at).length} unread`}><div className="space-y-3">{ordinaryNotifications.slice(0, 5).map(item => <article key={item.id} className="rounded-xl border border-[#702f4318] bg-white p-4 text-sm"><div className="flex flex-wrap items-center justify-between gap-2"><strong className="text-burgundy">{item.data?.title || 'Update'}{item.data?.simulated && <span className="ml-2 rounded-full bg-cream px-2 py-0.5 text-xs">TEST</span>}</strong>{item.read_at ? <span className="text-[#806f72]">Read</span> : <button className="text-burgundy underline" onClick={() => markNotificationRead(item.id)}>Mark read</button>}</div><p className="mt-2 break-words text-[#4e3b40]">{item.data?.message || ''}</p><p className="mt-1 text-xs text-[#806f72]">{formatDate(item.created_at)}</p></article>)}</div></Panel>}
    {(announcements.loading || announcements.error || (announcements.data?.data || []).some(notice => !notice.recipients?.[0]?.read_at)) ? <Panel title="Landlord announcements">{announcements.loading ? 'Loading announcements…' : announcements.error ? <p role="alert" className="text-sm text-red-700">{announcements.error}</p> : <div className="space-y-3">{announcements.data.data.filter(notice => !notice.recipients?.[0]?.read_at).map(notice => <article key={notice.id} className="rounded-xl border border-[#702f4318] p-4"><div className="flex flex-wrap items-start justify-between gap-3"><div className="min-w-0"><h2 className="break-words font-semibold text-burgundy [overflow-wrap:anywhere]">{notice.title}</h2><p className="mt-1 text-xs text-[#806f72]">Published {formatDate(notice.publish_at || notice.created_at)}</p></div><Button className="px-3 py-2" onClick={() => markRead(notice.id)}>Mark as Read</Button></div><p className="mt-3 whitespace-pre-wrap break-words text-sm leading-6 text-[#6e5c60] [overflow-wrap:anywhere]">{notice.body}</p></article>)}</div>}</Panel> : null}
    {activeReminders.length === 0 && <Panel title="Reminders" subtitle="Rent and scheduled move reminders stay here until they are resolved.">{notifications.loading ? 'Loading reminders…' : notifications.error ? <p role="alert" className="text-sm text-red-700">{notifications.error}</p> : <p className="text-sm text-[#806f72]">No active reminders.</p>}</Panel>}
  </div>
}
