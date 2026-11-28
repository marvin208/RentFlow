import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import Button from '../components/ui/Button.jsx'
import DataTable from '../components/ui/DataTable.jsx'
import Field from '../components/ui/Field.jsx'
import Panel from '../components/ui/Panel.jsx'
import { api, apiBlob } from '../services/api.js'
import useApiResource from '../hooks/useApiResource.js'
import { formatDate, formatDateTime } from '../utils/formatters.js'
import { confirmInApp, notifySuccess, promptInApp } from '../components/ui/toastActions.js'
import useAuth from '../app/useAuth.js'
import { AdminInactivityTestMode } from './DashboardPages.jsx'
import { downloadBlob } from '../utils/fileDownloads.js'
import { getFieldError, getFormErrorSummary } from '../utils/formErrors.js'

function AccountPager({ data, page, setPage }) { return data?.last_page > 1 ? <div className="mt-4 flex items-center justify-between text-sm"><span>Page {data.current_page} of {data.last_page} ? {data.total} accounts</span><div className="flex gap-2"><Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>Previous</Button><Button variant="secondary" disabled={page >= data.last_page} onClick={() => setPage(page + 1)}>Next</Button></div></div> : data ? <p className="mt-3 text-xs text-[#806f72]">{data.total} accounts</p> : null }

export function AdminLandlordsPage({ status: category = '' }) {
  const [search, setSearch] = useState(''); const [page, setPage] = useState(1)
  const query = new URLSearchParams({ per_page: '25', page: String(page) }); if (search.trim()) query.set('q', search.trim()); if (category) query.set('status', category)
  const { data, loading, error } = useApiResource(`/admin/landlords?${query}`)
  const title = category === 'active' ? 'Active Landlords' : category === 'inactive' ? 'Inactive Landlords' : 'Landlord & Landlady'
  return <div className="rf-admin-account-page space-y-5"><div className="flex flex-wrap items-end justify-between gap-3"><h1 className="font-display text-3xl text-burgundy">{title}</h1><label className="text-sm text-[#806f72]">Search names<input value={search} onChange={e => { setSearch(e.target.value); setPage(1) }} placeholder="Beginning of name" className="mt-1 block w-72 max-w-full rounded-lg border border-[#702f4330] bg-white px-3 py-2 text-ink" /></label></div>{error && <p role="alert" className="text-sm text-red-700">{error}</p>}<Panel title="Registered landlord accounts" subtitle="Account status is set automatically from successful login activity.">{loading ? 'Loading…' : <><DataTable rows={data?.data || []} empty="No landlord accounts match this search." columns={[{ key: 'name', label: 'Name', render: r => `${r.role_label} ${r.name}` }, { key: 'email', label: 'Email' }, { key: 'contact_number', label: 'Contact' }, { key: 'active_tenant_count', label: 'Active tenants' }, { key: 'status', label: 'Account status', render: r => <span className="capitalize">{r.status === 'inactive_warning' ? 'Inactive Warning' : r.status}</span> }, { key: 'last_login_at', label: 'Last successful login', render: r => r.last_login_at ? formatDate(r.last_login_at) : 'No successful login' }]} /><AccountPager data={data} page={page} setPage={setPage} /></>}</Panel></div>
}

export function AdminTenantsPage() {
  const [search, setSearch] = useState(''); const [page, setPage] = useState(1)
  const [selectedTenantId, setSelectedTenantId] = useState(null)
  const query = new URLSearchParams({ per_page: '25', page: String(page) }); if (search.trim()) query.set('q', search.trim())
  const { data, loading, error } = useApiResource(`/admin/tenants?${query}`)
  return <div className="rf-admin-account-page space-y-5"><div className="flex flex-wrap items-end justify-between gap-3"><h1 className="font-display text-3xl text-burgundy">Tenants</h1><label className="text-sm text-[#806f72]">Search names<input value={search} onChange={e => { setSearch(e.target.value); setPage(1) }} placeholder="Beginning of name" className="mt-1 block w-72 max-w-full rounded-lg border border-[#702f4330] bg-white px-3 py-2 text-ink" /></label></div>{error && <p role="alert" className="text-sm text-red-700">{error}</p>}<Panel title="Registered tenant accounts">{loading ? 'Loading…' : <><DataTable rows={data?.data || []} empty="No tenant accounts match this search." columns={[{ key: 'name', label: 'Name' }, { key: 'email', label: 'Email' }, { key: 'contact_number', label: 'Contact' }, { key: 'status', label: 'Status', render: r => <span className="capitalize">{r.status}</span> }, { key: 'registration_info', label: 'Registration info', render: r => <Button className="px-3 py-2" onClick={() => setSelectedTenantId(r.id)}>View details</Button> }]} /><AccountPager data={data} page={page} setPage={setPage} /></>}</Panel>{selectedTenantId !== null && <AdminTenantRegistrationDialog tenantId={selectedTenantId} onClose={() => setSelectedTenantId(null)} />}</div>
}

