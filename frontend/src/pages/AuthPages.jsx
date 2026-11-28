import { useEffect, useRef, useState } from 'react'
import { Link, Navigate, useNavigate, useSearchParams } from 'react-router-dom'
import useAuth from '../app/useAuth.js'
import { api } from '../services/api.js'
import Button from '../components/ui/Button.jsx'
import Field from '../components/ui/Field.jsx'
import Panel from '../components/ui/Panel.jsx'
import { notifySuccess } from '../components/ui/toastActions.js'
import { getFieldError, getFormErrorSummary } from '../utils/formErrors.js'

function AuthFrame({ title, subtitle, children, className = '' }) {
  const isRegisterChoice = className.includes('rf-register-shell')
  return <main className={`grid min-h-svh place-items-center bg-cream ${isRegisterChoice ? 'px-4 py-8 sm:px-6 sm:py-12' : 'px-5 py-10'} ${className}`}>
    <div className="w-full max-w-lg">
      <Link to="/login" className={`${isRegisterChoice ? 'rf-register-brand mb-6 w-full rounded-2xl px-5 py-4 text-white shadow-lg shadow-[#702f4320] transition-opacity hover:opacity-95' : 'mb-5 text-burgundy'} inline-flex items-center gap-3`}><img src="/image/rentflow-logo.png" alt="RentFlow" className={`${isRegisterChoice ? 'rounded-xl bg-white p-1.5' : 'rounded-xl'} h-12 w-12 object-contain`} /><span><strong className={`block font-display text-2xl ${isRegisterChoice ? 'leading-tight' : ''}`}>RentFlow</strong><small className={`text-xs ${isRegisterChoice ? 'tracking-wide text-white/75' : 'text-[#806f72]'}`}>Rent Smart. Live Better.</small></span><span className="ml-auto hidden text-xs font-medium tracking-wide text-white/65 sm:block">A better way to rent</span></Link>
      <Panel title={title} subtitle={subtitle} className={isRegisterChoice ? 'rf-register-panel rounded-[1.75rem] border-[#d8a0a85c] p-6 shadow-[0_24px_70px_rgba(76,31,48,0.12)] sm:p-8' : ''}>{children}</Panel>
    </div>
  </main>
}

function ErrorNotice({ error }) {
  if (!error) return null
  return <div role="alert" className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{error}</div>
}

const tenantRegistrationFields = ['invitation_code', 'full_name', 'gender', 'contact_number', 'address', 'emergency_contact_name', 'emergency_contact_number', 'username', 'email', 'password', 'password_confirmation']
const tenantRegistrationErrorSummary = 'Please correct the highlighted fields. The details must match the ones your landlord entered.'
const rememberedIdentifierKey = 'rentflow.rememberedIdentifier'

function getRememberedIdentifier() {
  try {
    return window.localStorage.getItem(rememberedIdentifierKey) || ''
  } catch {
    return ''
  }
}

function saveRememberedIdentifier(identifier, remember) {
  try {
    if (remember) window.localStorage.setItem(rememberedIdentifierKey, identifier.trim())
    else window.localStorage.removeItem(rememberedIdentifierKey)
  } catch {
    // Login should still work when browser storage is unavailable.
  }
}

export function RegisterChoicePage() {
  return <AuthFrame className="rf-register-shell" title="Create your RentFlow account" subtitle="Choose the account type you need to get started.">
    <div className="grid gap-3 sm:grid-cols-2">
      <Link aria-label="Register as a Landlord or Landlady" className="group flex min-h-44 min-w-0 flex-col rounded-2xl border border-[#c78291] bg-[#efd6d8] p-5 transition duration-200 hover:-translate-y-0.5 hover:border-burgundy hover:bg-[#f2dfe0] hover:shadow-lg hover:shadow-[#702f4318] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-burgundy" to="/register/landlord">
        <span className="mb-5 grid h-11 w-11 place-items-center rounded-xl bg-white/75 text-burgundy shadow-sm transition group-hover:bg-white"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" className="h-5 w-5" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" d="M3 10.5 12 4l9 6.5M5.5 9.5v10h13v-10M9 19.5v-6h6v6M8 10h.01M16 10h.01" /></svg></span>
        <strong className="text-base font-semibold text-burgundy">Landlord / Landlady</strong><span className="mt-2 text-sm leading-6 text-[#806f72]">Register directly and start managing your properties.</span><span className="mt-auto pt-4 text-xs font-semibold text-burgundy">Continue <span aria-hidden="true">→</span></span>
      </Link>
      <Link aria-label="Register as a Tenant" className="group flex min-h-44 min-w-0 flex-col rounded-2xl border border-[#e7d3b5] bg-[#f5ebdd] p-5 transition duration-200 hover:-translate-y-0.5 hover:border-[#b8828e] hover:bg-[#f8f0e6] hover:shadow-lg hover:shadow-[#702f4312] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-burgundy" to="/register/tenant">
        <span className="mb-5 grid h-11 w-11 place-items-center rounded-xl bg-[#d8a0a866] text-burgundy shadow-sm transition group-hover:bg-[#d8a0a8a0]"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" className="h-5 w-5" aria-hidden="true"><circle cx="12" cy="8" r="3.2"/><path strokeLinecap="round" strokeLinejoin="round" d="M5.5 20c.5-3.4 2.8-5.2 6.5-5.2s6 1.8 6.5 5.2"/></svg></span>
        <strong className="text-base font-semibold text-burgundy">Tenant</strong><span className="mt-2 text-sm leading-6 text-[#806f72]">Register using your landlord’s one-time invitation code.</span><span className="mt-auto pt-4 text-xs font-semibold text-burgundy">Continue <span aria-hidden="true">→</span></span>
      </Link>
    </div>
    <p className="mt-7 border-t border-[#702f4318] pt-5 text-center text-sm text-[#806f72]">Already registered? <Link className="font-semibold text-burgundy underline underline-offset-4 hover:text-[#8c4d60] focus-visible:rounded-sm focus-visible:outline-2 focus-visible:outline-burgundy" to="/login">Log in</Link></p>
  </AuthFrame>
}