function AdminTenantRegistrationDialog({ tenantId, onClose }) {
  const { data, loading, error } = useApiResource(`/admin/tenants/${tenantId}/registration-record`)
  const account = data?.account
  const registrations = data?.registrations || []
  const accountFields = [
    ['Tenant account ID', account?.id], ['Full name', account?.full_name], ['Gender', account?.gender],
    ['Contact number', account?.contact_number], ['Address', account?.address], ['Emergency contact', account?.emergency_contact_name],
    ['Emergency contact number', account?.emergency_contact_number], ['Email', account?.email], ['Username', account?.username],
    ['Account status', account?.status], ['Registration date', account?.registration_date ? formatDate(account.registration_date) : null],
  ]
  return <div className="fixed inset-0 z-[120] grid place-items-center bg-black/45 p-4"><section role="dialog" aria-modal="true" aria-labelledby="admin-tenant-record-title" className="max-h-[90vh] w-full max-w-4xl overflow-y-auto rounded-2xl bg-white p-5 shadow-xl sm:p-7">
    <div className="mb-5 flex flex-wrap items-center justify-between gap-3"><h2 id="admin-tenant-record-title" className="font-display text-2xl text-burgundy">Tenant Registration Info</h2><Button variant="secondary" onClick={onClose}>Close</Button></div>
    {loading && <p role="status" className="rounded-xl bg-cream/70 p-4 text-sm text-[#806f72]">Loading tenant registration info…</p>}
    {error && <p role="alert" className="rounded-xl bg-red-50 p-4 text-sm text-red-800">{error}</p>}
    {account && <>
      <Panel title="Tenant Account"><div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">{accountFields.map(([label, value]) => <div key={label} className="rounded-lg border border-[#e5d8d5] bg-cream/30 p-3"><p className="text-xs font-semibold uppercase tracking-wide text-[#806f72]">{label}</p><p className="mt-1 break-words font-medium text-[#34252a]">{value || '—'}</p></div>)}</div></Panel>
      <div className="mt-4"><Panel title="Rental Registrations">{registrations.length ? <div className="space-y-4">{registrations.map(registration => <article key={registration.id} className="rounded-xl border border-[#702f4330] bg-white p-4">
        <h3 className="font-semibold text-burgundy">Rental #{registration.id} · {registration.status}</h3>
        <div className="mt-3 grid gap-2 text-sm sm:grid-cols-2"><p><strong>Landlord who registered them:</strong> {registration.landlord?.name || '—'}{registration.landlord?.username ? ` (@${registration.landlord.username})` : ''}</p><p><strong>Room:</strong> {registration.room ? `${registration.room.number} (${registration.room.type})` : '—'}</p></div>
        <div className="mt-3 grid gap-2 text-sm sm:grid-cols-2 lg:grid-cols-3">{[['Registered full name', registration.registration_details.full_name], ['Gender', registration.registration_details.gender], ['Contact number', registration.registration_details.contact_number], ['Registration email', registration.registration_details.email], ['Address', registration.registration_details.address], ['Emergency contact', registration.registration_details.emergency_contact_name], ['Emergency contact number', registration.registration_details.emergency_contact_number], ['Planned move-in', formatDate(registration.planned_move_in_date)], ['Actual move-in', formatDate(registration.actual_move_in_date)], ['Planned move-out', formatDate(registration.planned_move_out_date)], ['Actual move-out', formatDate(registration.actual_move_out_date)]].map(([label, value]) => <p key={label}><strong>{label}:</strong> {value || '—'}</p>)}</div>
      </article>)}</div> : <p className="text-sm text-[#806f72]">No rental registration records are linked to this tenant account.</p>}</Panel></div>
      <p className="mt-4 rounded-xl bg-cream/70 p-4 text-sm text-[#4e3b40]">For forgotten logins, share the username or email shown above. Never ask for or display the tenant’s password. Password reset will be available through User Management.</p>
      <div className="mt-3"><Button variant="secondary" disabled title="Password reset will be added to User Management in Batch D.">Reset password in User Management</Button></div>
    </>}
  </section></div>
}

export function AdminActivityPage() {
  const [filters, setFilters] = useState({ q: '', user: '', role: '', action: '', from: '', to: '' })
  const [page, setPage] = useState(1)
  const query = new URLSearchParams({ per_page: '25', page: String(page) })
  Object.entries(filters).forEach(([key, value]) => { if (value) query.set(key, value) })
  const { data, loading, error } = useApiResource(`/admin/activities?${query}`)
  const updateFilter = (key, value) => { setFilters(current => ({ ...current, [key]: value })); setPage(1) }

  return <div className="space-y-5">
    <div><p className="text-xs font-bold uppercase tracking-[0.2em] text-burgundy">Administrator tools</p><h1 className="mt-2 font-display text-3xl text-burgundy">Activity Logs</h1></div>
    {error && <p role="alert" className="rounded-xl bg-red-50 p-3 text-sm text-red-800">{error}</p>}
    <Panel title="Search recorded activity" subtitle="Times are shown in Asia/Manila.">
      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <Field label="Search" value={filters.q} onChange={event => updateFilter('q', event.target.value)} placeholder="Action, record, or actor" />
        <Field label="User" value={filters.user} onChange={event => updateFilter('user', event.target.value)} placeholder="Name, username, or account ID" />
        <Field as="select" label="Role" value={filters.role} onChange={event => updateFilter('role', event.target.value)} options={[{ value: '', label: 'All roles' }, { value: 'administrator', label: 'Administrator' }, { value: 'landlord', label: 'Landlord / Landlady' }, { value: 'tenant', label: 'Tenant' }]} />
        <Field label="Action type" value={filters.action} onChange={event => updateFilter('action', event.target.value)} placeholder="e.g. rental.updated" />
        <Field label="From" type="date" value={filters.from} onChange={event => updateFilter('from', event.target.value)} />
        <Field label="To" type="date" value={filters.to} onChange={event => updateFilter('to', event.target.value)} />
      </div>
    </Panel>
    <Panel title="Activity">
      {loading ? <p role="status" className="text-sm text-[#806f72]">Loading activity logs…</p> : <>
        <DataTable rows={data?.data || []} empty="No activity matches these filters." columns={[
          { key: 'actor', label: 'Who', render: row => {
            if (!row.actor) return 'System'
            const name = typeof row.actor.name === 'string' && row.actor.name.trim() ? row.actor.name.trim() : 'Unknown user'
            const username = typeof row.actor.username === 'string' ? row.actor.username.trim() : ''
            const email = typeof row.actor.email === 'string' ? row.actor.email.trim() : ''
            const identity = username ? `@${username}` : email || 'No username or email'
            const actorRole = typeof row.actor.role === 'string' && row.actor.role.trim() ? row.actor.role.trim() : 'Unknown role'
            return <div><strong>{name}</strong><span className="block text-xs text-[#806f72]">{identity} · {actorRole}</span></div>
          } },
          { key: 'action', label: 'What', render: row => typeof row.action === 'string' && row.action.trim() ? row.action.trim() : 'Unknown action' },
          { key: 'record_type', label: 'Record', render: row => typeof row.record_type === 'string' && row.record_type.trim() ? (row.record_id ? `${row.record_type.trim()} #${row.record_id}` : row.record_type.trim()) : 'No record' },
          { key: 'created_at', label: 'When (Manila)', render: row => formatDateTime(row.created_at) },
        ]} />
        <AccountPager data={data} page={page} setPage={setPage} />
      </>}
    </Panel>
  </div>
}
function ErrorText({ children }) { return children ? <p role="alert" className="rounded-xl bg-red-50 p-3 text-sm text-red-800">{children}</p> : null }
function money(value) { return `?${Number(value || 0).toLocaleString()}` }

export function AdminUsersPage() {
  const [search, setSearch] = useState(() => new URLSearchParams(window.location.search).get('q') || '')
  const [role, setRole] = useState(() => new URLSearchParams(window.location.search).get('role') || '')
  const [statusFilter, setStatusFilter] = useState(() => new URLSearchParams(window.location.search).get('status') || '')
  const [page, setPage] = useState(1)
  const [failure, setFailure] = useState('')
  const [selectedUserId, setSelectedUserId] = useState(null)
  const [temporaryPassword, setTemporaryPassword] = useState(null)
  const { user: currentUser, setUser } = useAuth()
  const navigate = useNavigate()
  const query = new URLSearchParams({ per_page: '25', page: String(page) })
  if (search.trim()) query.set('q', search.trim())
  if (role) query.set('role', role)
  if (statusFilter) query.set('status', statusFilter)
  const { data, error, loading, reload } = useApiResource(`/admin/users?${query}`)
  const rows = data?.data || []

  async function status(account) {
    const next = account.status === 'active' ? 'deactivated' : 'active'
    if (!await confirmInApp({
      title: next === 'active' ? 'Reactivate account' : 'Deactivate account',
      message: `${next === 'active' ? 'Reactivate' : 'Deactivate'} ${account.name}'s account?`,
      confirmLabel: next === 'active' ? 'Reactivate' : 'Deactivate',
    })) return
    setFailure('')
    try {
      await api(`/admin/users/${account.id}/status`, { method: 'PATCH', body: { status: next } })
      await reload()
      notifySuccess(next === 'active' ? 'Account reactivated.' : 'Account deactivated.')
    } catch (err) {
      setFailure(getFormErrorSummary(err, []))
    }
  }

  async function resetPassword(account) {
    if (!await confirmInApp({ title: 'Reset password', message: `Generate a temporary password for ${account.name}? Their current sessions will be revoked.`, confirmLabel: 'Reset password' })) return
    setFailure('')
    try {
      const result = await api(`/admin/users/${account.id}/password-reset`, { method: 'POST' })
      setTemporaryPassword({ id: account.id, name: account.name, password: result.temporary_password })
      notifySuccess('Temporary password generated.')
    } catch (err) {
      setFailure(err.message)
    }
  }

  async function extendInactivityGrace(account) {
    const entered = await promptInApp({
      title: 'Extend grace period',
      message: `Choose how many days to add to ${account.name}'s deactivation date.`,
      inputLabel: 'Additional days (1–90)',
      inputType: 'number',
      initialValue: '7',
      confirmLabel: 'Continue',
    })
    if (entered === null) return
    const days = Number(entered)
    if (!Number.isInteger(days) || days < 1 || days > 90) {
      setFailure('Enter a whole number from 1 to 90.')
      return
    }
    if (!await confirmInApp({
      title: 'Confirm grace extension',
      message: `Add ${days} day(s) to ${account.name}'s grace period? This action will be recorded.`,
      confirmLabel: 'Extend grace',
    })) return
    setFailure('')
    try {
      await api(`/admin/landlord-inactivity/${account.id}/extend`, { method: 'POST', body: { days } })
      await reload()
      notifySuccess('Landlord grace period extended.')
    } catch (err) {
      setFailure(err.message)
    }
  }

  async function reactivateInactivityAccount(account) {
    if (!await confirmInApp({
      title: 'Reactivate landlord account',
      message: `Reactivate ${account.name}'s account? Existing tenant records and rental history will remain unchanged. This action will be recorded.`,
      confirmLabel: 'Reactivate',
    })) return
    setFailure('')
    try {
      await api(`/admin/landlord-inactivity/${account.id}/reactivate`, { method: 'POST' })
      await reload()
      notifySuccess('Landlord account reactivated.')
    } catch (err) {
      setFailure(err.message)
    }
  }

  const changeFilter = setter => event => { setter(event.target.value); setPage(1) }
  function changeRole(event) {
    const value = event.target.value
    setRole(value)
    if (statusFilter === 'inactivity' && value !== 'landlord') setStatusFilter('')
    setPage(1)
  }
  function changeStatus(event) {
    const value = event.target.value
    setStatusFilter(value)
    if (value === 'inactivity') setRole('landlord')
    setPage(1)
  }
  return <div className="space-y-6">
    <div><p className="text-xs font-bold uppercase tracking-[0.2em] text-burgundy">Access management</p><h1 className="mt-2 font-display text-3xl text-burgundy">{statusFilter === 'inactivity' ? 'Inactive Landlords' : 'User Management'}</h1></div>
    <ErrorText>{failure || error}</ErrorText>
    <Panel title="Find accounts" subtitle="Landlords, tenants, and administrators. Role changes are not available here.">
      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <Field label="Search" value={search} onChange={changeFilter(setSearch)} placeholder="Name, email, username, or contact" />
        <Field as="select" label="Role" value={role} onChange={changeRole} options={[{ value: '', label: 'All roles' }, { value: 'administrator', label: 'Administrators' }, { value: 'landlord', label: 'Landlords / Landladies' }, { value: 'tenant', label: 'Tenants' }]} />
        <Field as="select" label="Status" value={statusFilter} onChange={changeStatus} options={[{ value: '', label: 'All statuses' }, { value: 'active', label: 'Active' }, { value: 'inactive', label: 'Inactive' }, { value: 'deactivated', label: 'Deactivated' }, { value: 'inactivity', label: 'Inactive landlords' }]} />
      </div>
    </Panel>
    {loading && <p role="status" className="text-sm text-[#806f72]">Loading user accounts…</p>}
    <Panel title="Accounts">
      {!loading && <DataTable rows={rows} empty="No accounts match these filters." columns={[
        { key: 'name', label: 'Name', render: account => <div><strong>{account.role_label}: {account.name}</strong><span className="block text-xs text-[#806f72]">{account.role === 'landlord' ? `${account.active_tenant_count || 0} active tenants` : account.last_login_at ? `Last login ${formatDateTime(account.last_login_at)}` : 'No successful login'}</span></div> },
        { key: 'username', label: 'Username' },
        { key: 'email', label: 'Email' },
        { key: 'contact_number', label: 'Contact' },
        { key: 'last_login_at', label: 'Last login', render: account => account.last_login_at ? formatDateTime(account.last_login_at) : 'No successful login' },
        { key: 'status', label: 'Status', render: account => <span className="capitalize">{account.status.replaceAll('_', ' ')}</span> },
        { key: 'registered_at', label: 'Registered', render: account => formatDate(account.registered_at) },
        ...(statusFilter === 'inactivity' ? [
          { key: 'inactivity_status', label: 'Inactivity stage', render: account => (account.inactivity_status || '—').replaceAll('_', ' ') },
          { key: 'inactivity_warning_at', label: 'Warning date', render: account => formatDate(account.inactivity_warning_at) },
          { key: 'inactivity_days_until_deactivation', label: 'Days until deactivation', render: account => account.inactivity_days_until_deactivation == null ? '—' : `${account.inactivity_days_until_deactivation} day(s)` },
        ] : []),
        { key: 'actions', label: 'Actions', render: account => <div className="flex min-w-48 flex-wrap gap-2">
          <Button className="px-3 py-2" variant="secondary" onClick={() => setSelectedUserId(account.id)}>View / Edit</Button>
          {account.id === currentUser?.id
            ? <div className="max-w-44"><Button className="px-3 py-2" variant="secondary" disabled title="Use Profile > Change password instead.">Reset password</Button><span className="mt-1 block text-xs text-[#806f72]">Use Profile &gt; Change password instead.</span></div>
            : <Button className="px-3 py-2" variant="secondary" onClick={() => resetPassword(account)}>Reset password</Button>}
          {statusFilter === 'inactivity' ? <>
            {account.inactivity_status !== 'recovered' && <Button className="px-3 py-2" variant="secondary" onClick={() => reactivateInactivityAccount(account)}>Reactivate</Button>}
            {['warned', 'grace_period'].includes(account.inactivity_status) && <Button className="px-3 py-2" variant="secondary" onClick={() => extendInactivityGrace(account)}>Extend grace</Button>}
          </> : account.id !== currentUser?.id && <Button className="px-3 py-2" variant={account.status === 'active' ? 'danger' : 'secondary'} onClick={() => status(account)}>{account.status === 'active' ? 'Deactivate' : 'Reactivate'}</Button>}
        </div> },
      ]} />}
      {!loading && <AccountPager data={data} page={page} setPage={setPage} />}
    </Panel>
    {selectedUserId !== null && <AdminUserDetailsDialog userId={selectedUserId} onClose={() => setSelectedUserId(null)} onSaved={() => { void reload() }} />}
    {temporaryPassword && <TemporaryPasswordDialog details={temporaryPassword} onClose={() => {
      const resettingSelf = temporaryPassword.id === currentUser?.id
      setTemporaryPassword(null)
      if (resettingSelf) {
        setUser(null)
        navigate('/login', { replace: true })
      }
    }} />}
  </div>
}

function AdminUserDetailsDialog({ userId, onClose, onSaved }) {
  const resource = useApiResource(`/admin/users/${userId}`)
  const [editing, setEditing] = useState(false)
  const [form, setForm] = useState(null)
  const [failure, setFailure] = useState('')
  const [fieldErrors, setFieldErrors] = useState({})
  const account = resource.data?.user
  const values = form || { name: account?.name || '', username: account?.username || '', email: account?.email || '', contact_number: account?.contact_number || '' }

  async function save(event) {
    event.preventDefault()
    setFailure('')
    try {
      await api(`/admin/users/${userId}`, { method: 'PATCH', body: values })
      setEditing(false)
      setForm(null)
      await resource.reload()
      onSaved()
      notifySuccess('User account updated.')
    } catch (err) {
      setFieldErrors(err.errors || {})
      setFailure(getFormErrorSummary(err, ['name', 'username', 'email', 'contact_number']))
    }
  }

  function setField(key, value) {
    setForm(current => ({ ...values, ...current, [key]: value }))
  }

  return <div className="fixed inset-0 z-[120] grid place-items-center bg-black/50 p-4">
    <section role="dialog" aria-modal="true" aria-labelledby="admin-user-detail-title" className="max-h-[90vh] w-full max-w-4xl overflow-y-auto rounded-2xl bg-white p-5 shadow-xl sm:p-7">
      <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
        <div><p className="text-xs font-bold uppercase tracking-wider text-[#9a5e70]">User account</p><h2 id="admin-user-detail-title" className="font-display text-2xl text-burgundy">{account?.name || 'Account details'}</h2></div>
        <Button variant="secondary" onClick={onClose}>Close</Button>
      </div>
      {resource.loading && <p role="status" className="rounded-xl bg-cream/70 p-4 text-sm text-[#806f72]">Loading account details…</p>}
      {(failure || resource.error) && <ErrorText>{failure || resource.error}</ErrorText>}
      {account && <>
        <form onSubmit={save} className="space-y-4">
          <Panel title="Account information">
            {editing ? <div className="grid gap-3 sm:grid-cols-2">
              <Field label="Name" name="name" error={getFieldError(fieldErrors, 'name')} value={values.name} onChange={event => setField('name', event.target.value)} required />
              <Field label="Username" name="username" error={getFieldError(fieldErrors, 'username')} value={values.username} onChange={event => setField('username', event.target.value)} required />
              <Field label="Email" name="email" error={getFieldError(fieldErrors, 'email')} value={values.email} onChange={event => setField('email', event.target.value)} required />
              <Field label="Contact number" name="contact_number" error={getFieldError(fieldErrors, 'contact_number')} value={values.contact_number} onChange={event => setField('contact_number', event.target.value.replace(/\D/g, '').slice(0, 11))} inputMode="numeric" maxLength={11} required={account.role !== 'administrator'} />
            </div> : <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
              {[['Name', account.name], ['Username', account.username], ['Email', account.email], ['Contact number', account.contact_number], ['Role', account.role_label], ['Status', account.status], ['Registered', formatDate(account.registered_at)], ['Last login', formatDateTime(account.last_login_at)]].map(([label, value]) => <p key={label} className="rounded-lg border border-[#e5d8d5] bg-cream/30 p-3 text-sm"><span className="block text-xs font-semibold uppercase tracking-wide text-[#806f72]">{label}</span><strong className="mt-1 block break-words font-medium text-[#34252a]">{value || 'Not provided'}</strong></p>)}
              {account.gender && <p className="rounded-lg border border-[#e5d8d5] bg-cream/30 p-3 text-sm"><span className="block text-xs font-semibold uppercase tracking-wide text-[#806f72]">Gender</span><strong className="mt-1 block font-medium text-[#34252a]">{account.gender}</strong></p>}
            </div>}
            <div className="mt-4 flex flex-wrap gap-2">
              {editing ? <><Button disabled={resource.loading}>Save changes</Button><Button type="button" variant="secondary" onClick={() => { setEditing(false); setForm(null) }}>Cancel edit</Button></> : <Button type="button" variant="secondary" onClick={() => setEditing(true)}>Edit information</Button>}
            </div>
          </Panel>
        </form>
        {account.role === 'tenant' && <TenantRegistrationDetails record={account.tenant_registration} />}
      </>}
    </section>
  </div>
}

function TenantRegistrationDetails({ record }) {
  const tenant = record?.account
  const registrations = record?.registrations || []
  return <div className="mt-4 space-y-4">
    <Panel title="Tenant registration information" subtitle="Registration details, account data, rental status, landlord, and room. Financial information is not shown.">
      {tenant ? <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        {[
          ['Registration name', tenant.full_name], ['Gender', tenant.gender], ['Contact number', tenant.contact_number],
          ['Email', tenant.email], ['Address', tenant.address], ['Emergency contact', tenant.emergency_contact_name],
          ['Emergency contact number', tenant.emergency_contact_number], ['Username', tenant.username],
          ['Account status', tenant.status], ['Registration date', formatDate(tenant.registration_date)],
        ].map(([label, value]) => <p key={label} className="rounded-lg border border-[#e5d8d5] bg-cream/30 p-3 text-sm"><span className="block text-xs font-semibold uppercase tracking-wide text-[#806f72]">{label}</span><strong className="mt-1 block break-words font-medium text-[#34252a]">{value || 'Not provided'}</strong></p>)}
      </div> : <p className="text-sm text-[#806f72]">No tenant registration profile is available.</p>}
    </Panel>
    <Panel title="Rental registrations">
      {registrations.length ? <div className="space-y-3">{registrations.map(rental => <article key={rental.id} className="rounded-xl border border-[#702f4330] p-4">
        <h3 className="font-semibold text-burgundy">Rental #{rental.id} · {rental.status}</h3>
        <div className="mt-2 grid gap-2 text-sm sm:grid-cols-2"><p><strong>Landlord:</strong> {rental.landlord?.name || 'Not provided'}{rental.landlord?.username ? ` (@${rental.landlord.username})` : ''}</p><p><strong>Room:</strong> {rental.room ? `${rental.room.number} (${rental.room.type})` : 'Not provided'}</p></div>
        <div className="mt-3 grid gap-2 text-sm sm:grid-cols-2 lg:grid-cols-3">
          {[
            ['Registered name', rental.registration_details.full_name], ['Gender', rental.registration_details.gender],
            ['Contact number', rental.registration_details.contact_number], ['Email', rental.registration_details.email],
            ['Address', rental.registration_details.address], ['Emergency contact', rental.registration_details.emergency_contact_name],
            ['Emergency contact number', rental.registration_details.emergency_contact_number],
            ['Planned move-in', formatDate(rental.planned_move_in_date)], ['Actual move-in', formatDate(rental.actual_move_in_date)],
            ['Planned move-out', formatDate(rental.planned_move_out_date)], ['Actual move-out', formatDate(rental.actual_move_out_date)],
          ].map(([label, value]) => <p key={label}><strong>{label}:</strong> {value || 'Not provided'}</p>)}
        </div>
      </article>)}</div> : <p className="text-sm text-[#806f72]">No rental registrations are linked to this tenant account.</p>}
    </Panel>
  </div>
}

function TemporaryPasswordDialog({ details, onClose }) {
  const [copyError, setCopyError] = useState('')
  async function copyPassword() {
    try {
      await navigator.clipboard.writeText(details.password)
      setCopyError('')
      notifySuccess('Temporary password copied.')
    } catch {
      setCopyError('Could not copy automatically. Select and copy the password securely.')
    }
  }

  return <div className="fixed inset-0 z-[130] grid place-items-center bg-black/55 p-4">
    <section role="dialog" aria-modal="true" aria-labelledby="temporary-password-title" className="w-full max-w-lg rounded-2xl bg-white p-5 shadow-xl sm:p-7">
      <h2 id="temporary-password-title" className="font-display text-2xl text-burgundy">Temporary password</h2>
      <p className="mt-2 text-sm text-[#5f4c50]">Share this once with {details.name} using a secure channel. It will not be available again, and the user must change it at the next sign-in.</p>
      <label className="mt-4 block text-sm font-medium text-[#4e3b40]">Temporary password
        <input readOnly value={details.password} className="mt-1 w-full select-all rounded-lg border border-[#702f4330] bg-cream/50 px-3 py-2 font-mono text-sm" />
      </label>
      {copyError && <p role="alert" className="mt-2 text-sm text-red-700">{copyError}</p>}
      <div className="mt-5 flex flex-wrap justify-end gap-2"><Button variant="secondary" onClick={copyPassword}>Copy password</Button><Button onClick={onClose}>Close</Button></div>
    </section>
  </div>
}

export function AdminPropertiesPage() {
  const { data, error, loading, reload } = useApiResource('/admin/properties?per_page=100'); const [failure, setFailure] = useState('')
  async function change(property, status) { try { await api(`/admin/properties/${property.id}/status`, { method: 'PATCH', body: { status } }); await reload() } catch (err) { setFailure(err.message) } }
  return <div className="space-y-6"><h1 className="font-display text-3xl text-burgundy">Property monitoring</h1><ErrorText>{failure || error}</ErrorText><Panel title="Properties">{loading ? <p>Loading properties?</p> : <DataTable rows={data?.data || []} columns={[{ key: 'name', label: 'Property' }, { key: 'landlord', label: 'Landlord', render: (r) => r.landlord?.name }, { key: 'city', label: 'City' }, { key: 'units', label: 'Units', render: (r) => r.units?.length || 0 }, { key: 'status', label: 'Status' }, { key: 'actions', label: 'Manage', render: (r) => <select className="rounded-lg border border-[#702f4330] px-2 py-1 text-xs" value={r.status} onChange={(e) => change(r, e.target.value)}><option value="draft">Draft</option><option value="published">Published</option><option value="archived">Archived</option></select> }]} empty="No properties recorded." />}</Panel></div>
}

export function AdminLeasesPage() {
  const { data, error, loading } = useApiResource('/admin/leases?per_page=100')
  return <div className="space-y-6"><h1 className="font-display text-3xl text-burgundy">Rental record monitoring</h1><ErrorText>{error}</ErrorText><Panel title="Rentals">{loading ? <p>Loading rentals?</p> : <DataTable rows={data?.data || []} columns={[{ key: 'tenant', label: 'Tenant', render: (r) => r.tenant?.name || 'Invitation pending' }, { key: 'landlord', label: 'Landlord', render: (r) => r.landlord?.name }, { key: 'property', label: 'Property', render: (r) => r.property?.name }, { key: 'unit', label: 'Unit', render: (r) => r.unit?.unit_number }, { key: 'monthly_rent', label: 'Rent', render: (r) => money(r.monthly_rent) }, { key: 'status', label: 'Status' }, { key: 'move_in_date', label: 'Move-in' }]} empty="No rental records." />}</Panel></div>
}

export function AdminPaymentsPage() {
  const { data, error, loading } = useApiResource('/admin/payments?per_page=100')
  return <div className="space-y-6"><h1 className="font-display text-3xl text-burgundy">System payment monitoring</h1><ErrorText>{error}</ErrorText><Panel title="Payments" subtitle="Administrator view is read-only; only the associated landlord verifies a tenant submission.">{loading ? <p>Loading payments?</p> : <DataTable rows={data?.data || []} columns={[{ key: 'payer', label: 'Tenant', render: (r) => r.payer?.name }, { key: 'lease', label: 'Property', render: (r) => r.lease?.property?.name }, { key: 'amount', label: 'Amount', render: (r) => money(r.amount) }, { key: 'method', label: 'Method' }, { key: 'status', label: 'Status' }, { key: 'paid_at', label: 'Paid at' }, { key: 'proofs', label: 'Proofs', render: (r) => r.proofs?.map((p) => <a key={p.id} className="block text-burgundy underline" href={`/api/files/payments/${p.id}`} target="_blank" rel="noreferrer">{p.original_name}</a>) }]} empty="No payments." />}</Panel></div>
}

export function AdminAnnouncementsPage() {
  const emptyForm = { title: '', message: '', audience_type: 'all', target_role: '', start_date: '', end_date: '', status: 'active' }
  const [form, setForm] = useState(emptyForm)
  const [editingId, setEditingId] = useState(null)
  const [error, setError] = useState('')
  const [fieldErrors, setFieldErrors] = useState({})
  const [saving, setSaving] = useState(false)
  const [actionId, setActionId] = useState(null)
  const announcements = useApiResource('/admin/announcements')

  function edit(row) {
    setEditingId(row.id)
    setForm({ title: row.title, message: row.message, audience_type: row.audience_type, target_role: row.target_role || '', start_date: row.start_date || '', end_date: row.end_date || '', status: row.status === 'active' ? 'active' : 'inactive' })
    setError('')
    setFieldErrors({})
  }

  function cancelEdit() {
    setEditingId(null)
    setForm(emptyForm)
    setError('')
    setFieldErrors({})
  }

  async function submit(event) {
    event.preventDefault()
    setError('')
    setSaving(true)
    try {
      await api(editingId ? `/admin/announcements/${editingId}` : '/admin/announcements', { method: editingId ? 'PATCH' : 'POST', body: form })
      await announcements.reload()
      notifySuccess(editingId ? 'System announcement updated.' : 'System announcement created.')
      cancelEdit()
    } catch (failure) {
      setFieldErrors(failure.errors || {})
      setError(getFormErrorSummary(failure, ['title', 'message', 'body', 'audience_type', 'target_role', 'start_date', 'end_date', 'status']))
    } finally {
      setSaving(false)
    }
  }

  async function archive(row) {
    if (!await confirmInApp({ title: 'Archive Announcement', message: `Archive “${row.title}”? It will no longer appear on dashboards.`, confirmLabel: 'Archive' })) return
    setError('')
    setActionId(row.id)
    try {
      await api(`/admin/announcements/${row.id}/archive`, { method: 'POST' })
      await announcements.reload()
      notifySuccess('System announcement archived.')
    } catch (failure) {
      setError(failure.message)
    } finally {
      setActionId(null)
    }
  }

  async function remove(row) {
    if (!await confirmInApp({ title: 'Delete Announcement', message: `Delete “${row.title}”?`, confirmLabel: 'Delete' })) return
    setError('')
    setActionId(row.id)
    try {
      await api(`/admin/announcements/${row.id}`, { method: 'DELETE' })
      if (editingId === row.id) cancelEdit()
      await announcements.reload()
      notifySuccess('System announcement deleted.')
    } catch (failure) {
      setError(failure.message)
    } finally {
      setActionId(null)
    }
  }

  return <div className="space-y-6">
    <div><p className="text-xs font-bold uppercase tracking-[0.2em] text-burgundy">Administrator tools</p><h1 className="mt-2 font-display text-3xl text-burgundy">System announcements</h1></div>
    <ErrorText>{error || announcements.error}</ErrorText>
    <Panel title={editingId ? 'Edit announcement' : 'Create announcement'} subtitle="Choose the audience and optional Manila-local dates. Inactive and archived announcements are not shown on dashboards.">
      <form onSubmit={submit} className="grid gap-4 sm:grid-cols-2">
        <Field className="sm:col-span-2" label="Title" name="title" error={getFieldError(fieldErrors, 'title')} value={form.title} maxLength={180} onChange={event => setForm(current => ({ ...current, title: event.target.value }))} required />
        <Field as="textarea" className="sm:col-span-2" rows={5} label="Message" name="message" error={getFieldError(fieldErrors, 'message', 'body')} value={form.message} onChange={event => setForm(current => ({ ...current, message: event.target.value }))} required />
        <Field as="select" label="Audience" name="audience_type" error={getFieldError(fieldErrors, 'audience_type')} value={form.audience_type} onChange={event => setForm(current => ({ ...current, audience_type: event.target.value, target_role: '' }))} options={[{ value: 'all', label: 'Everyone' }, { value: 'role', label: 'Specific role' }]} />
        <Field as="select" label="Role audience" name="target_role" error={getFieldError(fieldErrors, 'target_role')} value={form.target_role} onChange={event => setForm(current => ({ ...current, target_role: event.target.value }))} disabled={form.audience_type !== 'role'} options={[{ value: '', label: 'Select a role' }, { value: 'landlord', label: 'All landlords' }, { value: 'tenant', label: 'All tenants' }]} />
        <Field label="Start date (optional)" name="start_date" error={getFieldError(fieldErrors, 'start_date')} type="date" value={form.start_date} onChange={event => setForm(current => ({ ...current, start_date: event.target.value }))} />
        <Field label="End date (optional)" name="end_date" error={getFieldError(fieldErrors, 'end_date')} type="date" value={form.end_date} onChange={event => setForm(current => ({ ...current, end_date: event.target.value }))} />
        <Field as="select" label="Status" name="status" error={getFieldError(fieldErrors, 'status')} value={form.status} onChange={event => setForm(current => ({ ...current, status: event.target.value }))} options={[{ value: 'active', label: 'Active' }, { value: 'inactive', label: 'Inactive' }]} />
        <div className="flex items-end gap-2"><Button disabled={saving}>{saving ? 'Saving…' : editingId ? 'Save changes' : 'Create announcement'}</Button>{editingId && <Button variant="secondary" type="button" onClick={cancelEdit}>Cancel</Button>}</div>
      </form>
    </Panel>
    <Panel title="System announcements" subtitle="Changes are recorded in Activity Logs.">
      {announcements.loading ? <p className="text-sm text-[#806f72]">Loading announcements…</p> : <DataTable rows={announcements.data?.data || []} empty="No system announcements yet." columns={[
        { key: 'title', label: 'Title', render: row => <span className="rf-wrap-anywhere font-semibold">{row.title}</span> },
        { key: 'audience', label: 'Audience', render: row => row.audience_type === 'all' ? 'Everyone' : row.target_role === 'landlord' ? 'All landlords' : 'All tenants' },
        { key: 'status', label: 'Status', render: row => <span className="capitalize">{row.status}</span> },
        { key: 'start_date', label: 'Starts', render: row => formatDate(row.start_date) },
        { key: 'end_date', label: 'Ends', render: row => formatDate(row.end_date) },
        { key: 'actions', label: 'Actions', render: row => <div className="flex flex-wrap gap-3"><button className="text-burgundy underline" onClick={() => edit(row)}>Edit</button>{row.status !== 'archived' && <button disabled={actionId === row.id} className="text-burgundy underline disabled:opacity-50" onClick={() => archive(row)}>Archive</button>}<button disabled={actionId === row.id} className="text-red-700 underline disabled:opacity-50" onClick={() => remove(row)}>Delete</button></div> },
      ]} />}
    </Panel>
  </div>
}

export function AdminAuditPage() {
  const { data, error, loading } = useApiResource('/admin/audit-logs?per_page=100')
  return <div className="space-y-6"><h1 className="font-display text-3xl text-burgundy">Audit log</h1><ErrorText>{error}</ErrorText><Panel title="Recorded system activity" subtitle="Read-only activity history; sensitive credentials are not included.">{loading ? <p>Loading activity?</p> : <DataTable rows={data?.data || []} columns={[{ key: 'created_at', label: 'When' }, { key: 'actor', label: 'Actor', render: (r) => r.actor?.name || 'System' }, { key: 'action', label: 'Action' }, { key: 'subject_type', label: 'Record type' }, { key: 'subject_id', label: 'Record ID' }, { key: 'after_data', label: 'Details', render: (r) => JSON.stringify(r.after_data || {}) }]} empty="No audit entries yet." />}</Panel></div>
}

export function AdminPermissionsPage() {
  const permissions = useApiResource('/admin/permissions')
  const [changes, setChanges] = useState({})
  const [failure, setFailure] = useState('')
  const [saving, setSaving] = useState(false)
  const rows = permissions.data?.permissions || []
  const roles = permissions.data?.roles || ['administrator', 'landlord', 'tenant']
  const currentRoles = row => changes[row.permission_name] || row.default_roles

  function isProtected(row, role) {
    if (role !== 'administrator') return false
    return ['users.view', 'users.manage', 'permissions.manage', 'payments.view.any', 'reports.system', 'payment.receipts.view'].includes(row.permission_name)
  }

  function toggle(row, role, enabled) {
    const assigned = currentRoles(row)
    setChanges(current => ({
      ...current,
      [row.permission_name]: enabled
        ? [...assigned, role]
        : assigned.filter(existingRole => existingRole !== role),
    }))
  }

  async function save() {
    setFailure('')
    setSaving(true)
    try {
      const result = await api('/admin/permissions', {
        method: 'PUT',
        body: { permissions: rows.map(row => ({ permission_name: row.permission_name, default_roles: currentRoles(row) })) },
      })
      permissions.setData(result)
      setChanges({})
      notifySuccess('Role permissions updated.')
    } catch (err) {
      setFailure(getFormErrorSummary(err, []))
    } finally {
      setSaving(false)
    }
  }

  return <div className="space-y-6">
    <div><p className="text-xs font-bold uppercase tracking-[0.2em] text-burgundy">Access management</p><h1 className="mt-2 font-display text-3xl text-burgundy">User Privileges</h1></div>
    <ErrorText>{failure || permissions.error}</ErrorText>
    <Panel title="Role permission matrix" subtitle="Access requires both the account role and the permission. User-specific grants in the existing account permissions table remain in effect.">
      {permissions.loading ? <p role="status" className="text-sm text-[#806f72]">Loading permissions…</p> : rows.length ? <>
        <div className="overflow-x-auto">
          <table className="w-full min-w-[44rem] border-collapse text-left text-sm">
            <thead><tr className="border-b border-[#702f4330] text-xs uppercase tracking-wide text-[#806f72]"><th className="p-3">Feature</th>{roles.map(role => <th key={role} className="p-3 text-center">{role === 'landlord' ? 'Landlord / Landlady' : role}</th>)}</tr></thead>
            <tbody>{rows.map(row => <tr key={row.permission_name} className="border-b border-[#702f4318] align-top">
              <th className="p-3 font-medium text-[#34252a]"><span className="block text-burgundy">{row.description}</span><code className="mt-1 block text-xs font-normal text-[#806f72]">{row.permission_name}</code>              {['payments.view.any', 'reports.system', 'payment.receipts.view'].includes(row.permission_name) && <span className="mt-1 block text-xs font-normal text-red-700">Administrator access is disabled to protect tenant financial data.</span>}</th>
              {roles.map(role => {
                const checked = currentRoles(row).includes(role)
                return <td key={role} className="p-3 text-center"><input type="checkbox" aria-label={`${row.description}: ${role}`} checked={checked} disabled={isProtected(row, role)} onChange={event => toggle(row, role, event.target.checked)} className="size-4 accent-[#702f43] disabled:opacity-70" /></td>
              })}
            </tr>)}</tbody>
          </table>
        </div>
        <div className="mt-4 flex justify-end"><Button disabled={saving || !Object.keys(changes).length} onClick={save}>{saving ? 'Saving…' : 'Save changes'}</Button></div>
      </> : !permissions.error && <p className="rounded-xl bg-cream/60 p-4 text-sm text-[#806f72]">No application permissions are available.</p>}
    </Panel>
  </div>
}

export function AdminSettingsPage() {
  const { data, error, loading, reload } = useApiResource('/admin/settings')
  const [form, setForm] = useState({ system_name: 'RentFlow', support_email: '', default_rent_due_day: 1, reminder_lead_days: 1, landlord_inactivity_warning_years: 1, landlord_inactivity_grace_days: 30, landlord_inactivity_deactivation_enabled: false })
  const [failure, setFailure] = useState('')
  const [fieldErrors, setFieldErrors] = useState({})
  const [success, setSuccess] = useState('')
  const [saving, setSaving] = useState(false)
  const [resettingDate, setResettingDate] = useState(false)

  useEffect(() => {
    if (data?.settings) queueMicrotask(() => setForm(data.settings))
  }, [data])

  async function save(event) {
    event.preventDefault()
    setFailure('')
    setSuccess('')
    setSaving(true)
    try {
      await api('/admin/settings', { method: 'PUT', body: { settings: form } })
      setSuccess('System settings saved.')
      notifySuccess('System settings saved.')
      await reload()
    } catch (err) {
      setFieldErrors(err.errors || {})
      setFailure(getFormErrorSummary(err, [
        'settings.system_name',
        'settings.support_email',
        'settings.default_rent_due_day',
        'settings.reminder_lead_days',
        'settings.landlord_inactivity_warning_years',
        'settings.landlord_inactivity_grace_days',
        'settings.landlord_inactivity_deactivation_enabled',
      ]))
    } finally {
      setSaving(false)
    }
  }

  async function resetSystemDate() {
    setFailure('')
    setSuccess('')
    setResettingDate(true)
    try {
      await api('/admin/settings/system-date/reset', { method: 'POST' })
      setSuccess('System date reset to today. Reminders were synchronized.')
      notifySuccess('System date reset to today.')
      await reload()
    } catch (err) {
      setFailure(err.message)
    } finally {
      setResettingDate(false)
    }
  }

  const update = key => event => {
    setForm(current => ({
      ...current,
      [key]: event.target.type === 'checkbox' ? event.target.checked : event.target.value,
    }))
    setFieldErrors(current => ({ ...current, [`settings.${key}`]: undefined, [key]: undefined }))
  }

  return <div className="space-y-6">
    <div><p className="text-xs font-bold uppercase tracking-[0.2em] text-burgundy">Application configuration</p><h1 className="mt-2 font-display text-3xl text-burgundy">System Settings</h1></div>
    <ErrorText>{failure || error}</ErrorText>
    {success && <p role="status" className="rounded-xl bg-green-50 p-3 text-sm text-green-800">{success}</p>}
    <Panel title="General settings" subtitle="These values are stored in RentFlow system settings.">
      {loading ? <p role="status" className="text-sm text-[#806f72]">Loading system settings…</p> : <form onSubmit={save} className="grid gap-4 sm:grid-cols-2">
        <Field label="System name" name="system_name" error={getFieldError(fieldErrors, 'settings.system_name', 'system_name')} value={form.system_name} onChange={update('system_name')} required maxLength={120} />
        <label className="block text-sm font-medium text-[#4e3b40]">Contact / support email
          <input type="email" aria-invalid={Boolean(getFieldError(fieldErrors, 'settings.support_email', 'support_email'))} value={form.support_email || ''} onChange={update('support_email')} maxLength={255} className={`mt-1.5 w-full rounded-xl border ${getFieldError(fieldErrors, 'settings.support_email', 'support_email') ? 'border-red-600 ring-1 ring-red-200' : 'border-[#702f4330]'} bg-white px-3.5 py-2.5 text-sm text-[#34252a] outline-none focus:border-burgundy focus:ring-2 focus:ring-[#702f4320]`} />
          {getFieldError(fieldErrors, 'settings.support_email', 'support_email') && <span role="alert" className="mt-1 block text-xs text-red-700">{getFieldError(fieldErrors, 'settings.support_email', 'support_email')}</span>}
        </label>
        <Field label="Default rent due day (1–28)" name="default_rent_due_day" error={getFieldError(fieldErrors, 'settings.default_rent_due_day', 'default_rent_due_day')} type="number" min="1" max="28" value={form.default_rent_due_day} onChange={update('default_rent_due_day')} required />
        <Field label="Reminder lead days (0–30)" name="reminder_lead_days" error={getFieldError(fieldErrors, 'settings.reminder_lead_days', 'reminder_lead_days')} type="number" min="0" max="30" value={form.reminder_lead_days} onChange={update('reminder_lead_days')} required />
        <Field label="Landlord inactivity warning period (years)" name="landlord_inactivity_warning_years" error={getFieldError(fieldErrors, 'settings.landlord_inactivity_warning_years', 'landlord_inactivity_warning_years')} type="number" min="1" max="10" value={form.landlord_inactivity_warning_years} onChange={update('landlord_inactivity_warning_years')} required />
        <Field label="Landlord inactivity grace period (days)" name="landlord_inactivity_grace_days" error={getFieldError(fieldErrors, 'settings.landlord_inactivity_grace_days', 'landlord_inactivity_grace_days')} type="number" min="7" max="90" value={form.landlord_inactivity_grace_days} onChange={update('landlord_inactivity_grace_days')} required />
        <label className="flex items-start gap-3 rounded-xl border border-[#702f4318] bg-cream/40 p-4 text-sm text-[#4e3b40] sm:col-span-2">
          <input type="checkbox" checked={Boolean(form.landlord_inactivity_deactivation_enabled)} onChange={update('landlord_inactivity_deactivation_enabled')} className="mt-0.5 size-4 accent-[#702f43]" />
          <span><strong className="block text-burgundy">Enable automatic landlord deactivation</strong><span className="mt-1 block text-xs text-[#806f72]">When disabled, accounts stay in inactive warning status after the grace period.</span>{getFieldError(fieldErrors, 'settings.landlord_inactivity_deactivation_enabled', 'landlord_inactivity_deactivation_enabled') && <span role="alert" className="mt-1 block text-xs text-red-700">{getFieldError(fieldErrors, 'settings.landlord_inactivity_deactivation_enabled', 'landlord_inactivity_deactivation_enabled')}</span>}</span>
        </label>
        <div className="sm:col-span-2"><Button disabled={saving}>{saving ? 'Saving…' : 'Save settings'}</Button></div>
      </form>}
    </Panel>
    <Panel title="System date" subtitle="The saved date is used for RentFlow schedules and reminder synchronization.">
      <div className="flex flex-wrap items-center justify-between gap-4">
        <p className="text-sm text-[#806f72]">Current RentFlow date<strong className="mt-1 block text-lg text-burgundy">{data?.system_date ? formatDate(data.system_date) : 'Loading…'}</strong></p>
        <Button variant="secondary" onClick={resetSystemDate} disabled={resettingDate || loading}>{resettingDate ? 'Resetting…' : 'Reset to today'}</Button>
      </div>
    </Panel>
    <AdminInactivityTestMode />
  </div>
}

function formatBackupSize(bytes) {
  const size = Number(bytes || 0)
  if (size < 1024) return `${size} B`
  const units = ['KB', 'MB', 'GB', 'TB']
  let value = size / 1024
  let unit = 0
  while (value >= 1024 && unit < units.length - 1) {
    value /= 1024
    unit += 1
  }
  return `${value.toFixed(1)} ${units[unit]}`
}

export function AdminDatabaseBackupsPage() {
  const [page, setPage] = useState(1)
  const { data, loading, error, reload } = useApiResource(`/admin/database-backups?per_page=50&page=${page}`)
  const [failure, setFailure] = useState('')
  const [creating, setCreating] = useState(false)
  const [busyId, setBusyId] = useState(null)
  const [downloadingId, setDownloadingId] = useState(null)
  const rows = data?.data || []

  async function downloadBackup(backup) {
    setFailure('')
    setDownloadingId(backup.id)
    try {
      const blob = await apiBlob(`/admin/database-backups/${backup.id}/download`)
      downloadBlob(blob, backup.filename)
      notifySuccess(`Download started for ${backup.filename}.`)
    } catch (err) {
      setFailure(`Could not download ${backup.filename}: ${err.message}`)
    } finally {
      setDownloadingId(null)
    }
  }

  async function createBackup() {
    setFailure('')
    setCreating(true)
    try {
      await api('/admin/database-backups', { method: 'POST' })
      notifySuccess('Database backup created.')
      if (page !== 1) setPage(1)
      else await reload()
    } catch (err) {
      setFailure(err.message)
    } finally {
      setCreating(false)
    }
  }

  async function deleteBackup(backup) {
    const confirmed = await confirmInApp({
      title: 'Delete database backup?',
      message: `Delete ${backup.filename}? This does not affect the live database.`,
      confirmLabel: 'Delete',
    })
    if (!confirmed) return
    setFailure('')
    setBusyId(backup.id)
    try {
      await api(`/admin/database-backups/${backup.id}`, { method: 'DELETE' })
      notifySuccess('Database backup deleted.')
      await reload()
    } catch (err) {
      setFailure(err.message)
    } finally {
      setBusyId(null)
    }
  }

  async function restoreBackup(backup) {
    const databaseName = data?.database_name
    if (!databaseName) {
      setFailure('The restore database name could not be loaded.')
      return
    }
    const confirmation = await promptInApp({
      title: 'Restore database backup',
      message: `This replaces database contents. An automatic pre-restore backup must succeed first. Type "${databaseName}" to continue.`,
      inputLabel: 'Database name confirmation',
      inputType: 'text',
      confirmLabel: 'Verify and restore',
    })
    if (confirmation == null) return
    setFailure('')
    setBusyId(backup.id)
    try {
      await api(`/admin/database-backups/${backup.id}/restore`, {
        method: 'POST',
        body: { database_name_confirmation: confirmation },
      })
      notifySuccess('Database restore completed.')
      await reload()
    } catch (err) {
      setFailure(err.message)
    } finally {
      setBusyId(null)
    }
  }

  return <div className="space-y-6">
    <div className="flex flex-wrap items-end justify-between gap-3">
      <div><p className="text-xs font-bold uppercase tracking-[0.2em] text-burgundy">Administrator tools</p><h1 className="mt-2 font-display text-3xl text-burgundy">Database Backup &amp; Restore</h1></div>
      <Button onClick={createBackup} disabled={creating}>{creating ? 'Creating backup…' : 'Create backup'}</Button>
    </div>
    <ErrorText>{failure || error}</ErrorText>
    <Panel title="Recorded backups" subtitle={data?.database_name ? `Database: ${data.database_name}. Restores verify SHA-256 and create a pre-restore backup first.` : 'Backups are stored privately and accessible only to administrators.'}>
      {loading ? <p role="status" className="text-sm text-[#806f72]">Loading backups…</p> : rows.length === 0 ? <p className="rounded-xl bg-cream/60 p-4 text-sm text-[#806f72]">No database backups have been created yet.</p> : <div className="overflow-x-auto">
        <table className="w-full min-w-[58rem] border-collapse text-left text-sm">
          <thead><tr className="border-b border-[#702f4330] text-xs uppercase tracking-wide text-[#806f72]"><th className="p-3">Backup</th><th className="p-3">Created by</th><th className="p-3">Created</th><th className="p-3">Size</th><th className="p-3">SHA-256</th><th className="p-3">Status</th><th className="p-3">Actions</th></tr></thead>
          <tbody>{rows.map(backup => <tr key={backup.id} className="border-b border-[#702f4318] align-top">
            <td className="p-3 font-medium text-burgundy">{backup.filename}</td>
            <td className="p-3">{backup.created_by?.name || 'Administrator'}{backup.created_by?.username ? <span className="block text-xs text-[#806f72]">@{backup.created_by.username}</span> : null}</td>
            <td className="p-3">{formatDateTime(backup.created_at)}</td>
            <td className="p-3">{formatBackupSize(backup.size_bytes)}</td>
            <td className="max-w-56 break-all p-3 font-mono text-xs">{backup.sha256}</td>
            <td className="p-3"><span className="capitalize">{backup.status}</span>{backup.failure_reason && <span className="mt-1 block max-w-48 text-xs text-red-700">{backup.failure_reason}</span>}</td>
            <td className="p-3"><div className="flex flex-wrap gap-2">
              {['complete', 'restored'].includes(backup.status) && <Button variant="secondary" className="px-3 py-2 text-xs" disabled={busyId === backup.id || downloadingId === backup.id} onClick={() => downloadBackup(backup)}>{downloadingId === backup.id ? 'Downloading…' : 'Download'}</Button>}
              {['complete', 'restored'].includes(backup.status) && <Button className="px-3 py-2 text-xs" disabled={busyId === backup.id || downloadingId === backup.id} onClick={() => restoreBackup(backup)}>Restore</Button>}
              <Button variant="danger" className="px-3 py-2 text-xs" disabled={busyId === backup.id || downloadingId === backup.id} onClick={() => deleteBackup(backup)}>Delete</Button>
            </div></td>
          </tr>)}</tbody>
        </table>
      </div>}
      {!loading && data?.last_page > 1 && <div className="mt-4 flex flex-wrap items-center justify-between gap-3 text-sm text-[#806f72]">
        <span>Page {data.current_page} of {data.last_page} · {data.total} backups</span>
        <div className="flex gap-2"><Button variant="secondary" disabled={page <= 1} onClick={() => setPage(current => current - 1)}>Previous</Button><Button variant="secondary" disabled={page >= data.last_page} onClick={() => setPage(current => current + 1)}>Next</Button></div>
      </div>}
    </Panel>
  </div>
}