export function LoginPage() {
  const navigate = useNavigate()
  const { setUser } = useAuth()
  const [form, setForm] = useState(() => ({ identifier: getRememberedIdentifier(), password: '', remember: false }))
  const [error, setError] = useState('')
  const [fieldErrors, setFieldErrors] = useState({})
  const [showReactivation, setShowReactivation] = useState(false)
  const [busy, setBusy] = useState(false)

  async function submit(event) {
    event.preventDefault(); setError(''); setFieldErrors({}); if (!form.identifier.trim()) { setFieldErrors({ identifier: 'Please enter your username or email.' }); return } if (!form.password) { setFieldErrors({ password: 'Please enter your password.' }); return } setBusy(true)
    try {
      const result = await api('/auth/login', { method: 'POST', body: form })
      saveRememberedIdentifier(form.identifier, form.remember)
      setUser(result.user)
      notifySuccess('Logged in successfully.')
      navigate(result.redirect, { replace: true })
    } catch (failure) {
      const identifierError = failure.errors?.identifier?.[0]
      setShowReactivation(identifierError === 'This landlord account was deactivated due to inactivity. Use the reactivation link to restore access.')
      setFieldErrors(failure.errors || {})
      setError(getFormErrorSummary(failure, ['identifier', 'password']))
    } finally { setBusy(false) }
  }

  return <main className="rf-login-shell grid min-h-svh place-items-center px-4 py-8 sm:px-6">
    <section className="rf-login-card grid w-full max-w-5xl overflow-hidden rounded-[2rem] bg-white shadow-2xl shadow-[#4c1f3020] md:grid-cols-[0.95fr_1.05fr]">
      <div className="rf-login-brand relative hidden min-h-[590px] flex-col justify-between overflow-hidden p-10 text-white md:flex lg:p-14">
        <div className="absolute inset-0 bg-gradient-to-br from-[#702f43] via-[#804255] to-[#a66d79]" />
        <div className="rf-login-orb rf-login-orb-one" /><div className="rf-login-orb rf-login-orb-two" />
        <div className="relative z-10 flex items-center gap-3"><img src="/image/rentflow-logo.png" alt="" className="h-12 w-12 rounded-2xl bg-white/95 p-1 object-contain" /><span className="font-display text-2xl font-semibold">RentFlow</span></div>
        <div className="relative z-10 max-w-sm"><p className="text-xs font-bold uppercase tracking-[0.24em] text-white/70">A better way to rent</p><h1 className="mt-4 font-display text-4xl leading-tight lg:text-5xl">More than a room, it&apos;s a place to call home.</h1></div>
        <p className="relative z-10 text-sm text-white/65">Rent Smart. Live Better.</p>
      </div>
      <div className="flex items-center justify-center px-6 py-10 sm:px-12 lg:px-14">
        <div className="w-full max-w-md">
          <Link to="/login" className="mb-8 inline-flex items-center gap-3 text-burgundy md:hidden"><img src="/image/rentflow-logo.png" alt="" className="h-10 w-10 rounded-xl object-contain" /><strong className="font-display text-2xl">RentFlow</strong></Link>
          <div className="mb-8"><p className="text-xs font-bold uppercase tracking-[0.2em] text-[#a66d79]">Welcome back</p><h2 className="mt-2 font-display text-4xl text-burgundy">Log in</h2><p className="mt-2 text-sm leading-6 text-[#806f72]">Sign in with your username or email and password.</p></div>
          <form className="space-y-5" onSubmit={submit}>
            <ErrorNotice error={error} />
            <Field label="Username or email" name="identifier" error={getFieldError(fieldErrors, 'identifier')} autoComplete="username" placeholder="Enter your username or email" value={form.identifier} onChange={(e) => setForm({ ...form, identifier: e.target.value })} />
            {showReactivation && <p className="-mt-3 text-sm text-burgundy"><Link className="font-semibold underline underline-offset-4" to="/request-reactivation">Reactivate my account</Link></p>}
            <Field label="Password" name="password" error={getFieldError(fieldErrors, 'password')} type="password" autoComplete="current-password" placeholder="Enter your password" value={form.password} onChange={(e) => setForm({ ...form, password: e.target.value })} />
            <div className="flex items-center justify-between gap-3"><label className="flex items-center gap-2 text-sm text-[#6e5c60]"><input className="accent-[#702f43]" type="checkbox" checked={form.remember} onChange={(e) => setForm({ ...form, remember: e.target.checked })} /> Remember me</label><Link className="text-sm font-semibold text-burgundy underline underline-offset-4" to="/forgot-password">Forgot password?</Link></div>
            <p className="-mt-4 text-xs leading-5 text-[#806f72]">Keeps you signed in on this device. Use only on your own device.</p>
            <Button className="w-full py-3" disabled={busy}>{busy ? 'Signing in…' : 'Log in'}</Button>
          </form>
          <p className="mt-7 text-center text-sm text-[#806f72]">New to RentFlow? <Link className="font-semibold text-burgundy underline underline-offset-4" to="/register">Get started</Link></p>
          <p className="mt-3 text-center text-xs leading-5 text-[#9a898d]">Tenant accounts are created with a valid invitation from a landlord.</p>
        </div>
      </div>
    </section>
  </main>
}

export function ForgotPasswordPage() {
  const [identifier, setIdentifier] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [fieldErrors, setFieldErrors] = useState({})
  const [sent, setSent] = useState(false)

  async function submit(event) {
    event.preventDefault()
    setError('')
    setBusy(true)
    try {
      const result = await api('/forgot-password', { method: 'POST', body: { identifier } })
      setSent(true)
      setError('')
      return result
    } catch (failure) {
      setFieldErrors(failure.errors || {})
      setError(getFormErrorSummary(failure, ['identifier']))
    } finally {
      setBusy(false)
    }
  }

  return <AuthFrame title="Forgot password?" subtitle="Enter your username or email and, if it matches an active account, we’ll send a reset link.">
    {sent ? <div role="status" className="space-y-4"><p className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">If an active account matches that information, a password reset link will be sent.</p><Link className="inline-block text-sm font-semibold text-burgundy underline underline-offset-4" to="/login">Return to login</Link></div> : <form className="space-y-4" onSubmit={submit}>
      <ErrorNotice error={error} />
      <Field label="Username or email" name="identifier" error={getFieldError(fieldErrors, 'identifier')} autoComplete="username" value={identifier} onChange={event => { setIdentifier(event.target.value); setFieldErrors(current => ({ ...current, identifier: undefined })) }} required maxLength={255} />
      <Button className="w-full" disabled={busy}>{busy ? 'Sending…' : 'Send reset link'}</Button>
      <p className="text-center text-sm text-[#806f72]"><Link className="font-semibold text-burgundy underline underline-offset-4" to="/login">Return to login</Link></p>
    </form>}
  </AuthFrame>
}

export function ResetPasswordPage() {
  const [searchParams] = useSearchParams()
  const navigate = useNavigate()
  const [form, setForm] = useState({ password: '', password_confirmation: '' })
  const [error, setError] = useState('')
  const [fieldErrors, setFieldErrors] = useState({})
  const [busy, setBusy] = useState(false)
  const token = searchParams.get('token') || ''
  const email = searchParams.get('email') || ''

  async function submit(event) {
    event.preventDefault()
    setError('')
    setBusy(true)
    try {
      await api('/reset-password', { method: 'POST', body: { ...form, token, email } })
      notifySuccess('Password reset successfully. Log in with your new password.', true)
      navigate('/login', { replace: true })
    } catch (failure) {
      setFieldErrors(failure.errors || {})
      setError(getFormErrorSummary(failure, ['password', 'password_confirmation']))
    } finally {
      setBusy(false)
    }
  }

  return <AuthFrame title="Choose a new password" subtitle="Your reset link is valid for 60 minutes and can only be used once.">
    {!token || !email ? <div role="alert" className="space-y-4"><ErrorNotice error="This password reset link is incomplete. Request a new one." /><Link className="inline-block text-sm font-semibold text-burgundy underline underline-offset-4" to="/forgot-password">Request a reset link</Link></div> : <form className="space-y-4" onSubmit={submit}>
      <ErrorNotice error={error} />
      <Field label="New password" name="password" error={getFieldError(fieldErrors, 'password')} type="password" autoComplete="new-password" minLength={10} maxLength={128} value={form.password} onChange={event => setForm(current => ({ ...current, password: event.target.value }))} required />
      <Field label="Confirm new password" name="password_confirmation" error={getFieldError(fieldErrors, 'password_confirmation')} type="password" autoComplete="new-password" minLength={10} maxLength={128} value={form.password_confirmation} onChange={event => setForm(current => ({ ...current, password_confirmation: event.target.value }))} required />
      <Button className="w-full" disabled={busy}>{busy ? 'Resetting password…' : 'Reset password'}</Button>
    </form>}
  </AuthFrame>
}

export function RequestLandlordReactivationPage() {
  const [identifier, setIdentifier] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [sent, setSent] = useState(false)

  async function submit(event) {
    event.preventDefault()
    setError('')
    setBusy(true)
    try {
      await api('/landlord-inactivity/recovery-request', { method: 'POST', body: { identifier } })
      setSent(true)
    } catch (failure) {
      setError(getFormErrorSummary(failure, []))
    } finally {
      setBusy(false)
    }
  }

  return <AuthFrame title="Reactivate your account" subtitle="Enter your username or email. If the account is eligible, RentFlow will send a secure reactivation link.">
    {sent ? <div role="status" className="space-y-4"><p className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">If an eligible account matches that information, a reactivation link will be sent.</p><Link className="inline-block text-sm font-semibold text-burgundy underline underline-offset-4" to="/login">Return to login</Link></div> : <form className="space-y-4" onSubmit={submit}>
      <ErrorNotice error={error} />
      <Field label="Username or email" autoComplete="username" value={identifier} onChange={event => setIdentifier(event.target.value)} required maxLength={255} />
      <Button className="w-full" disabled={busy}>{busy ? 'Sending…' : 'Send reactivation link'}</Button>
      <p className="text-center text-sm text-[#806f72]"><Link className="font-semibold text-burgundy underline underline-offset-4" to="/login">Return to login</Link></p>
    </form>}
  </AuthFrame>
}

export function ReactivateLandlordPage() {
  const [searchParams] = useSearchParams()
  const navigate = useNavigate()
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [completed, setCompleted] = useState(false)
  const token = searchParams.get('token') || ''
  const email = searchParams.get('email') || ''

  async function submit(event) {
    event.preventDefault()
    setError('')
    setBusy(true)
    try {
      await api('/landlord-inactivity/recover', { method: 'POST', body: { token, email } })
      setCompleted(true)
      notifySuccess('Your account has been reactivated. You can now sign in.', true)
      navigate('/login', { replace: true })
    } catch (failure) {
      setError(getFormErrorSummary(failure, []))
    } finally {
      setBusy(false)
    }
  }

  return <AuthFrame title="Reactivate your account" subtitle="This secure link can only be used once and expires after 24 hours.">
    {!token || !email ? <div role="alert" className="space-y-4"><ErrorNotice error="This reactivation link is incomplete. Request a new one." /><Link className="inline-block text-sm font-semibold text-burgundy underline underline-offset-4" to="/request-reactivation">Request a new link</Link></div> : completed ? <p role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">Your account is active. You can now sign in.</p> : <form className="space-y-4" onSubmit={submit}>
      <ErrorNotice error={error} />
      <Button className="w-full" disabled={busy}>{busy ? 'Reactivating…' : 'Reactivate account'}</Button>
      <p className="text-center text-sm text-[#806f72]"><Link className="font-semibold text-burgundy underline underline-offset-4" to="/login">Return to login</Link></p>
    </form>}
  </AuthFrame>
}

export function ForcePasswordChangePage() {
  const navigate = useNavigate()
  const { user, setUser, loading } = useAuth()
  const [form, setForm] = useState({ current_password: '', password: '', password_confirmation: '' })
  const [error, setError] = useState('')
  const [fieldErrors, setFieldErrors] = useState({})
  const [busy, setBusy] = useState(false)

  async function submit(event) {
    event.preventDefault()
    setError('')
    setBusy(true)
    try {
      await api('/profile/password', { method: 'PATCH', body: form })
      setUser(null)
      notifySuccess('Password changed. Sign in with your new password.', true)
      navigate('/login', { replace: true })
    } catch (failure) {
      setFieldErrors(failure.errors || {})
      setError(getFormErrorSummary(failure, ['current_password', 'password', 'password_confirmation']))
    } finally {
      setBusy(false)
    }
  }

  if (loading) return <div className="grid min-h-svh place-items-center text-sm text-burgundy">Loading your RentFlow account…</div>
  if (!user) return <Navigate to="/login" replace />
  if (!user.must_change_password) {
    const destination = user.role === 'administrator' ? '/admin' : user.role === 'landlord' ? '/landlord' : '/tenant'
    return <Navigate to={destination} replace />
  }

  return <AuthFrame title="Change your temporary password" subtitle="For your security, choose a new password before continuing.">
    <form className="space-y-4" onSubmit={submit}>
      <ErrorNotice error={error} />
      <Field label="Temporary password" name="current_password" error={getFieldError(fieldErrors, 'current_password')} type="password" autoComplete="current-password" value={form.current_password} onChange={event => setForm(current => ({ ...current, current_password: event.target.value }))} required />
      <Field label="New password" name="password" error={getFieldError(fieldErrors, 'password')} type="password" autoComplete="new-password" minLength={10} maxLength={128} value={form.password} onChange={event => setForm(current => ({ ...current, password: event.target.value }))} required />
      <Field label="Confirm new password" name="password_confirmation" error={getFieldError(fieldErrors, 'password_confirmation')} type="password" autoComplete="new-password" minLength={10} maxLength={128} value={form.password_confirmation} onChange={event => setForm(current => ({ ...current, password_confirmation: event.target.value }))} required />
      <Button className="w-full" disabled={busy}>{busy ? 'Updating password…' : 'Set new password'}</Button>
    </form>
  </AuthFrame>
}

export function LandlordRegistrationPage() {
  const navigate = useNavigate(); const { setUser } = useAuth()
  const [form, setForm] = useState({ full_name: '', gender: 'Female', contact_number: '', username: '', email: '', password: '', password_confirmation: '' })
  const [error, setError] = useState(''); const [fieldErrors, setFieldErrors] = useState({}); const [busy, setBusy] = useState(false)
  const set = (key) => (event) => { setForm(current => ({ ...current, [key]: ['contact_number', 'emergency_contact_number'].includes(key) ? event.target.value.replace(/\D/g, '').slice(0, 11) : event.target.value })); setFieldErrors(current => ({ ...current, [key]: undefined })) }
  async function submit(event) {
    event.preventDefault(); setError(''); setBusy(true)
    try { const result = await api('/auth/register/landlord', { method: 'POST', body: form }); setUser(result.user); notifySuccess('Registered successfully.'); navigate(result.redirect, { replace: true }) }
    catch (failure) { setFieldErrors(failure.errors || {}); setError(getFormErrorSummary(failure, ['full_name', 'gender', 'contact_number', 'username', 'email', 'password', 'password_confirmation'])) } finally { setBusy(false) }
  }
  return <AuthFrame title="Landlord registration" subtitle="Your account is active as soon as registration succeeds. No administrator approval or email verification is required.">
    <form onSubmit={submit} className="grid gap-4 sm:grid-cols-2">
      <div className="sm:col-span-2"><ErrorNotice error={error} /></div>
      <Field label="Full name" name="full_name" error={getFieldError(fieldErrors, 'full_name')} value={form.full_name} onChange={set('full_name')} required autoComplete="name" />
      <Field label="Gender" name="gender" error={getFieldError(fieldErrors, 'gender')} as="select" value={form.gender} onChange={set('gender')} options={[{ value: 'Female', label: 'Female' }, { value: 'Male', label: 'Male' }]} required />
      <Field label="Contact Number" name="contact_number" placeholder="Contact Number" error={getFieldError(fieldErrors, 'contact_number')} type="tel" inputMode="numeric" pattern="[0-9]{11}" maxLength={11} value={form.contact_number} onChange={set('contact_number')} required autoComplete="tel" />
      <Field label="Username" name="username" error={getFieldError(fieldErrors, 'username')} value={form.username} onChange={set('username')} autoComplete="username" required />
      <div className="sm:col-span-2"><Field label="Email address" name="email" error={getFieldError(fieldErrors, 'email')} type="email" value={form.email} onChange={set('email')} autoComplete="email" required /></div>
      <Field label="Password (10 characters minimum)" name="password" error={getFieldError(fieldErrors, 'password')} type="password" value={form.password} onChange={set('password')} required autoComplete="new-password" minLength={10} />
      <Field label="Confirm password" name="password_confirmation" error={getFieldError(fieldErrors, 'password_confirmation')} type="password" value={form.password_confirmation} onChange={set('password_confirmation')} required autoComplete="new-password" minLength={10} />
      <div className="sm:col-span-2"><Button className="w-full" disabled={busy}>{busy ? 'Creating account…' : 'Create landlord account'}</Button></div>
    </form>
    <p className="mt-4 text-sm text-[#806f72]">Already have an account? <Link className="font-semibold text-burgundy underline" to="/login">Log in</Link></p>
  </AuthFrame>
}

export function TenantRegistrationPage() {
  const navigate = useNavigate(); const { setUser } = useAuth()
  const formRef = useRef(null)
  const [form, setForm] = useState({ invitation_code: '', full_name: '', gender: 'Female', contact_number: '', address: '', emergency_contact_name: '', emergency_contact_number: '', username: '', email: '', password: '', password_confirmation: '' })
  const [error, setError] = useState(''); const [success, setSuccess] = useState(''); const [fieldErrors, setFieldErrors] = useState({}); const [busy, setBusy] = useState(false); const [checkingInvitation, setCheckingInvitation] = useState(false); const [invitationReady, setInvitationReady] = useState(false)
  useEffect(() => {
    const firstError = tenantRegistrationFields.find(field => getFieldError(fieldErrors, field))
    const control = Array.from(formRef.current?.elements || []).find(element => element.name === firstError)
    if (control) {
      control.scrollIntoView?.({ behavior: 'smooth', block: 'center' })
      control.focus({ preventScroll: true })
    }
  }, [fieldErrors])
  const set = (key) => (event) => { const value = ['contact_number', 'emergency_contact_number'].includes(key) ? event.target.value.replace(/\D/g, '').slice(0, 11) : event.target.value; setForm(current => ({ ...current, [key]: value })); setFieldErrors(current => ({ ...current, [key]: undefined })); setError(''); if (key === 'password' || key === 'password_confirmation') setFieldErrors(current => ({ ...current, password: undefined, password_confirmation: undefined })) }
  async function checkInvitation() { setError(''); setSuccess(''); setFieldErrors(current => ({ ...current, invitation_code: undefined })); setInvitationReady(false); setCheckingInvitation(true); try { const result = await api('/auth/invitation/validate', { method: 'POST', body: { invitation_code: form.invitation_code } }); setInvitationReady(true); setSuccess(result.message) } catch (failure) { setFieldErrors(failure.errors || { invitation_code: [failure.message] }); setError(getFormErrorSummary(failure, ['invitation_code'])) } finally { setCheckingInvitation(false) } }
  async function submit(event) {
    event.preventDefault(); setError(''); setFieldErrors({})
    const errors = {}
    if (!form.full_name.trim()) errors.full_name = ['Please enter your full name.']
    if (!form.username.trim()) errors.username = ['Please enter a username.']
    if (!/^[^@\s]+@gmail\.com$/i.test(form.email)) errors.email = ['Please enter a valid Gmail address.']
    if (!form.password) errors.password = ['Please enter a password.']
    else if (form.password.length < 10 || form.password.length > 128) errors.password = ['Password must be between 10 and 128 characters.']
    else if (form.password !== form.password_confirmation) errors.password_confirmation = ['Passwords do not match.']
    if (!form.invitation_code) errors.invitation_code = ['Please enter your invitation code.']
    else if (!invitationReady) errors.invitation_code = ['Incorrect invitation code.']
    if (!/^\d{11}$/.test(form.contact_number)) errors.contact_number = ['Please enter a valid contact number.']
    if (!form.address.trim()) errors.address = ['Please enter your address.']
    if (!form.emergency_contact_name.trim()) errors.emergency_contact_name = ['Please enter an emergency contact name.']
    if (!/^\d{11}$/.test(form.emergency_contact_number)) errors.emergency_contact_number = ['Please enter a valid contact number.']
    if (Object.keys(errors).length) { setFieldErrors(errors); setError(tenantRegistrationErrorSummary); return }
    setBusy(true)
    try { const result = await api('/auth/register/tenant', { method: 'POST', body: form }); setUser(result.user); notifySuccess('Registered successfully.'); navigate(result.redirect, { replace: true }) }
    catch (failure) { setFieldErrors(failure.errors || {}); setError(getFormErrorSummary(failure, tenantRegistrationFields, tenantRegistrationErrorSummary, true)) } finally { setBusy(false) }
  }
  return <AuthFrame title="Tenant registration" subtitle="Enter your invitation code and the details provided by your landlord. The code can be used once and remains valid until used or revoked.">
    <form ref={formRef} noValidate onSubmit={submit} className="space-y-4">
      <ErrorNotice error={error} />
      <div className="grid gap-2 sm:grid-cols-[1fr_auto]"><Field label="Five-character invitation code" name="invitation_code" error={getFieldError(fieldErrors, 'invitation_code')} value={form.invitation_code} onChange={event => { const value = event.target.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 5); setForm(current => ({ ...current, invitation_code: value })); setFieldErrors(current => ({ ...current, invitation_code: undefined })); setInvitationReady(false); setSuccess(''); setError('') }} required autoComplete="one-time-code" maxLength={5} minLength={5} pattern="[A-Z0-9]{5}" /><Button type="button" variant="secondary" className="mt-6" disabled={checkingInvitation || form.invitation_code.length !== 5} onClick={checkInvitation}>{checkingInvitation ? 'Checking…' : 'Validate Code'}</Button></div>
      {success && <p role="status" className="text-sm text-green-800">{success}</p>}
      <Field label="Full name" name="full_name" error={getFieldError(fieldErrors, 'full_name')} value={form.full_name} onChange={set('full_name')} required />
      <div className="grid gap-4 sm:grid-cols-2"><Field label="Gender" name="gender" error={getFieldError(fieldErrors, 'gender')} as="select" value={form.gender} onChange={set('gender')} options={[{ value: 'Female', label: 'Female' }, { value: 'Male', label: 'Male' }]} required /><Field label="Contact Number" name="contact_number" placeholder="Contact Number" error={getFieldError(fieldErrors, 'contact_number')} type="tel" inputMode="numeric" pattern="[0-9]{11}" maxLength={11} value={form.contact_number} onChange={set('contact_number')} required /></div>
      <Field label="Address" name="address" error={getFieldError(fieldErrors, 'address')} value={form.address} onChange={set('address')} required />
      <div className="grid gap-4 sm:grid-cols-2"><Field label="Emergency contact name" name="emergency_contact_name" error={getFieldError(fieldErrors, 'emergency_contact_name')} value={form.emergency_contact_name} onChange={set('emergency_contact_name')} required /><Field label="Emergency Contact Number" name="emergency_contact_number" placeholder="Contact Number" error={getFieldError(fieldErrors, 'emergency_contact_number')} type="tel" inputMode="numeric" pattern="[0-9]{11}" maxLength={11} value={form.emergency_contact_number} onChange={set('emergency_contact_number')} required /></div>
      <Field label="Username" name="username" error={getFieldError(fieldErrors, 'username')} value={form.username} onChange={set('username')} autoComplete="username" required />
      <Field label="Email address" name="email" error={getFieldError(fieldErrors, 'email')} type="email" value={form.email} onChange={set('email')} autoComplete="email" required />
      <div className="grid gap-4 sm:grid-cols-2"><Field label="Password (10 characters minimum)" name="password" error={getFieldError(fieldErrors, 'password')} type="password" value={form.password} onChange={set('password')} required autoComplete="new-password" minLength={10} /><Field label="Confirm password" name="password_confirmation" error={getFieldError(fieldErrors, 'password_confirmation')} type="password" value={form.password_confirmation} onChange={set('password_confirmation')} required autoComplete="new-password" minLength={10} /></div>
      <Button className="w-full" disabled={busy}>{busy ? 'Registering…' : 'Register and view rental'}</Button>
    </form>
    <p className="mt-4 text-sm text-[#806f72]">Contact your landlord if any registration detail needs correction.</p>
    <p className="mt-2 text-sm text-[#806f72]">Need an invitation? Contact your landlord. <Link className="font-semibold text-burgundy underline" to="/login">Log in</Link></p>
  </AuthFrame>
}
