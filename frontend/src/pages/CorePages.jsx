import { useState } from 'react'
import Button from '../components/ui/Button.jsx'
import { useRef } from 'react'
import { useEffect } from 'react'
import DataTable from '../components/ui/DataTable.jsx'
import Field from '../components/ui/Field.jsx'
import Panel from '../components/ui/Panel.jsx'
import useApiResource from '../hooks/useApiResource.js'
import useBackgroundRefresh from '../hooks/useBackgroundRefresh.js'
import { api, upload } from '../services/api.js'
import useAuth from '../app/useAuth.js'
import { Link, useNavigate } from 'react-router-dom'
import { formatDate, formatDateTime, formatPeso } from '../utils/formatters.js'
import { buildSystemDateRequestBody, formatCalendarDate, parseDateOnly } from '../utils/calendarDates.js'
import ConfirmDialog from '../components/ui/ConfirmDialog.jsx'
import { confirmInApp, notifyNeutral, notifySuccess, promptInApp } from '../components/ui/toastActions.js'
import { printSelectedDocument, saveReportPdf } from '../utils/reportExport.js'
import { createPaymentReceiptDocument, createSettlementStatementDocument, createTenantRegistrationDocument, userDocumentContext } from '../utils/reportDocuments.js'
import AuthenticatedFileButton from '../components/ui/AuthenticatedFileButton.jsx'
import { getFieldError, getFormErrorSummary } from '../utils/formErrors.js'

const err = (value) => value && <p role="alert" className="rounded-xl bg-red-50 p-3 text-sm text-red-800">{value}</p>
const money = formatPeso
function todayInManila() {
  const parts = new Intl.DateTimeFormat('en-US', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date())
  const values = Object.fromEntries(parts.map(part => [part.type, part.value]))
  return `${values.year}-${values.month}-${values.day}`
}
function TenantAdvanceDepositStatus({ rental, category, label, due }) {
  const entries = rental.advance_deposit_payment_status?.[category] || []
  const pending = entries.filter(item => item.status === 'pending_verification')
  const rejected = entries.filter(item => item.status === 'rejected')
  return <div className="space-y-1">
    {Number(due) > 0 && <p>{label}: {money(due)} due{pending.length > 0 ? ' until verified' : ''}</p>}
    {pending.map(item => <p key={`pending-${item.payment_id}`} role="status" className="text-sm text-amber-900">Payment submitted - waiting for landlord verification: {money(item.amount)} · {formatDate(item.paid_at)}</p>)}
    {Number(due) > 0 && rejected.map(item => <p key={`rejected-${item.payment_id}`} role="status" className="text-sm text-red-800">Payment rejected: {money(item.amount)} · {formatDate(item.paid_at)}. Due again: {money(due)}.</p>)}
  </div>
}

export function RoomsPage() {
  const [search, setSearch] = useState('')
  const params = new URLSearchParams({ per_page: '100' }); if (search.trim()) params.set('q', search.trim())
  const resource = useApiResource(`/landlord/rooms?${params}`)
  const blank = { room_number: '', room_type: 'single', monthly_rent: '' }
  const [form, setForm] = useState(blank)
  const [editing, setEditing] = useState(null)
  const [error, setError] = useState('')
  const [fieldErrors, setFieldErrors] = useState({})
  const [message, setMessage] = useState('')
  async function submit(event) {
    event.preventDefault(); setError(''); setFieldErrors({})
    if (!/^[1-9]\d*$/.test(String(form.monthly_rent))) { setError('Monthly rent must be a whole peso amount greater than zero.'); return }
    try { await api(editing ? `/landlord/rooms/${editing.id}` : '/landlord/rooms', { method: editing ? 'PATCH' : 'POST', body: form }); setMessage(editing ? 'Room updated.' : 'Room added.'); setEditing(null); setForm(blank); await resource.reload() } catch (failure) { setFieldErrors(failure.errors || {}); setError(getFormErrorSummary(failure, ['room_number', 'room_type', 'monthly_rent'])) }
  }
  async function status(room, action) {
    setError('')
    try {
      if (action === 'delete') { if (!await confirmInApp({ title: 'Archive Room', message: `Archive Room ${room.room_number}? Rental and payment history will be preserved.`, confirmLabel: 'Delete' })) return; await api(`/landlord/rooms/${room.id}/archive`, { method: 'POST' }) }
      else if (action === 'restore') await api(`/landlord/rooms/${room.id}/restore`, { method: 'POST' })
      else if (action === 'edit') { setEditing(room); setForm({ room_number: room.room_number, room_type: room.room_type, monthly_rent: String(Math.round(Number(room.monthly_rent))) }); return }
      else { const next = action === 'available' ? 'available' : 'under_maintenance'; if (next === 'available' && !await confirmInApp({ title: 'Mark Room Available', message: 'Confirm that this room is ready for a new tenant?', confirmLabel: 'Mark Available' })) return; await api(`/landlord/rooms/${room.id}/status`, { method: 'PATCH', body: { status: next } }) }
      setMessage(action === 'delete' ? 'Room archived safely.' : action === 'restore' ? 'Room restored.' : action === 'available' ? 'Updated successfully.' : 'Room status updated.')
      await resource.reload()
    } catch (failure) { setError(failure.message) }
  }
  const roomColumns = [
    { key: 'room_number', label: 'Room' },
    { key: 'room_type', label: 'Type', render: row => row.room_type === 'double' ? 'Double Room' : 'Single Room' },
    { key: 'monthly_rent', label: 'Monthly rent', render: row => money(row.monthly_rent) },
    { key: 'status', label: 'Status', render: row => row.status.replaceAll('_', ' ') },
    { key: 'actions', label: 'Choose Action', render: row => (
      <div className="flex flex-wrap items-center gap-2">
        {row.status !== 'archived' && (row.status === 'occupied' || row.has_occupying_rental ? <span className="text-xs text-[#806f72]">Unavailable while rented</span> : <select aria-label={`Actions for room ${row.room_number}`} value="" onChange={event => event.target.value && status(row, event.target.value)} className="rounded-lg border border-[#702f4330] bg-white px-2 py-1.5 text-sm">
          <option value="" disabled>Choose Action</option>{row.status === 'under_maintenance' && <option value="available">Mark as Available</option>}<option value="delete">Delete</option><option value="edit">Edit</option>{row.status !== 'under_maintenance' && <option value="under_maintenance">Under Maintenance</option>}
        </select>)}
        {row.status === 'archived' && <button className="text-burgundy underline" onClick={() => status(row, 'restore')}>Restore</button>}
      </div>
    ) },
  ]
  return <div className="space-y-5">
    <h1 className="font-display text-3xl text-burgundy">Room Management</h1>
    {err(error || resource.error)}{message && <p className="text-sm text-green-800">{message}</p>}
    <Panel title={editing ? `Edit Room ${editing.room_number}` : 'Add a room'}>
      <form onSubmit={submit} className="grid gap-3 sm:grid-cols-3">
        <Field label="Room number" name="room_number" error={getFieldError(fieldErrors, 'room_number')} value={form.room_number} onChange={event => setForm({ ...form, room_number: event.target.value })} required />
        <Field label="Room type" name="room_type" error={getFieldError(fieldErrors, 'room_type')} as="select" value={form.room_type} onChange={event => setForm({ ...form, room_type: event.target.value })} options={[{ value: 'single', label: 'Single Room' }, { value: 'double', label: 'Double Room' }]} />
        <Field label="Monthly rent" name="monthly_rent" error={getFieldError(fieldErrors, 'monthly_rent')} type="text" inputMode="numeric" pattern="[0-9]+" maxLength={10} value={form.monthly_rent} onChange={event => { if (/^\d*$/.test(event.target.value)) setForm({ ...form, monthly_rent: event.target.value }) }} required />
        <Button>{editing ? 'Save room' : 'Add room'}</Button>
        {editing && <Button type="button" variant="secondary" onClick={() => { setEditing(null); setForm(blank) }}>Cancel edit</Button>}
      </form>
    </Panel>
    <Panel title="Your rooms"><div className="mb-4 max-w-md"><input aria-label="Search rooms" placeholder="Search" value={search} onChange={event => setSearch(event.target.value)} className="w-full rounded-xl border border-[#702f4330] bg-white px-3.5 py-2.5 text-sm outline-none focus:border-burgundy focus:ring-2 focus:ring-[#702f4320]" /></div>{resource.loading ? 'Loading…' : <DataTable rows={resource.data?.data || []} empty="No rooms match your search." columns={roomColumns} />}</Panel>
  </div>
}
const emptyRental = { room_id: '', tenant_full_name: '', tenant_gender: 'Female', tenant_contact_number: '', tenant_address: '', covered_bills: [], advance_deposit_choice: 'pay_later', amount_received: '', payment_method: 'cash', reference_number: '', planned_move_in_date: '', planned_move_out_date: '' }
export function RentalsPage({ moves = false }) {
  const { user } = useAuth()
  const rooms = useApiResource('/landlord/rooms?status=available&per_page=100'); const rentals = useApiResource('/landlord/rentals?per_page=100')
  const calendar = useApiResource('/landlord/calendar')
  const [form, setForm] = useState(emptyRental); const [code, setCode] = useState(''); const [error, setError] = useState(''); const [fieldErrors, setFieldErrors] = useState({}); const [moveOutFieldErrors, setMoveOutFieldErrors] = useState({}); const [message, setMessage] = useState(''); const [copyNotice, setCopyNotice] = useState(''); const [copying, setCopying] = useState(false); const [copiedRentalId, setCopiedRentalId] = useState(null); const [copyingRentalId, setCopyingRentalId] = useState(null); const [showAdd, setShowAdd] = useState(false); const [showCancelled, setShowCancelled] = useState(false); const [deletingTenantId, setDeletingTenantId] = useState(null)
  const deletingTenantRef = useRef(false)
  const [additional, setAdditional] = useState({ full_name: '', gender: 'Female', contact_number: '' })
  const [moveOutRental, setMoveOutRental] = useState(null)
  const [movingOut, setMovingOut] = useState(false)
  const [moveInCandidate, setMoveInCandidate] = useState(null)
  const [setAdvanceDepositCandidate, setSetAdvanceDepositCandidate] = useState(null)
  const [setAdvanceDepositError, setSetAdvanceDepositError] = useState('')
  const [deleteCandidate, setDeleteCandidate] = useState(null)
  const [cancelMoveInCandidate, setCancelMoveInCandidate] = useState(null)
  const [recordRental, setRecordRental] = useState(null)
  const [recordData, setRecordData] = useState(null)
  const [recordLoading, setRecordLoading] = useState(false)
  const [recordError, setRecordError] = useState('')
  const [recordCopying, setRecordCopying] = useState(false)
  const [recordCopied, setRecordCopied] = useState(false)
  const todayManila = calendar.data?.system_date || ''
  const [moveOutForm, setMoveOutForm] = useState({ notes: '', inspection: '', deduction_category: '', deduction_reason: '', deduction_amount: '' })
  useEffect(() => {
    if (todayManila) queueMicrotask(() => setForm(current => current.planned_move_in_date ? current : { ...current, planned_move_in_date: todayManila }))
  }, [todayManila])
  const selectedRoom = (rooms.data?.data || []).find(room => String(room.id) === String(form.room_id))
  function openMoveOut(rental) {
    if (!todayManila) { setError('The saved RentFlow system date is unavailable. Reload the Calendar date before completing move-out.'); return }
    setError('')
    setMoveOutRental(rental)
    setMoveOutForm({ notes: '', inspection: '', deduction_category: '', deduction_reason: '', deduction_amount: '' })
  }
  const monthlyRent = Number(selectedRoom?.monthly_rent || 0)
  const advanceDepositSelected = form.covered_bills.includes('advance_deposit')
  const regularMonthlySelected = form.covered_bills.includes('regular_monthly')
  const expectedTotal = monthlyRent * ((advanceDepositSelected ? 2 : 0) + (regularMonthlySelected ? 1 : 0))
  const rentalRows = (rentals.data?.data || []).filter(rental => !rental.tenant?.deleted_at && (moves || (showCancelled ? rental.status === 'cancelled' : rental.status !== 'cancelled')))
  // API status values are lowercase, but older/imported rows can contain title-case values.
  // Keep the action eligibility independent of display casing so cancelled tenants retain Delete.
  const rentalStatus = rental => String(rental.status || '').trim().toLowerCase()
  const rentalColumns = [
    { key: 'tenant_full_name', label: 'Tenant', render: rental => <div><span>{rental.tenant_full_name}</span>{rental.invitation_code && <div className="mt-1 flex flex-wrap items-center gap-2 text-xs"><code className="font-mono font-bold tracking-wider text-burgundy">{rental.invitation_code}</code><button className="text-burgundy underline" disabled={copyingRentalId === rental.id} onClick={() => copyTenantCode(rental)}>{copyingRentalId === rental.id ? 'Copying…' : 'Copy'}</button>{copiedRentalId === rental.id && <span role="status" className="text-green-800">Invitation code copied successfully!</span>}</div>}</div> },
    { key: 'room', label: 'Room', render: rental => rental.room?.room_number },
    { key: 'status', label: 'Status', render: rental => ['cancelled', 'ended'].includes(rentalStatus(rental)) ? 'Out' : rental.status },
    { key: 'planned_move_in_date', label: 'Move-in date' },
    { key: 'actual_move_out_date', label: 'Move-out date', render: rental => formatDate(rental.actual_move_out_date || rental.planned_move_out_date) },
    { key: 'actions', label: 'Actions', render: rental => {
      const status = rentalStatus(rental)
      const busy = (Boolean(rental.tenant_user_id) && deletingTenantId === rental.tenant_user_id) || deletingTenantId === `rental-${rental.id}`
      const blocked = ['active', 'move_out_pending'].includes(status)
      const pendingMoveIn = status === 'move_in_pending'
      const eligible = !blocked && !pendingMoveIn && (Boolean(rental.tenant_user_id) || status === 'cancelled' || status === 'canceled' || status === 'ended')
      const advanceDepositNeedsSetup = Number(rental.advance_required || 0) === 0 || Number(rental.security_deposit_required || 0) === 0 || Number(rental.advance_due || 0) > 0 || Number(rental.deposit_due || 0) > 0
      return <div className="flex flex-wrap gap-2"><button className="rf-rental-action" onClick={() => openTenantRecord(rental)}>View Info</button>{!moves && ['invitation_pending', 'move_in_pending', 'active', 'move_out_pending'].includes(status) && advanceDepositNeedsSetup && <button disabled={busy} className="text-burgundy underline disabled:opacity-50" onClick={() => setSetAdvanceDepositCandidate(rental)}>Set advance &amp; deposit required</button>}{status === 'active' && <button className="rf-rental-action" onClick={() => openMoveOut(rental)}>Move out</button>}{status === 'move_in_pending' && <button disabled={busy} className="text-burgundy underline disabled:opacity-50" onClick={() => { setError(''); setMoveInCandidate(rental) }}>{busy ? 'Saving…' : 'Complete move-in'}</button>}{status === 'invitation_pending' && !rental.tenant_user_id && <><button className="rf-rental-action" onClick={() => reissue(rental)}>Reissue code</button><button className="rf-rental-action rf-rental-action-danger" onClick={() => revoke(rental)}>Revoke invitation</button></>}{!moves && blocked && <span className="text-xs text-[#806f72]">Move out before deleting</span>}{!moves && pendingMoveIn && <button disabled={busy} className="text-red-700 underline disabled:opacity-50" onClick={() => { setError(''); setCancelMoveInCandidate(rental) }}>{busy ? 'Cancelling…' : 'Cancel pending move-in'}</button>}{!moves && eligible && <button disabled={busy} className="rf-rental-action rf-rental-action-danger" onClick={() => deleteRental(rental)}>{busy ? 'Deleting…' : 'Delete'}</button>}</div>
    } },
  ]
  async function submit(event) {
    event.preventDefault(); setError(''); setFieldErrors({}); setCode(''); setCopyNotice('')
    if (!/^\d{11}$/.test(form.tenant_contact_number)) { setError('Enter a valid contact number.'); return }
    if (additional.contact_number && !/^\d{11}$/.test(additional.contact_number)) { setError('Enter a valid additional occupant contact number.'); return }
    if (!form.covered_bills.length) { setError('Select at least one Covered Bills option.'); return }
    if (!advanceDepositSelected && form.advance_deposit_choice === 'waived' && !await confirmInApp({ title: 'Waive Advance & Deposit', message: 'Set the advance and security deposit requirements to zero for this rental?', confirmLabel: 'Waive' })) return
    if (!Number.isInteger(Number(form.amount_received)) || Number(form.amount_received) !== expectedTotal) { setError(`Amount received must match the calculated total of ${money(expectedTotal)}.`); return }
    if (form.payment_method !== 'cash' && !/^[A-Za-z0-9-]{4,120}$/.test(form.reference_number)) { setError('Enter a valid reference number of 4 to 120 letters, numbers, or hyphens.'); return }
    try { const result = await api('/landlord/rentals', { method: 'POST', body: { ...form, additional_occupants: additional.full_name ? [additional] : [] } }); setCode(result.invitation_code); setMessage('Tenant rental and invitation created. Share this one-time invitation code privately. It remains valid until used or revoked.'); setShowAdd(false); setForm({ ...emptyRental, planned_move_in_date: todayManila }); setAdditional({ full_name: '', gender: 'Female', contact_number: '' }); await rentals.reload(); await rooms.reload(); notifySuccess('Submitted successfully.') } catch (failure) { setFieldErrors(failure.errors || {}); setError(getFormErrorSummary(failure, ['room_id', 'tenant_full_name', 'tenant_gender', 'tenant_contact_number', 'tenant_address', 'covered_bills', 'amount_received', 'payment_method', 'reference_number', 'planned_move_in_date', 'planned_move_out_date', 'additional_occupants.0.full_name', 'additional_occupants.0.gender', 'additional_occupants.0.contact_number'])) }
  }
  async function copyCode() { if (copying || copyNotice) return; setCopying(true); try { if (!navigator.clipboard?.writeText) throw new Error('Clipboard access is unavailable.'); await navigator.clipboard.writeText(code); setCopyNotice('Invitation code copied successfully.');  } catch { setError('Could not copy the invitation code. Please select and copy it manually.') } finally { setCopying(false) } }
  async function copyTenantCode(rental) { if (copyingRentalId || !rental.invitation_code) return; setError(''); setCopyingRentalId(rental.id); try { if (!navigator.clipboard?.writeText) throw new Error(); await navigator.clipboard.writeText(rental.invitation_code); setCopiedRentalId(rental.id);  } catch { setError('Could not copy the invitation code. Please select and copy it manually.') } finally { setCopyingRentalId(null) } }
  async function loadTenantRecord(rental) {
    setRecordRental(rental); setRecordData(null); setRecordError(''); setRecordCopied(false); setRecordLoading(true)
    try { setRecordData(await api(`/landlord/rentals/${rental.id}/record`)) }
    catch (failure) { setRecordError(failure.message || 'Could not load this tenant record. Please try again.') }
    finally { setRecordLoading(false) }
  }
  function openTenantRecord(rental) { void loadTenantRecord(rental) }
  async function copyRecordCode() {
    const invitationCode = recordData?.invitation?.code
    if (!invitationCode || recordCopying) return
    setRecordCopying(true); setRecordError('')
    try {
      if (!navigator.clipboard?.writeText) throw new Error()
      await navigator.clipboard.writeText(invitationCode)
      setRecordCopied(true)
      notifySuccess('Invitation code copied successfully.')
    } catch { setRecordError('Could not copy the invitation code. Please select and copy it manually.') }
    finally { setRecordCopying(false) }
  }
  async function exportTenantRecord(kind) {
    if (!recordData) return
    const context = userDocumentContext(user)
    const report = createTenantRegistrationDocument(recordData, context)
    try {
      if (kind === 'print') await printSelectedDocument(report)
      else await saveReportPdf(report)
      setRecordError('')
    } catch {
      setRecordError('The document could not be created. Please try again.')
    }
  }
  async function reissue(rental) { setError(''); try { const result = await api('/landlord/rentals/' + rental.id + '/invitation', { method: 'POST' }); setCode(result.invitation_code); setCopyNotice(''); setMessage('A fresh invitation code for ' + rental.tenant_full_name + ' is ready. The previous unused code was invalidated.'); await rentals.reload() } catch (e) { setError(e.message) } }
  async function revoke(rental) {
    if (!await confirmInApp({ title: 'Revoke Invitation', message: `Revoke the unused invitation for ${rental.tenant_full_name}? The preliminary rental will be cancelled.` , confirmLabel: 'Revoke' })) return
    setError('')
    try {
      const result = await api(`/landlord/rentals/${rental.id}/invitation`, { method: 'DELETE' })
      setMessage(result.message || 'Unused invitation revoked.')
      await rentals.reload()
      notifySuccess('Invitation revoked successfully.')
    } catch (failure) { setError(failure.message || 'Could not revoke this invitation.') }
  }
  function deleteRental(rental) {
    const status = rentalStatus(rental)
    if (['move_in_pending', 'active', 'move_out_pending'].includes(status)) return
    if (deletingTenantRef.current || deleteCandidate) return
    setError(''); setDeleteCandidate(rental)
  }
  async function confirmDeleteRental() {
    const rental = deleteCandidate
    if (!rental || deletingTenantRef.current) return
    deletingTenantRef.current = true
    setDeletingTenantId(rental.tenant_user_id || `rental-${rental.id}`)
    setError('')
    let deleted = false
    const controller = new AbortController()
    const timeout = window.setTimeout(() => controller.abort(), 20000)
    try {
      const url = rental.tenant_user_id ? `/landlord/tenants/${rental.tenant_user_id}` : `/landlord/rentals/${rental.id}`
      await api(url, { method: 'DELETE', signal: controller.signal })
      deleted = true
      setDeleteCandidate(null)
    } catch (e) {
      setError(e.name === 'AbortError' ? 'The delete request timed out. Check the server connection and try again.' : (e.message || 'Could not delete this tenant. Please try again.'))
    } finally {
      window.clearTimeout(timeout)
      deletingTenantRef.current = false
      setDeletingTenantId(null)
    }
    if (deleted) {
      setCode(''); setMessage('Deleted successfully.'); notifySuccess('Deleted successfully.')
      try { await Promise.all([rentals.reload(), rooms.reload()]) }
      catch { setError('Deleted successfully, but the list could not refresh. Reload the page to see the updated records.') }
    }
  }
  async function confirmCancelMoveIn() {
    const rental = cancelMoveInCandidate
    if (!rental || deletingTenantRef.current) return
    deletingTenantRef.current = true
    setDeletingTenantId(`rental-${rental.id}`)
    setError('')
    try {
      const result = await api(`/landlord/rentals/${rental.id}/cancel-pending-move-in`, { method: 'POST' })
      setCancelMoveInCandidate(null)
      setMessage(result.message || 'Pending move-in cancelled.')
      try { await Promise.all([rentals.reload(), rooms.reload()]) }
      catch { setError('Cancellation succeeded, but the tenant and room lists could not refresh. Reload the page to see the updated records.') }
    } catch (e) {
      setError(e.message || 'Could not cancel this pending move-in.')
    } finally {
      deletingTenantRef.current = false
      setDeletingTenantId(null)
    }
  }
  async function confirmMoveIn() {
    const rental = moveInCandidate
    if (!rental || deletingTenantRef.current) return
    deletingTenantRef.current = true
    setDeletingTenantId(`rental-${rental.id}`)
    setError('')
    try {
      const result = await api(`/landlord/rentals/${rental.id}/move-in`, { method: 'POST' })
      setMoveInCandidate(null)
      setMessage(result.message || 'Move-in completed.')
      await Promise.all([rentals.reload(), rooms.reload()])
    } catch (e) { setError(e.message || 'Could not complete this move-in.') }
    finally { deletingTenantRef.current = false; setDeletingTenantId(null) }
  }
  async function setAdvanceDepositRequired() {
    const rental = setAdvanceDepositCandidate
    if (!rental || deletingTenantRef.current) return
    deletingTenantRef.current = true
    setDeletingTenantId(`rental-${rental.id}`); setError(''); setSetAdvanceDepositError('')
    try {
      const result = await api(`/landlord/rentals/${rental.id}/advance-deposit-required`, { method: 'POST' })
      setSetAdvanceDepositCandidate(null)
      const success = `Advance and deposit requirements updated: ${money(result.advance_required)} advance and ${money(result.security_deposit_required)} security deposit.`
      setMessage(success); notifySuccess(success)
      await rentals.reload()
    } catch (failure) {
      const message = failure.message || 'Could not update advance and deposit requirements.'
      setSetAdvanceDepositError(message); notifyNeutral(message)
    } finally { deletingTenantRef.current = false; setDeletingTenantId(null) }
  }
  async function moveOut(event) {
    event.preventDefault()
    if (!moveOutRental || movingOut) return
    setError('')
    setMoveOutFieldErrors({})
    const category = moveOutForm.deduction_category.trim()
    const reason = moveOutForm.deduction_reason.trim()
    const amount = moveOutForm.deduction_amount.trim()
    const hasDeduction = Boolean(category || reason || amount)
    if (hasDeduction && (!category || !reason || !/^\d+$/.test(amount) || Number(amount) < 1)) {
      setError('To record a deduction, enter its category, reason, and a positive whole-peso amount.')
      return
    }
    setMovingOut(true)
    try {
      const result = await api(`/landlord/rentals/${moveOutRental.id}/move-out`, { method: 'POST', body: {
        inspection_details: moveOutForm.inspection.trim() ? { condition: moveOutForm.inspection.trim() } : [],
        notes: moveOutForm.notes,
        deductions: hasDeduction ? [{ category, reason, amount: Number(amount) }] : [],
      } })
      setMoveOutRental(null)
      setMessage(result.message || 'Move-out completed successfully.')
      notifySuccess(result.message || 'Move-out completed successfully.')
      try { await Promise.all([rentals.reload(), rooms.reload()]) }
      catch { setError('Move-out succeeded, but the tenant and room lists could not refresh. Reload the page to see the updated records.') }
    } catch (failure) {
      setMoveOutFieldErrors(failure.errors || {})
      setError(getFormErrorSummary(failure, ['inspection_details', 'inspection_details.condition', 'notes', 'deductions.0.category', 'deductions.0.reason', 'deductions.0.amount'], 'Please correct the highlighted move-out details.'))
    } finally { setMovingOut(false) }
  }
  function toggleBill(option) { setForm(current => ({ ...current, covered_bills: current.covered_bills.includes(option) ? current.covered_bills.filter(item => item !== option) : [...current.covered_bills, option] })) }
  return <div className="space-y-5"><div className="flex flex-wrap items-center justify-between gap-3"><h1 className="font-display text-3xl text-burgundy">{moves ? 'Move-in / Move-out' : 'Tenant Management'}</h1>{!moves && <Button onClick={() => setShowAdd(value => !value)}>{showAdd ? 'Close Add Tenant' : 'Add Tenant'}</Button>}</div>{err(error || rooms.error || rentals.error)}{message && <Panel title={code ? 'Invitation created' : 'Tenant Management updated'}><p className="text-sm">{message}</p>{code && <><code className="mt-3 block w-fit rounded-xl bg-cream p-3 font-mono font-bold tracking-widest text-burgundy">{code}</code><button disabled={copying || Boolean(copyNotice)} className="mt-2 text-sm text-burgundy underline disabled:opacity-60" onClick={copyCode}>{copying ? 'Copying…' : 'Copy invitation code'}</button>{copyNotice && <p role="status" className="mt-2 text-sm text-green-800">{copyNotice}</p>}</>}</Panel>}
    {!moves && showAdd && <Panel title="Add Tenant"><form onSubmit={submit} className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3"><Field label="Tenant Full Name" name="tenant_full_name" error={getFieldError(fieldErrors, 'tenant_full_name')} value={form.tenant_full_name} onChange={e => setForm({ ...form, tenant_full_name: e.target.value })} required /><Field label="Available Room" name="room_id" error={getFieldError(fieldErrors, 'room_id')} as="select" value={form.room_id} onChange={e => setForm({ ...form, room_id: e.target.value })} options={[{ value: '', label: 'Choose room' }, ...(rooms.data?.data || []).map(r => ({ value: r.id, label: `${r.room_number} · ${r.room_type} · ${money(r.monthly_rent)}` }))]} required /><Field label="Gender" name="tenant_gender" error={getFieldError(fieldErrors, 'tenant_gender')} as="select" value={form.tenant_gender} onChange={e => setForm({ ...form, tenant_gender: e.target.value })} options={[{ value: 'Female', label: 'Female' }, { value: 'Male', label: 'Male' }]} /><Field label="Contact Number" name="tenant_contact_number" error={getFieldError(fieldErrors, 'tenant_contact_number')} type="tel" inputMode="numeric" pattern="[0-9]{11}" maxLength={11} value={form.tenant_contact_number} onChange={e => setForm({ ...form, tenant_contact_number: e.target.value.replace(/\D/g, '').slice(0, 11) })} required /><Field label="Address" name="tenant_address" error={getFieldError(fieldErrors, 'tenant_address')} value={form.tenant_address} onChange={e => setForm({ ...form, tenant_address: e.target.value })} required /><fieldset className="rounded-xl border border-[#702f4330] p-3"><legend className="px-1 text-sm font-medium">Covered Bills</legend><label className="flex items-center gap-2 py-1 text-sm"><input type="checkbox" checked={advanceDepositSelected} onChange={() => toggleBill('advance_deposit')} />Advance / Deposit</label><label className="flex items-center gap-2 py-1 text-sm"><input type="checkbox" checked={regularMonthlySelected} onChange={() => toggleBill('regular_monthly')} />Regular Monthly</label>{getFieldError(fieldErrors, 'covered_bills') && <p role="alert" className="mt-1 text-xs text-red-700">{getFieldError(fieldErrors, 'covered_bills')}</p>}</fieldset>{!advanceDepositSelected && <Field label="Advance & deposit" name="advance_deposit_choice" error={getFieldError(fieldErrors, 'advance_deposit_choice')} as="select" value={form.advance_deposit_choice} onChange={e => setForm({ ...form, advance_deposit_choice: e.target.value })} options={[{ value: 'pay_later', label: 'Pay later' }, { value: 'waived', label: 'Waived' }]} required />}<Field label="Amount Received" name="amount_received" error={getFieldError(fieldErrors, 'amount_received')} type="text" inputMode="numeric" pattern="[0-9]+" value={form.amount_received} onChange={e => { if (/^\d*$/.test(e.target.value)) setForm({ ...form, amount_received: e.target.value }) }} required /><Field label="Payment Method" name="payment_method" error={getFieldError(fieldErrors, 'payment_method')} as="select" value={form.payment_method} onChange={e => setForm({ ...form, payment_method: e.target.value, reference_number: e.target.value === 'cash' ? '' : form.reference_number })} options={[{ value: 'cash', label: 'Cash' }, { value: 'gcash', label: 'GCash' }, { value: 'bank', label: 'Bank' }]} />{form.payment_method !== 'cash' && <Field label="Reference Number" name="reference_number" error={getFieldError(fieldErrors, 'reference_number')} value={form.reference_number} onChange={e => setForm({ ...form, reference_number: e.target.value })} required minLength={4} maxLength={120} pattern="[A-Za-z0-9-]+" />}
      <section className="rounded-xl bg-cream/70 p-4 text-sm sm:col-span-2 lg:col-span-3"><h2 className="font-semibold text-burgundy">Calculated payment breakdown</h2>{selectedRoom ? <div className="mt-2 grid gap-1 sm:grid-cols-2"><p>Monthly rent: <strong>{money(monthlyRent)}</strong></p>{advanceDepositSelected && <><p>Advance Payment: <strong>{money(monthlyRent)}</strong></p><p>Security Deposit: <strong>{money(monthlyRent)}</strong></p></>}{!advanceDepositSelected && form.advance_deposit_choice === 'pay_later' && <><p>Advance still due: <strong>{money(monthlyRent)}</strong></p><p>Deposit still due: <strong>{money(monthlyRent)}</strong></p></>}{regularMonthlySelected && <p>Regular Monthly: <strong>{money(monthlyRent)}</strong></p>}<p className="sm:col-span-2">Expected Amount Received: <strong className="text-burgundy">{money(expectedTotal)}</strong></p></div> : <p className="mt-2 text-[#806f72]">Choose an available room to calculate the required amount.</p>}</section>
      <Field label="Move In Date" name="planned_move_in_date" error={getFieldError(fieldErrors, 'planned_move_in_date')} type="date" value={form.planned_move_in_date} onChange={e => setForm({ ...form, planned_move_in_date: e.target.value })} required /><Field label="Move Out Date (Optional)" name="planned_move_out_date" error={getFieldError(fieldErrors, 'planned_move_out_date')} type="date" value={form.planned_move_out_date} onChange={e => setForm({ ...form, planned_move_out_date: e.target.value })} />{selectedRoom?.room_type === 'double' && <><Field label="Additional occupant (optional)" name="additional_occupants.0.full_name" error={getFieldError(fieldErrors, 'additional_occupants.0.full_name')} value={additional.full_name} onChange={e => setAdditional({ ...additional, full_name: e.target.value })} /><Field label="Additional occupant gender" name="additional_occupants.0.gender" error={getFieldError(fieldErrors, 'additional_occupants.0.gender')} as="select" value={additional.gender} onChange={e => setAdditional({ ...additional, gender: e.target.value })} options={[{ value: 'Female', label: 'Female' }, { value: 'Male', label: 'Male' }]} /><Field label="Additional occupant contact" name="additional_occupants.0.contact_number" error={getFieldError(fieldErrors, 'additional_occupants.0.contact_number')} type="tel" inputMode="numeric" pattern="[0-9]{11}" maxLength={11} value={additional.contact_number} onChange={e => setAdditional({ ...additional, contact_number: e.target.value })} /></>}<div className="flex items-center gap-3 sm:col-span-2 lg:col-span-3"><Button disabled={!selectedRoom}>Add Tenant and create invitation</Button></div></form></Panel>}
    {moveOutRental && <Panel title={`Move out - ${moveOutRental.tenant_full_name}`}><form onSubmit={moveOut} className="grid gap-3 sm:grid-cols-2"><div><p className="mb-1 text-sm font-medium text-[#4e3b40]">Effective move-out date</p><p className="rounded-xl border border-[#702f4330] bg-cream/50 px-3 py-2.5 text-sm text-burgundy">{formatDate(todayManila)}</p></div><Field label="Room condition" name="inspection_details.condition" error={getFieldError(moveOutFieldErrors, 'inspection_details.condition', 'inspection_details')} value={moveOutForm.inspection} onChange={e => setMoveOutForm({ ...moveOutForm, inspection: e.target.value })} placeholder="Inspection summary" /><Field as="textarea" rows={3} label="Move-out notes" name="notes" error={getFieldError(moveOutFieldErrors, 'notes')} value={moveOutForm.notes} onChange={e => setMoveOutForm({ ...moveOutForm, notes: e.target.value })} /><Field label="Deduction category (optional)" name="deductions.0.category" error={getFieldError(moveOutFieldErrors, 'deductions.0.category')} value={moveOutForm.deduction_category} onChange={e => setMoveOutForm({ ...moveOutForm, deduction_category: e.target.value })} /><Field label="Deduction reason" name="deductions.0.reason" error={getFieldError(moveOutFieldErrors, 'deductions.0.reason')} value={moveOutForm.deduction_reason} onChange={e => setMoveOutForm({ ...moveOutForm, deduction_reason: e.target.value })} /><Field label="Deduction amount in whole pesos (optional)" name="deductions.0.amount" error={getFieldError(moveOutFieldErrors, 'deductions.0.amount')} type="text" inputMode="numeric" pattern="[0-9]+" value={moveOutForm.deduction_amount} onChange={e => { if (/^\d*$/.test(e.target.value)) setMoveOutForm({ ...moveOutForm, deduction_amount: e.target.value }) }} /><div className="flex gap-2"><Button disabled={movingOut}>{movingOut ? 'Saving…' : 'Confirm move-out'}</Button><Button type="button" variant="secondary" disabled={movingOut} onClick={() => setMoveOutRental(null)}>Cancel</Button></div></form></Panel>}
    {!moves && <div className="flex justify-end"><Button variant="secondary" onClick={() => setShowCancelled(value => !value)}>{showCancelled ? 'Show current tenants' : 'Show cancelled rentals'}</Button></div>}
    <Panel title={moves ? 'Rental history' : showCancelled ? 'Cancelled rentals' : 'Tenants'}>
      {rentals.loading ? 'Loading…' : <div className="rf-rentals-table"><DataTable rows={rentalRows} empty="No rental records yet." columns={rentalColumns} /></div>}
    </Panel>
    {deleteCandidate && <ConfirmDialog title="Delete Tenant" message={`Delete ${deleteCandidate.tenant_full_name}'s cancelled rental? Rental and financial history will be preserved.`} confirmLabel="Delete" busy={Boolean(deletingTenantId)} onCancel={() => { if (!deletingTenantId) setDeleteCandidate(null) }} onConfirm={confirmDeleteRental} />}
    {moveInCandidate && <ConfirmDialog title="Complete Move-in" message={`Complete ${moveInCandidate.tenant_full_name}'s move-in for room ${moveInCandidate.room?.room_number || ''}? This checks the required payment, deposit, and room capacity before recording the move-in.`} confirmLabel="Complete Move-in" busy={Boolean(deletingTenantId)} onCancel={() => { if (!deletingTenantId) setMoveInCandidate(null) }} onConfirm={confirmMoveIn} />}
    {setAdvanceDepositCandidate && <ConfirmDialog title="Set Advance & Deposit Required" message={`Set ${setAdvanceDepositCandidate.tenant_full_name}'s advance and security deposit to at least the monthly rent of ${money(setAdvanceDepositCandidate.monthly_rent)}? Amounts already received will be preserved.`} error={setAdvanceDepositError} confirmLabel="Set Required" busy={Boolean(deletingTenantId)} onCancel={() => { if (!deletingTenantId) setSetAdvanceDepositCandidate(null) }} onConfirm={setAdvanceDepositRequired} />}
    {cancelMoveInCandidate && <ConfirmDialog title="Cancel Pending Move-in" message={`Cancel ${cancelMoveInCandidate.tenant_full_name}'s unfinished move-in for room ${cancelMoveInCandidate.room?.room_number || ''}? Any unused invitation will be revoked. The rental and all payment history will be kept. This is available only before the move-in has been activated.`} confirmLabel="Cancel Move-in" busy={Boolean(deletingTenantId)} onCancel={() => { if (!deletingTenantId) setCancelMoveInCandidate(null) }} onConfirm={confirmCancelMoveIn} />}
    {recordRental && <div className="fixed inset-0 z-[120] grid place-items-center bg-black/50 p-4">
      <section role="dialog" aria-modal="true" aria-labelledby="tenant-record-title" className="max-h-[90vh] w-full max-w-3xl overflow-y-auto rounded-2xl border border-[#702f4330] bg-white p-5 text-[#34252a] shadow-xl">
        <div className="flex items-start justify-between gap-3">
          <div className="flex items-center gap-3"><img src="/image/rentflow-logo.png" alt="RentFlow" className="h-10 w-10 rounded-lg object-contain" /><div><h2 id="tenant-record-title" className="font-display text-2xl text-burgundy">Tenant Registration Info</h2><p className="text-xs text-[#806f72]">Room {recordData?.room?.number || recordRental.room?.room_number || '—'}</p></div></div>
          <button type="button" className="text-sm text-burgundy underline" onClick={() => { setRecordRental(null); setRecordData(null); setRecordError('') }}>Close</button>
        </div>
        <p className="mt-4 rounded-xl bg-cream/70 p-3 text-sm">Give the tenant this code and these details so they can register.</p>
        {recordLoading && <p role="status" className="mt-4 text-sm text-[#806f72]">Loading tenant registration info…</p>}
        {recordError && <div role="alert" className="mt-4 rounded-xl bg-red-50 p-3 text-sm text-red-800"><p>{recordError}</p><button className="mt-2 underline" onClick={() => void loadTenantRecord(recordRental)}>Try again</button></div>}
        {recordData && <div id="tenant-record-print" className="mt-4 space-y-4">
          <div className="flex items-center gap-3 border-b border-[#d8c5c8] pb-3"><img src="/image/rentflow-logo.png" alt="RentFlow" style={{ width: 42, height: 42, objectFit: 'contain' }} /><div><strong className="font-display text-xl text-burgundy">RentFlow</strong><p className="text-xs text-[#806f72]">Printed on {new Intl.DateTimeFormat('en-US', { timeZone: 'Asia/Manila', month: '2-digit', day: '2-digit', year: 'numeric' }).format(new Date())} (Manila time)</p></div></div>
          <section className="rounded-xl border border-[#702f4330] p-4">
            <h3 className="mb-3 font-semibold text-burgundy">Registration Details</h3>
            <p className="mb-3 text-sm">These are the details the tenant must match when registering.</p>
            <div className="grid gap-3 sm:grid-cols-2 text-sm">{[['Full name', recordData.registration_details.full_name], ['Gender', recordData.registration_details.gender], ['Contact number', recordData.registration_details.contact_number], ['Email', recordData.registration_details.email || 'No email was provided'], ['Address', recordData.registration_details.address]].map(([label, value]) => <p key={label} className="break-words rounded-lg bg-cream/50 p-3"><span className="block text-xs font-semibold uppercase tracking-wide text-[#806f72]">{label}</span><strong className="mt-1 block font-medium">{value}</strong></p>)}</div>
            <div className="mt-3 rounded-lg bg-cream/50 p-3 text-sm"><span className="block text-xs font-semibold uppercase tracking-wide text-[#806f72]">Invitation code · {recordData.invitation.status}</span>{recordData.invitation.code ? <div className="mt-2 flex flex-wrap items-center gap-3"><code className="font-mono text-lg font-bold tracking-widest text-burgundy">{recordData.invitation.code}</code><button type="button" className="text-burgundy underline" disabled={recordCopying} onClick={() => void copyRecordCode()}>{recordCopying ? 'Copying…' : recordCopied ? 'Copied' : 'Copy'}</button></div> : <p className="mt-1">{recordData.invitation.status === 'used' ? 'This code has already been used.' : 'No unused invitation code is available.'}</p>}</div>
          </section>
          <section className="rounded-xl border border-[#702f4330] p-4"><h3 className="mb-3 font-semibold text-burgundy">Emergency Contact</h3><div className="grid gap-3 text-sm sm:grid-cols-2"><p><span className="block text-xs font-semibold uppercase tracking-wide text-[#806f72]">Name</span>{recordData.emergency_contact.name || 'Not provided yet'}</p><p><span className="block text-xs font-semibold uppercase tracking-wide text-[#806f72]">Contact number</span>{recordData.emergency_contact.number || 'Not provided yet'}</p></div></section>
          <section className="rounded-xl border border-[#702f4330] p-4"><h3 className="mb-3 font-semibold text-burgundy">Additional Occupant</h3>{recordData.additional_occupants.length ? recordData.additional_occupants.map(occupant => <div key={occupant.id} className="grid gap-2 text-sm sm:grid-cols-2"><p><strong>Name:</strong> {occupant.full_name}</p><p><strong>Gender:</strong> {occupant.gender || '—'}</p><p><strong>Contact number:</strong> {occupant.contact_number || '—'}</p><p><strong>Relationship:</strong> {occupant.relationship || '—'}</p></div>) : <p className="text-sm text-[#806f72]">No additional occupant.</p>}</section>
          <section className="rounded-xl border border-[#702f4330] p-4"><h3 className="mb-3 font-semibold text-burgundy">Room and Rent Terms</h3><div className="grid gap-3 text-sm sm:grid-cols-2">{[['Room number', recordData.room.number], ['Room type', recordData.room.type], ['Rental status', recordData.rental.status?.replaceAll('_', ' ')], ['Monthly rent', money(recordData.rental.monthly_rent)], ['Advance required', money(recordData.rental.advance)], ['Advance received', money(recordData.rental.advance_received)], ['Advance still due', money(recordData.rental.advance_due)], ['Deposit required', money(recordData.rental.deposit)], ['Deposit received', money(recordData.rental.deposit_received)], ['Deposit still due', money(recordData.rental.deposit_due)], ['Rent due day', recordData.rental.due_day], ['Planned move-in', formatDate(recordData.rental.planned_move_in_date)], ['Actual move-in', formatDate(recordData.rental.actual_move_in_date)], ['Planned move-out', formatDate(recordData.rental.planned_move_out_date)], ['Actual move-out', formatDate(recordData.rental.actual_move_out_date)]].map(([label, value]) => <p key={label}><strong>{label}:</strong> {value || '—'}</p>)}</div></section>
          <section className="rounded-xl border border-[#702f4330] p-4"><h3 className="mb-3 font-semibold text-burgundy">Account</h3>{recordData.account ? <div className="grid gap-2 text-sm sm:grid-cols-2"><p><strong>Username:</strong> {recordData.account.username || '—'}</p><p><strong>Email:</strong> {recordData.account.email || '—'}</p><p><strong>Registered:</strong> {formatDateTime(recordData.account.registration_date)}</p><p><strong>Status:</strong> {recordData.account.status}</p></div> : <p className="text-sm text-[#806f72]">The tenant has not registered an account yet.</p>}</section>
          <section className="rounded-xl border border-[#702f4330] p-4"><h3 className="mb-3 font-semibold text-burgundy">Requirements</h3>{recordData.requirements.length ? recordData.requirements.map(submission => <article key={submission.id} className="mb-3 rounded-lg bg-cream/50 p-3 text-sm"><p><strong>Review status:</strong> {submission.status.replaceAll('_', ' ')}</p>{(submission.requirements_snapshot || []).map((requirement, index) => <p key={`${submission.id}-${index}`} className="mt-1"><strong>{requirement}:</strong> {(Array.isArray(submission.responses) ? submission.responses[index] : submission.responses?.[requirement]) || '—'}</p>)}{submission.review_note && <p className="mt-2"><strong>Review note:</strong> {submission.review_note}</p>}<p className="mt-2 text-xs text-[#806f72]">Submitted {formatDateTime(submission.created_at)} · Reviewed {formatDateTime(submission.reviewed_at)}</p></article>) : <p className="text-sm text-[#806f72]">No requirements have been submitted.</p>}</section>
        </div>}
        <div className="mt-5 flex flex-wrap justify-end gap-2"><Button variant="secondary" onClick={() => { setRecordRental(null); setRecordData(null); setRecordError('') }}>Close</Button><Button disabled={!recordData || recordLoading} onClick={() => void exportTenantRecord('print')}>Print</Button><Button variant="secondary" disabled={!recordData || recordLoading} onClick={() => void exportTenantRecord('pdf')}>Save PDF</Button></div>
      </section>
    </div>}
  </div>
}
export function TenantRequirementsPage() {
  const resource = useApiResource('/landlord/requirements')
  const [requirements, setRequirements] = useState(['']); const [error, setError] = useState(''); const [message, setMessage] = useState('')
  useEffect(() => { if (resource.data) queueMicrotask(() => setRequirements(resource.data.requirements?.length ? resource.data.requirements : [''])) }, [resource.data])
  async function save(event) { event.preventDefault(); setError(''); setMessage(''); const values = requirements.map(value => value.trim()).filter(Boolean); try { await api('/landlord/requirements', { method: 'PUT', body: { requirements: values } }); setMessage('Tenant requirements saved.'); await resource.reload() } catch (failure) { setError(failure.message) } }
  async function review(row, status) { const review_note = await promptInApp({ title: 'Review Tenant Requirement', message: 'Add an optional note for this review.', inputLabel: 'Review note', initialValue: row.review_note || '' }); if (review_note === null) return; try { await api(`/landlord/requirements/submissions/${row.id}`, { method: 'PATCH', body: { status, review_note } }); await resource.reload(); notifySuccess('Updated successfully.') } catch (failure) { setError(failure.message) } }
  return <div className="space-y-5"><h1 className="font-display text-3xl text-burgundy">Tenant Requirements</h1>{err(error || resource.error)}{message && <p role="status" className="text-sm text-green-800">{message}</p>}<Panel title="Requirements Form" subtitle="Manage the requirements list and review historical tenant responses."><form onSubmit={save} className="space-y-3">{requirements.map((value, index) => <div className="flex items-end gap-2" key={index}><Field label={`Requirement ${index + 1}`} value={value} onChange={event => setRequirements(current => current.map((item, i) => i === index ? event.target.value : item))} required maxLength={500} /><Button type="button" variant="secondary" onClick={() => setRequirements(current => current.filter((_, i) => i !== index))} aria-label={`Remove requirement ${index + 1}`}>Remove</Button></div>)}<div className="flex flex-wrap gap-2"><Button type="button" variant="secondary" disabled={requirements.length >= 20} onClick={() => setRequirements(current => [...current, ''])}>Add requirement</Button><Button disabled={requirements.every(value => !value.trim())}>Save requirements</Button></div></form></Panel><Panel title="Tenant Responses">{resource.loading ? 'Loading…' : <DataTable rows={resource.data?.submissions?.data || []} empty="No historical response records." columns={[{ key: 'tenant', label: 'Applicant', render: row => row.tenant?.name || row.invitation?.rental?.tenant_full_name }, { key: 'room', label: 'Room', render: row => row.invitation?.rental?.room?.room_number }, { key: 'responses', label: 'Responses', render: row => (row.requirements_snapshot || []).map((requirement, index) => <p key={`${row.id}-${index}`} className="mb-1">{requirement}: <strong>{row.responses?.[index] === '1' || row.responses?.[index] === 1 ? 'Yes' : 'No'}</strong></p>) }, { key: 'status', label: 'Review status', render: row => row.status.replaceAll('_', ' ') }, { key: 'actions', label: 'Review', render: row => <div className="flex flex-wrap gap-2"><button className="text-green-800 underline" onClick={() => review(row, 'meets_requirements')}>Meets requirements</button><button className="text-red-800 underline" onClick={() => review(row, 'does_not_meet')}>Does not meet</button></div> }]} />}</Panel></div>
}

export function PaymentReportPage() {
  const [search, setSearch] = useState(''); const [page, setPage] = useState(1)
  const [from, setFrom] = useState(''); const [to, setTo] = useState(''); const [roomFilter, setRoomFilter] = useState('')
  const [roomFilteredPayments, setRoomFilteredPayments] = useState(null); const [roomFilterLoading, setRoomFilterLoading] = useState(false)
  const query = new URLSearchParams({ per_page: '25', page: String(page), q: search.trim() })
  if (from) query.set('from', from)
  if (to) query.set('to', to)
  const resource = useApiResource(`/landlord/payment-report?${query}`); const rentals = useApiResource('/landlord/rentals?per_page=100'); const [error, setError] = useState('')
  const reportHasPending = (resource.data?.data || []).some(payment => payment.status === 'pending_verification')
  useBackgroundRefresh(async () => (await Promise.all([resource.refreshSilently(), rentals.refreshSilently()])).every(Boolean), reportHasPending, 30000)
  const { user } = useAuth()
  const [exportError, setExportError] = useState('')
  useEffect(() => {
    if (!roomFilter.trim()) return undefined
    let cancelled = false
    const query = new URLSearchParams({ per_page: '100', q: search.trim() })
    if (from) query.set('from', from)
    if (to) query.set('to', to)
    async function loadFilteredRows() {
      try {
        const firstPage = await api(`/landlord/payment-report?${query}&page=1`)
        const allPayments = [...(firstPage.data || [])]
        for (let nextPage = 2; nextPage <= (firstPage.last_page || 1); nextPage += 1) {
          const result = await api(`/landlord/payment-report?${query}&page=${nextPage}`)
          allPayments.push(...(result.data || []))
        }
        if (!cancelled) setRoomFilteredPayments(allPayments.filter(payment => String(payment.rental?.room?.room_number || '').toLowerCase().includes(roomFilter.trim().toLowerCase())))
      } catch {
        if (!cancelled) setExportError('The room-filtered payment report could not be loaded.')
      } finally {
        if (!cancelled) setRoomFilterLoading(false)
      }
    }
    void loadFilteredRows()
    return () => { cancelled = true }
  }, [roomFilter, search, from, to])
  async function exportPaymentReport(kind) {
    setExportError('')
    if (resource.error || resource.loading) { setExportError('Payment report is still loading or could not be loaded. Please try again.'); return }
    try {
      const exportQuery = new URLSearchParams({ per_page: '100', q: search.trim() })
      if (from) exportQuery.set('from', from)
      if (to) exportQuery.set('to', to)
      const firstPage = await api(`/landlord/payment-report?${exportQuery}&page=1`)
      let allPayments = [...(firstPage.data || [])]
      for (let nextPage = 2; nextPage <= (firstPage.last_page || 1); nextPage += 1) {
        const result = await api(`/landlord/payment-report?${exportQuery}&page=${nextPage}`)
        allPayments.push(...(result.data || []))
      }
      if (roomFilter.trim()) allPayments = allPayments.filter(payment => String(payment.rental?.room?.room_number || '').toLowerCase().includes(roomFilter.trim().toLowerCase()))
      const verified = allPayments.filter(payment => payment.status === 'verified')
      const report = {
        ...userDocumentContext(user),
        title: 'Payment Report',
        subtitle: from && to ? `${formatDate(from)} - ${formatDate(to)}` : from ? `From ${formatDate(from)}` : to ? `Through ${formatDate(to)}` : 'All dates',
        filename: 'Landlord_Payment_Report.pdf',
        summary: [
          { label: 'Verified total', value: money(verified.reduce((sum, payment) => sum + Number(payment.amount || 0), 0)) },
          { label: 'Payments', value: String(allPayments.length) },
          { label: 'Pending review', value: String(allPayments.filter(payment => payment.status === 'pending_verification').length) },
          { label: 'Cash', value: money(verified.filter(payment => payment.method === 'cash').reduce((sum, payment) => sum + Number(payment.amount || 0), 0)) },
        ],
        filters: [search.trim() || 'All tenants', roomFilter.trim() || 'All rooms', 'All payments'],
        sections: [
          { type: 'table', columns: [
            { key: 'id', label: 'Payment ID' }, { key: 'date', label: 'Date' }, { key: 'tenant', label: 'Tenant' },
            { key: 'room', label: 'Room' }, { key: 'categories', label: 'Covered categories' }, { key: 'method', label: 'Method' },
            { key: 'reference', label: 'Reference' }, { key: 'amount', label: 'Amount', align: 'right' }, { key: 'status', label: 'Status', align: 'center' },
          ], rows: allPayments.length ? allPayments.map(payment => ({
            id: `#${payment.id}`,
            date: formatDate(payment.paid_at),
            tenant: payment.rental?.tenant?.name || payment.rental?.tenant_full_name || payment.payer?.name || '—',
            room: payment.rental?.room?.room_number || '—',
            categories: payment.payment_type === 'initial_payment' ? (payment.initial_allocations || []).map(item => item.category === 'security_deposit' ? 'Deposit' : item.category === 'rent' ? 'Monthly Bill' : 'Advance').join(', ') : String(payment.payment_type || '').replaceAll('_', ' '),
            method: payment.method === 'bank_transfer' ? 'Bank transfer' : payment.method === 'gcash' ? 'GCash' : 'Cash',
            reference: payment.reference_number || '—',
            amount: money(payment.amount),
            status: String(payment.status || '').replaceAll('_', ' ').replace(/^./, char => char.toUpperCase()),
          })) : [{ id: 'No records available', date: '', tenant: '', room: '', categories: '', method: '', reference: '', amount: '', status: '' }], widths: [6, 11, 9, 6, 19, 8, 15, 14, 12], total: { label: 'Total verified', value: money(verified.reduce((sum, payment) => sum + Number(payment.amount || 0), 0)) } },
        ],
        signatures: ['Prepared by', 'Verified by'],
      }
      if (kind === 'print') await printSelectedDocument(report)
      else await saveReportPdf(report)
    } catch {
      setExportError('The payment report could not be created. Please try again.')
    }
  }
  function printPaymentReceipt(payment) {
    if (payment.status !== 'verified') return
    void printSelectedDocument(createPaymentReceiptDocument(payment, userDocumentContext(user))).catch(() => setExportError('The receipt could not be created. Please try again.'))
  }
  function savePaymentReceipt(payment) {
    if (payment.status !== 'verified') return
    void saveReportPdf(createPaymentReceiptDocument(payment, userDocumentContext(user))).catch(() => setExportError('The receipt PDF could not be created. Please try again.'))
  }
  async function decision(row, decision) { const reason = decision === 'rejected' ? await promptInApp({ title: 'Reject Payment', message: 'Enter a reason for rejecting this payment.', inputLabel: 'Reason' }) : null; if (decision === 'rejected' && !reason?.trim()) return; try { await api(`/landlord/payments/${row.id}/decision`, { method: 'POST', body: { decision, rejection_reason: reason } }); await resource.reload(); notifySuccess('Updated successfully.') } catch (e) { setError(e.message) } }
  const paymentColumns = [
    { key: 'id', label: 'Payment ID', render: row => `#${row.id}` },
    { key: 'tenant', label: 'Tenant Name', render: row => row.payer?.name || row.rental?.tenant_full_name },
    { key: 'room', label: 'Room', render: row => row.rental?.room?.room_number || 'Room information missing' },
    { key: 'payment_type', label: 'Covered Categories', render: row => row.payment_type === 'initial_payment' ? (row.initial_allocations || []).map(allocation => allocation.category.replaceAll('_', ' ')).join(', ') : row.payment_type.replaceAll('_', ' ') },
    { key: 'amount', label: 'Amount Paid', render: row => money(row.amount) },
    { key: 'method', label: 'Payment Method', render: row => row.method === 'bank_transfer' ? 'Bank' : row.method },
    { key: 'reference_number', label: 'Reference Number', render: row => <div><span>{row.reference_number || (row.method === 'cash' ? '—' : 'Reference number missing')}</span>{Number(row.reference_reuse_count) > 1 && <p role="status" className="mt-1 text-xs font-medium text-amber-800">Warning: this reference is used by another payment for this landlord.</p>}</div> },
    { key: 'paid_at', label: 'Payment Date', render: row => formatDate(row.paid_at) },
    { key: 'status', label: 'Payment Status' },
    { key: 'actions', label: 'Actions', render: row => <div className="flex flex-wrap gap-2">{row.status === 'verified' && <><button type="button" className="text-burgundy underline" onClick={() => printPaymentReceipt(row)}>Print receipt</button><button type="button" className="text-burgundy underline" onClick={() => savePaymentReceipt(row)}>Save receipt PDF</button></>}{['gcash', 'bank_transfer'].includes(row.method) && (row.submission ? <AuthenticatedFileButton path={`/api/files/payment-submissions/${row.id}`} filename={row.submission.original_name}>View uploaded proof</AuthenticatedFileButton> : <button type="button" className="text-[#806f72] underline" disabled title="No receipt is attached to this payment">View uploaded proof</button>)}{row.status === 'pending_verification' && <><button className="text-green-800 underline" onClick={() => decision(row, 'verified')}>Verify</button><button className="text-red-800 underline" onClick={() => decision(row, 'rejected')}>Reject</button></>}</div> },
  ]
  const visiblePayments = roomFilter.trim() ? (roomFilteredPayments || []) : (resource.data?.data || [])
  return <div className="space-y-5">
    <h1 className="font-display text-3xl text-burgundy">Payment Report</h1>
    {err(error || resource.error || rentals.error || exportError)}
    <CashPaymentForm rentals={rentals.data?.data || []} onSaved={resource.reload} onError={setError} />
    <div className="flex justify-end gap-2"><Button onClick={() => void exportPaymentReport('print')}>Print</Button><Button variant="secondary" onClick={() => void exportPaymentReport('pdf')}>Save PDF</Button></div>
    <Panel title="Consolidated payment records" subtitle="Rent, advance, and security deposit. Only verified transactions change balances.">
      <div className="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4"><Field label="Search tenant names" value={search} onChange={event => { setSearch(event.target.value); setPage(1); if (roomFilter.trim()) setRoomFilterLoading(true) }} placeholder="Beginning of name" /><Field label="From" type="date" value={from} onChange={event => { setFrom(event.target.value); setPage(1); if (roomFilter.trim()) setRoomFilterLoading(true) }} /><Field label="To" type="date" value={to} onChange={event => { setTo(event.target.value); setPage(1); if (roomFilter.trim()) setRoomFilterLoading(true) }} /><Field label="Room" value={roomFilter} onChange={event => { setRoomFilter(event.target.value); setPage(1); setRoomFilterLoading(Boolean(event.target.value.trim())) }} placeholder="Search room number" /></div>
      {resource.loading || roomFilterLoading ? 'Loading…' : <>
        <DataTable rows={visiblePayments} empty="No payments recorded." columns={paymentColumns} />
        {roomFilter.trim() ? <p className="mt-4 text-sm">{visiblePayments.length} matching payments</p> : <div className="mt-4 flex items-center justify-between text-sm"><span>Page {resource.data?.current_page || 1} of {resource.data?.last_page || 1} · {resource.data?.total || 0} records</span><div className="flex gap-2"><Button variant="secondary" disabled={!resource.data?.prev_page_url} onClick={() => setPage(value => Math.max(1, value - 1))}>Previous</Button><Button variant="secondary" disabled={!resource.data?.next_page_url} onClick={() => setPage(value => value + 1)}>Next</Button></div></div>}
      </>}
    </Panel>
  </div>
}

function CashPaymentForm({ rentals, onSaved, onError }) {
  const [categories, setCategories] = useState([]); const [rentalId, setRentalId] = useState(''); const [chargeId, setChargeId] = useState(''); const [amount, setAmount] = useState(''); const [date, setDate] = useState(new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' })); const [quote, setQuote] = useState(null); const [busy, setBusy] = useState(false)
  const [fieldErrors, setFieldErrors] = useState({})
  const charge = (quote?.rent_charges || []).find(c => String(c.id) === String(chargeId))
  const requiredTotal = (categories.includes('rent') ? Number(charge?.amount || 0) : 0) + (categories.includes('advance') ? Number(quote?.advance || 0) : 0) + (categories.includes('security_deposit') ? Number(quote?.security_deposit || 0) : 0)
  async function selectRental(id) { setRentalId(id); setChargeId(''); setQuote(null); setAmount(''); if (!id) return; try { setQuote(await api(`/landlord/payments/bundle-quote?rental_id=${id}`)) } catch (failure) { onError(failure.message) } }
  async function submit(event) { event.preventDefault(); if (busy) return; onError(''); setFieldErrors({}); if (!categories.length) { onError('Select at least one payment category.'); return }; if (!Number.isInteger(Number(amount)) || Number(amount) !== requiredTotal) { onError(`Cash Received must match ${money(requiredTotal)}.`); return }; setBusy(true); try { const body = { categories, rental_id: rentalId, amount, paid_at: `${date} 00:00:00` }; if (categories.includes('rent')) body.rent_charge_id = chargeId; await api('/landlord/payments/cash-bundle', { method: 'POST', body }); setCategories([]); setRentalId(''); setChargeId(''); setAmount(''); setQuote(null); await onSaved() } catch (failure) { setFieldErrors(failure.errors || {}); onError(getFormErrorSummary(failure, ['categories', 'rental_id', 'amount', 'paid_at', 'rent_charge_id'])) } finally { setBusy(false) } }
  return <Panel title="Record cash received" subtitle="Select one or more categories. Cash is recorded and allocated to the selected balances."><form onSubmit={submit} className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3"><fieldset className="rounded-xl border border-[#702f4330] p-3 sm:col-span-2 lg:col-span-3"><legend className="px-1 text-sm font-medium">Payment Category</legend><div className="grid gap-2 sm:grid-cols-3">{[['rent', 'Monthly Bill'], ['advance', 'Advance'], ['security_deposit', 'Deposit']].map(([value, label]) => <label key={value} className="flex items-center gap-2 rounded-lg bg-cream/50 p-3 text-sm"><input type="checkbox" checked={categories.includes(value)} onChange={e => setCategories(current => e.target.checked ? [...current, value] : current.filter(item => item !== value))} />{label}</label>)}</div>{getFieldError(fieldErrors, 'categories') && <p role="alert" className="mt-1 text-xs text-red-700">{getFieldError(fieldErrors, 'categories')}</p>}</fieldset><Field label="Tenant rental" name="rental_id" error={getFieldError(fieldErrors, 'rental_id')} as="select" value={rentalId} onChange={e => selectRental(e.target.value)} options={[{ value: '', label: 'Choose tenant rental' }, ...rentals.filter(r => ['active', 'move_in_pending'].includes(r.status)).map(r => ({ value: r.id, label: `${r.tenant?.name || r.tenant_full_name} · Room ${r.room?.room_number}` }))]} required /><Field label="Full Amount / Cash Received (PHP)" name="amount" error={getFieldError(fieldErrors, 'amount')} type="text" inputMode="numeric" pattern="[0-9]+" value={amount} onChange={e => { if (/^\d*$/.test(e.target.value)) setAmount(e.target.value) }} required /><Field label="Date received" name="paid_at" error={getFieldError(fieldErrors, 'paid_at')} type="date" value={date} onChange={e => setDate(e.target.value)} required /><p className="text-sm text-[#806f72]">Required total: <strong className="text-burgundy">{money(requiredTotal)}</strong></p>{categories.includes('rent') && <Field label="Unpaid rent charge" name="rent_charge_id" error={getFieldError(fieldErrors, 'rent_charge_id')} as="select" value={chargeId} onChange={e => setChargeId(e.target.value)} options={[{ value: '', label: 'Choose rent month' }, ...(quote?.rent_charges || []).map(c => ({ value: c.id, label: `${c.billing_month} · ${money(c.amount)} (${c.status})` }))]} required />}<Button className="self-start h-[4.25rem] sm:col-start-2 lg:col-start-3" disabled={busy}>{busy ? 'Recording…' : 'Record cash payment'}</Button></form></Panel>
}
export function TenantPaymentsPage() {
  const { user } = useAuth()
  const [paymentPage, setPaymentPage] = useState(1)
  const payments = useApiResource(`/tenant/payments?per_page=25&page=${paymentPage}`); const rentals = useApiResource('/tenant/rentals'); const charges = useApiResource('/tenant/charges'); const advances = useApiResource('/tenant/advance'); const deposits = useApiResource('/tenant/security-deposit'); const [categories, setCategories] = useState([]); const [form, setForm] = useState({ rental_id: '', rent_charge_id: '', method: 'gcash', amount: '', paid_at: new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' }), reference_number: '' }); const [receipt, setReceipt] = useState(null); const [error, setError] = useState(''); const [fieldErrors, setFieldErrors] = useState({}); const [message, setMessage] = useState(''); const [busy, setBusy] = useState(false)
  const rentalCharges = (charges.data?.charges || []).filter(c => String(c.rental_id) === String(form.rental_id))
  const selectedCharge = rentalCharges.find(c => String(c.id) === String(form.rent_charge_id))
  const advanceRecord = (advances.data?.advance || []).find(a => String(a.rental_id) === String(form.rental_id))
  const depositRecord = (deposits.data?.deposits || []).find(d => String(d.rental_id) === String(form.rental_id))
  const advanceDue = Math.max(0, Number(advanceRecord?.required || 0) - Number(advanceRecord?.available_balance || 0))
  const depositDue = Math.max(0, Number(depositRecord?.required || 0) - Number(depositRecord?.received || 0))
  const rentDue = Number(selectedCharge?.amount || rentalCharges[0]?.amount || 0)
  const requiredTotal = (categories.includes('rent') ? rentDue : 0) + (categories.includes('advance') ? advanceDue : 0) + (categories.includes('security_deposit') ? depositDue : 0)
  const submissionStatuses = (rentals.data || []).flatMap(rental => ['advance', 'security_deposit'].flatMap(category => (rental.advance_deposit_payment_status?.[category] || []).filter(payment => payment.status === 'pending_verification' || Number(category === 'advance' ? rental.advance_due : rental.deposit_due) > 0).map(payment => ({ ...payment, category, rental_id: rental.id, room: rental.room?.room_number }))))
  const paymentsPending = (payments.data?.data || []).some(payment => payment.status === 'pending_verification') || submissionStatuses.some(payment => payment.status === 'pending_verification')
  useBackgroundRefresh(async () => (await Promise.all([payments.refreshSilently(), rentals.refreshSilently(), advances.refreshSilently(), deposits.refreshSilently(), charges.refreshSilently()])).every(Boolean), paymentsPending, 30000)
  function updateCategories(next) {
    const nextTotal = (next.includes('rent') ? rentDue : 0) + (next.includes('advance') ? advanceDue : 0) + (next.includes('security_deposit') ? depositDue : 0)
    setCategories(next)
    setForm(current => ({ ...current, amount: nextTotal > 0 ? String(nextTotal) : '' }))
  }
  const paymentHistory = payments.data?.data || []
  function printTenantReceipt(payment) {
    if (payment.status !== 'verified') return
    const rental = (rentals.data || []).find(item => String(item.id) === String(payment.rental_id))
    const landlord = rental?.landlord?.landlordProfile?.full_name || rental?.landlord?.name || 'RentFlow'
    void printSelectedDocument(createPaymentReceiptDocument(payment, { ...userDocumentContext(user, landlord), tenantName: user?.profile?.full_name || user?.name })).catch(() => setError('The receipt could not be created. Please try again.'))
  }
  function saveTenantReceipt(payment) {
    if (payment.status !== 'verified') return
    const rental = (rentals.data || []).find(item => String(item.id) === String(payment.rental_id))
    const landlord = rental?.landlord?.landlordProfile?.full_name || rental?.landlord?.name || 'RentFlow'
    void saveReportPdf(createPaymentReceiptDocument(payment, { ...userDocumentContext(user, landlord), tenantName: user?.profile?.full_name || user?.name })).catch(() => setError('The receipt PDF could not be created. Please try again.'))
  }
  const paymentHistoryColumns = [
    { key: 'id', label: 'Payment ID', render: payment => `#${payment.id}` },
    { key: 'payment_type', label: 'Covered Categories', render: payment => payment.payment_type === 'initial_payment' ? (payment.initial_allocations || []).map(allocation => allocation.category.replaceAll('_', ' ')).join(', ') : payment.payment_type.replaceAll('_', ' ') },
    { key: 'amount', label: 'Amount', render: payment => money(payment.amount) },
    { key: 'method', label: 'Method', render: payment => payment.method === 'bank_transfer' ? 'Bank' : payment.method },
    { key: 'reference_number', label: 'Reference Number', render: payment => payment.reference_number || '—' },
    { key: 'paid_at', label: 'Date', render: payment => formatDate(payment.paid_at) },
    { key: 'status', label: 'Status', render: payment => payment.status.replaceAll('_', ' ') },
    { key: 'receipt', label: 'Receipt', render: payment => <div className="flex flex-col gap-1">{payment.status === 'verified' && <><button type="button" className="text-burgundy underline" onClick={() => printTenantReceipt(payment)}>Print receipt</button><button type="button" className="text-burgundy underline" onClick={() => saveTenantReceipt(payment)}>Save receipt PDF</button></>}{['gcash', 'bank_transfer'].includes(payment.method) && (payment.submission ? <AuthenticatedFileButton path={`/api/files/payment-submissions/${payment.id}`} filename={payment.submission.original_name}>View uploaded proof</AuthenticatedFileButton> : <span className="text-[#806f72]">Proof unavailable</span>)}</div> },
  ]
  async function submit(event) {
    event.preventDefault()
    if (busy) return
    if (!categories.length) { setError('Select at least one payment category.'); return }
    if (requiredTotal === 0) { setError('Nothing is due for the selected categories.'); return }
    if (!Number.isInteger(Number(form.amount)) || Number(form.amount) !== requiredTotal) { setError(`Full payment amount must match ${money(requiredTotal)}.`); return }
    const duplicatePending = submissionStatuses.filter(item => String(item.rental_id) === String(form.rental_id) && item.status === 'pending_verification' && categories.includes(item.category))
    let allowPendingDuplicate = false
    if (duplicatePending.length) {
      const detail = duplicatePending.map(item => `${item.category === 'security_deposit' ? 'Deposit' : 'Advance'} ${money(item.amount)} (${formatDate(item.paid_at)})`).join(', ')
      allowPendingDuplicate = await confirmInApp({ title: 'Payment Already Submitted', message: `${detail} is still waiting for landlord verification. Submit another payment for the selected category anyway? The amount will remain due until a payment is verified.`, confirmLabel: 'Submit Another Payment' })
      if (!allowPendingDuplicate) return
    }
    setBusy(true); setError(''); setFieldErrors({}); setMessage('')
    const body = new FormData()
    Object.entries(form).forEach(([k, v]) => v && body.append(k, v))
    categories.forEach(category => body.append('categories[]', category))
    if (allowPendingDuplicate) body.append('allow_pending_duplicate', '1')
    if (receipt) body.append('receipt', receipt)
    try {
      await upload('/tenant/payments/bundle', body)
      setMessage('Submitted successfully.')
      setForm({ rental_id: '', rent_charge_id: '', method: 'gcash', amount: '', paid_at: new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' }), reference_number: '' })
      setCategories([]); setReceipt(null); event.target.reset()
      await payments.reload(); await charges.reload(); await advances.reload(); await deposits.reload(); await rentals.reload()
    } catch (failure) { setFieldErrors(failure.errors || {}); setError(getFormErrorSummary(failure, ['categories', 'rental_id', 'rent_charge_id', 'method', 'amount', 'paid_at', 'reference_number', 'receipt'])) }
    finally { setBusy(false) }
  }
  return <div className="space-y-5">
    <h1 className="font-display text-3xl text-burgundy">Payments</h1>
    {err(error || payments.error || rentals.error || charges.error || advances.error || deposits.error)}
    {message && <p className="text-sm text-green-800">{message}</p>}
    {submissionStatuses.length > 0 && <Panel title="Advance and deposit payment status"><div className="space-y-2">{submissionStatuses.map(item => <p key={`${item.payment_id}-${item.category}`} className={`rounded-lg p-3 text-sm ${item.status === 'pending_verification' ? 'bg-amber-50 text-amber-900' : 'bg-red-50 text-red-800'}`}>{item.status === 'pending_verification' ? 'Payment submitted - waiting for landlord verification' : 'Payment rejected'} · Room {item.room || '—'} · {item.category === 'security_deposit' ? 'Deposit' : 'Advance'} {money(item.amount)} · {formatDate(item.paid_at)}{item.status === 'rejected' && ` · Due again: ${money(item.category === 'advance' ? (rentals.data || []).find(rental => String(rental.id) === String(item.rental_id))?.advance_due || 0 : (rentals.data || []).find(rental => String(rental.id) === String(item.rental_id))?.deposit_due || 0)}`}</p>)}</div></Panel>}
    <Panel title="Submit GCash or bank transfer" className="print:hidden">
      <form onSubmit={submit} className="grid gap-3 sm:grid-cols-2">
        <fieldset className="rounded-xl border border-[#702f4330] p-3 sm:col-span-2"><legend className="px-1 text-sm font-medium">Payment Category</legend><div className="grid gap-2 sm:grid-cols-3">{[['rent', 'Monthly Bill', rentDue], ['advance', 'Advance', advanceDue], ['security_deposit', 'Deposit', depositDue]].map(([value, label, due]) => <label key={value} className={`flex items-center gap-2 rounded-lg bg-cream/50 p-3 text-sm ${Number(due) <= 0 ? 'opacity-60' : ''}`}><input type="checkbox" checked={categories.includes(value)} disabled={Number(due) <= 0} onChange={event => { if (value === 'rent' && event.target.checked && !form.rent_charge_id && rentalCharges[0]) setForm(current => ({ ...current, rent_charge_id: String(rentalCharges[0].id) })); updateCategories(event.target.checked ? [...categories, value] : categories.filter(item => item !== value)) }} />{label} <span className="ml-auto text-xs text-[#806f72]">{Number(due) <= 0 ? 'Nothing due' : money(due)}</span></label>)}</div>{getFieldError(fieldErrors, 'categories') && <p role="alert" className="mt-1 text-xs text-red-700">{getFieldError(fieldErrors, 'categories')}</p>}</fieldset>
        <Field label="Choose rental" name="rental_id" error={getFieldError(fieldErrors, 'rental_id')} as="select" value={form.rental_id} onChange={event => { setForm(current => ({ ...current, rental_id: event.target.value, rent_charge_id: '', amount: '' })); setCategories([]) }} options={[{ value: '', label: 'Choose rental' }, ...(rentals.data || []).filter(rental => ['active', 'move_in_pending'].includes(rental.status)).map(rental => ({ value: rental.id, label: `Room ${rental.room?.room_number}` }))]} required />
        {categories.includes('rent') && <Field label="Unpaid rent charge (required for Monthly Bill)" name="rent_charge_id" error={getFieldError(fieldErrors, 'rent_charge_id')} as="select" value={form.rent_charge_id} onChange={event => { const selected = rentalCharges.find(charge => String(charge.id) === event.target.value); const total = (selected ? Number(selected.amount) : 0) + (categories.includes('advance') ? advanceDue : 0) + (categories.includes('security_deposit') ? depositDue : 0); setForm(current => ({ ...current, rent_charge_id: event.target.value, amount: total > 0 ? String(total) : '' })) }} options={[{ value: '', label: 'Choose due month' }, ...rentalCharges.map(charge => ({ value: charge.id, label: `${charge.billing_month} · Room ${charge.room} · ${money(charge.amount)} (${charge.status})` }))]} required />}
        <Field label="Payment method" name="method" error={getFieldError(fieldErrors, 'method')} as="select" value={form.method} onChange={event => setForm({ ...form, method: event.target.value })} options={[{ value: 'gcash', label: 'GCash' }, { value: 'bank_transfer', label: 'Bank Transfer' }]} />
        <Field label="Full Payment Amount (PHP)" name="amount" error={getFieldError(fieldErrors, 'amount')} type="text" inputMode="numeric" pattern="[0-9]+" value={form.amount} onChange={event => { if (/^\d*$/.test(event.target.value)) setForm({ ...form, amount: event.target.value }) }} required />
        <p className="text-sm text-[#806f72] sm:col-span-2">Required total for selected categories: <strong className="text-burgundy">{money(requiredTotal)}</strong></p>
        <Field label="Date Paid" name="paid_at" error={getFieldError(fieldErrors, 'paid_at')} type="date" value={form.paid_at} onChange={event => setForm({ ...form, paid_at: event.target.value })} required />
        <Field label="Reference Number" name="reference_number" error={getFieldError(fieldErrors, 'reference_number')} value={form.reference_number} onChange={event => setForm({ ...form, reference_number: event.target.value })} />
        <Field label="Receipt image or PDF" name="receipt" error={getFieldError(fieldErrors, 'receipt')} type="file" accept="image/jpeg,image/png,application/pdf" onChange={event => setReceipt(event.target.files?.[0])} required />
        <Button disabled={busy || requiredTotal <= 0}>{busy ? 'Submitting…' : 'Submit for verification'}</Button>
      </form>
    </Panel>
    <Panel title="Payment history">
      {payments.loading ? 'Loading payments…' : <>
        <DataTable rows={paymentHistory} empty="No payments submitted yet." columns={paymentHistoryColumns} />
        {(payments.data?.last_page || 1) > 1 && <div className="mt-4 flex items-center justify-between text-sm"><span>Page {payments.data?.current_page} of {payments.data?.last_page} · {payments.data?.total} payments</span><div className="flex gap-2"><Button variant="secondary" disabled={!payments.data?.prev_page_url} onClick={() => setPaymentPage(value => Math.max(1, value - 1))}>Previous</Button><Button variant="secondary" disabled={!payments.data?.next_page_url} onClick={() => setPaymentPage(value => value + 1)}>Next</Button></div></div>}
      </>}
    </Panel>
  </div>
}
export function TenantRentalPage() {
  const resource = useApiResource('/tenant/rentals')
  const hasPendingSubmission = (resource.data || []).some(rental => ['advance', 'security_deposit'].some(category => (rental.advance_deposit_payment_status?.[category] || []).some(payment => payment.status === 'pending_verification')))
  useBackgroundRefresh(resource.refreshSilently, hasPendingSubmission, 30000)
  return <div className="space-y-5"><h1 className="font-display text-3xl text-burgundy">My Rental</h1>{err(resource.error)}{(resource.data || []).map(r => { const label = (r.landlord?.landlord_profile?.gender || r.landlord?.landlordProfile?.gender) === 'Female' ? 'Landlady' : 'Landlord'; return <Panel key={r.id} title="My Rental"><div className="grid gap-3 text-sm sm:grid-cols-2"><p>Room Number<strong className="mt-1 block text-burgundy">{r.room?.room_number || 'Room information missing'}</strong></p><p>Rental Status<strong className="mt-1 block capitalize text-burgundy">{r.status.replaceAll('_', ' ')}</strong></p><p>Move-in Date<strong className="mt-1 block text-burgundy">{formatDate(r.actual_move_in_date || r.planned_move_in_date)}</strong></p><p>Monthly Rent<strong className="mt-1 block text-burgundy">{money(r.monthly_rent)}</strong></p><TenantAdvanceDepositStatus rental={r} category="advance" label="Advance" due={r.advance_due} /><TenantAdvanceDepositStatus rental={r} category="security_deposit" label="Deposit" due={r.deposit_due} /><p>Advance required {money(r.advance_required)}, received {money(r.advance_received)}</p><p>Deposit required {money(r.security_deposit_required)}, received {money(r.deposit_received)}</p><p>{label}<strong className="mt-1 block text-burgundy">{r.landlord?.landlord_profile?.full_name || r.landlord?.landlordProfile?.full_name || r.landlord?.name || 'Landlord information missing'}</strong></p></div></Panel> })}</div>
}
export function TenantAdvancePage() {
  const resource = useApiResource('/tenant/advance'); const charges = useApiResource('/tenant/charges'); const [error, setError] = useState('')
  async function requestUsage(charge) { setError(''); try { await api('/tenant/advance/usage', { method: 'POST', body: { rent_charge_id: charge.id } }); notifySuccess('Submitted successfully.') } catch (e) { setError(e.message) } }
  return <div className="space-y-5"><h1 className="font-display text-3xl text-burgundy">Advance Payment</h1>{err(error || resource.error || charges.error)}{(resource.data?.advance || []).map(item => { const eligible = (charges.data?.charges || []).filter(charge => Number(charge.rental_id) === Number(item.rental_id) && Number(charge.amount) === Number(item.available_balance)); return <Panel key={item.rental_id} title="Advance Payment"><div className="grid gap-2 rounded-xl bg-cream/50 p-4 text-sm sm:grid-cols-2"><p>Rental #{item.rental_id}</p><p>Required Amount: <strong>{money(item.required)}</strong></p><p>Amount Received: <strong>{money(item.received)}</strong></p><p className="text-base font-bold text-burgundy">Available Balance: {money(item.available_balance)}</p></div><p className="mt-4 text-sm leading-6">You can request to use your available advance payment for an eligible unpaid or overdue rent. Your Landlord/Landlady must approve the request.</p>{eligible.map(charge => <div key={charge.id} className="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-xl bg-cream p-3 text-sm"><span>{charge.billing_month} due {formatDate(charge.due_date)} ? {money(charge.amount)} ({charge.status})</span><Button onClick={() => requestUsage(charge)}>Request advance use</Button></div>)}</Panel> })}</div>
}
export function TenantDepositPage() {
  const resource = useApiResource('/tenant/security-deposit')
  return <div className="space-y-5"><h1 className="font-display text-3xl text-burgundy">Security Deposit</h1>{err(resource.error)}{(resource.data?.deposits || []).map(item => <Panel key={item.rental_id} title="Security Deposit"><div className="grid gap-2 rounded-xl bg-cream/50 p-4 text-sm sm:grid-cols-2"><p>Rental #{item.rental_id}</p><p>Required Amount: <strong>{money(item.required)}</strong></p><p>Amount Received: <strong>{money(item.received)}</strong></p><p>Total Deductions: <strong>{money(item.deductions)}</strong></p><p className="text-base font-bold text-burgundy">Refundable Balance: {money(item.refundable)}</p></div><ul className="mt-3 list-inside list-disc text-sm">{(item.deduction_records || []).map(d => <li key={d.id}>{d.reason} ? {money(d.amount)}</li>)}</ul></Panel>)}</div>
}
export function ConcernsPage({ tenant = false }) {
  const [deleteCandidate, setDeleteCandidate] = useState(null)
  const endpoint = tenant ? '/tenant/concerns' : '/landlord/concerns'; const resource = useApiResource(endpoint)
  const [form, setForm] = useState({ subject: '', description: '' }); const [error, setError] = useState(''); const [busy, setBusy] = useState(false); const [selected, setSelected] = useState(null); const [status, setStatus] = useState('pending'); const [response, setResponse] = useState('')
  async function submit(e) { e.preventDefault(); if (busy) return; setError(''); setBusy(true); try { await api(endpoint, { method: 'POST', body: form }); setForm({ subject: '', description: '' }); await resource.reload(); notifySuccess('Concern submitted successfully.') } catch (x) { setError(x.message || 'Something went wrong. Please try again.') } finally { setBusy(false) } }
  function openUpdate(row) { setSelected(row); setStatus(row.status === 'resolved' ? 'resolved' : 'pending'); setResponse(row.landlord_response || '') }
  async function update() { if (!selected || busy) return; setError(''); setBusy(true); try { await api(`/landlord/concerns/${selected.id}`, { method: 'PATCH', body: { landlord_response: response, status } }); setSelected(null); await resource.reload(); notifySuccess('Concern status updated successfully.') } catch (x) { setError(x.message || 'Something went wrong. Please try again.') } finally { setBusy(false) } }
  async function deleteConcern() { if (!deleteCandidate || busy) return; setBusy(true); setError(''); try { await api(`/landlord/concerns/${deleteCandidate.id}`, { method: 'DELETE' }); setDeleteCandidate(null); await resource.reload(); notifySuccess('Concern moved to Trash.') } catch (failure) { setError(failure.message || 'Could not move this concern to Trash.') } finally { setBusy(false) } }
  const rows = resource.data?.data || []; const visibleRows = tenant ? rows : rows.filter(row => row.status !== 'resolved'); const resolvedRows = rows.filter(row => row.status === 'resolved')
  return <div className="space-y-5"><h1 className="font-display text-3xl text-burgundy">Tenant Concerns</h1>{err(error || resource.error)}{tenant && <Panel title="Submit a concern"><form onSubmit={submit} className="space-y-3"><Field label="Subject" value={form.subject} onChange={e => setForm({ ...form, subject: e.target.value })} required /><Field as="textarea" rows={4} label="Description" value={form.description} onChange={e => setForm({ ...form, description: e.target.value })} required /><Button disabled={busy}>{busy ? 'Submitting…' : 'Submit concern'}</Button></form></Panel>}<Panel title={tenant ? 'Concern history' : 'Unresolved concerns'}>{resource.loading ? 'Loading concerns…' : visibleRows.length ? <div className="space-y-4">{visibleRows.map(row => <article key={row.id} className="min-w-0 rounded-xl border border-[#702f4318] bg-white p-4"><div className="flex flex-wrap items-start justify-between gap-3"><div className="min-w-0 flex-1"><h2 className="rf-wrap-anywhere font-semibold text-burgundy">{row.subject}</h2>{!tenant && <p className="mt-1 text-sm text-[#6e5c60]">{row.tenant?.name || 'Tenant'} · Room {row.rental?.room?.room_number || 'Room information missing'}</p>}<p className="mt-1 text-xs text-[#806f72]">Submitted {formatDate(row.created_at)} · <span className="capitalize">{row.status}</span></p></div>{!tenant && <div className="flex gap-2"><Button className="px-3 py-2" onClick={() => openUpdate(row)}>Respond / Update</Button><Button variant="danger" className="px-3 py-2" onClick={() => setDeleteCandidate(row)}>Delete</Button></div>}</div><p className="rf-wrap-anywhere mt-3 text-sm leading-6 text-[#4e3b40]">{row.description}</p>{row.landlord_response && <p className="mt-3 break-words rounded-lg bg-cream/70 p-3 text-sm [overflow-wrap:anywhere]"><strong>Landlord response:</strong> {row.landlord_response}</p>}</article>)}</div> : <p className="text-sm text-[#806f72]">No concerns.</p>}</Panel>{!tenant && resolvedRows.length > 0 && <Panel title="Resolved concern history"><div className="space-y-4">{resolvedRows.map(row => <article key={row.id} className="min-w-0 rounded-xl border border-[#702f4318] p-4"><div className="flex items-start justify-between gap-3"><p className="whitespace-normal break-words font-semibold text-burgundy [overflow-wrap:anywhere]">{row.subject} · {row.tenant?.name || 'Tenant'} · Room {row.rental?.room?.room_number || 'Room information missing'}</p><Button variant="danger" className="shrink-0 px-3 py-2" onClick={() => setDeleteCandidate(row)}>Delete</Button></div><p className="mt-1 text-xs text-[#806f72]">Submitted {formatDate(row.created_at)} · Resolved</p><p className="mt-3 whitespace-pre-wrap break-words text-sm leading-6 [overflow-wrap:anywhere]">{row.description}</p>{row.landlord_response && <p className="mt-2 break-words text-sm [overflow-wrap:anywhere]">{row.landlord_response}</p>}</article>)}</div></Panel>}{deleteCandidate && <ConfirmDialog title="Delete Tenant Concern" message="Move this concern to Trash? Its full history will be preserved." confirmLabel="Move to Trash" busy={busy} onCancel={() => { if (!busy) setDeleteCandidate(null) }} onConfirm={deleteConcern} />}{selected && <ConfirmDialog title="Respond / Update" message="Choose Pending to keep this concern active, or Resolved to close it." confirmLabel="Save" busy={busy} onCancel={() => setSelected(null)} onConfirm={update}><label className="block text-sm">Status<select className="mt-1 w-full rounded-xl border border-[#702f4330] p-2" value={status} onChange={event => setStatus(event.target.value)}><option value="pending">Pending</option><option value="resolved">Resolved</option></select></label><label className="mt-3 block text-sm">Response<textarea className="mt-1 w-full rounded-xl border border-[#702f4330] p-3" rows={4} value={response} onChange={event => setResponse(event.target.value)} /></label></ConfirmDialog>}</div>
}

export function NotificationsPage() { const resource = useApiResource('/notifications'); const [error,setError] = useState(''); async function read(id) { setError(''); try { await api('/notifications/' + id + '/read', { method: 'POST' }); await resource.reload() } catch (failure) { setError(failure.message) } } return <div className="space-y-5"><h1 className="font-display text-3xl text-burgundy">Notifications</h1>{err(error || resource.error)}<Panel title={'Recent notifications - ' + (resource.data?.unread_count || 0) + ' unread'}><DataTable rows={resource.data?.notifications?.data || []} empty="No notifications." columns={[{ key: 'data', label: 'Notification', render: item => <div><strong className="block text-burgundy">{item.data?.title || 'Update'}{item.data?.simulated && <span className="ml-2 rounded-full bg-cream px-2 py-0.5 text-xs">TEST</span>}</strong><span>{item.data?.message || ''}</span>{item.data?.reminder_type === 'rent_charge' && <Link to={item.data?.url || '/tenant/payments'} className="mt-2 block font-semibold text-burgundy underline">View Monthly Bills</Link>}</div> }, { key: 'created_at', label: 'Received' }, { key: 'read_at', label: 'Status', render: item => item.data?.resolved_at ? 'Resolved' : item.data?.superseded_at ? 'Rescheduled' : item.read_at ? 'Read' : <button className="text-burgundy underline" onClick={() => read(item.id)}>Mark read</button> }]} /></Panel></div> }
export function AnnouncementsPage({ tenant = false }) {
  const endpoint = tenant ? '/tenant/announcements' : '/landlord/announcements'; const resource = useApiResource(endpoint)
  const [form, setForm] = useState({ title: '', body: '', status: 'draft' }); const [error, setError] = useState(''); const [deleting, setDeleting] = useState(null)
  async function submit(e) { e.preventDefault(); try { await api(endpoint, { method: 'POST', body: form }); setForm({ title: '', body: '', status: 'draft' }); await resource.reload(); if (!tenant) notifySuccess('Announcement posted successfully.'); else notifySuccess('Updated successfully.') } catch (x) { setError(x.message) } }
  async function action(row, kind = '') { if (tenant) { try { await api(`/tenant/announcements/${row.id}/read`, { method: 'POST' }); await resource.reload() } catch (x) { setError(x.message) }; return }; if (kind === 'publish' || (row.status === 'draft' && !kind)) { try { await api(`/landlord/announcements/${row.id}/publish`, { method: 'POST' }); await resource.reload() } catch (x) { setError(x.message) }; return }; if (!await confirmInApp({ title: 'Delete Announcement', message: 'Are you sure you want to delete this announcement?', confirmLabel: 'Delete' })) return; setDeleting(row.id); try { await api(`/landlord/announcements/${row.id}`, { method: 'DELETE' }); await resource.reload(); notifySuccess('Deleted successfully.') } catch (x) { setError(x.message) } finally { setDeleting(null) } }
  return <div className="space-y-5"><h1 className="font-display text-3xl text-burgundy">Announcements</h1>{err(error || resource.error)}{!tenant && <Panel title="Create announcement"><form onSubmit={submit} className="space-y-3"><Field label="Title" value={form.title} onChange={e => setForm({ ...form, title: e.target.value })} required /><Field as="textarea" rows={4} label="Message" value={form.body} onChange={e => setForm({ ...form, body: e.target.value })} required /><Field as="select" label="Save as" value={form.status} onChange={e => setForm({ ...form, status: e.target.value })} options={[{ value: 'draft', label: 'Draft' }, { value: 'published', label: 'Publish to all active tenants' }]} /><Button>Save announcement</Button></form></Panel>}<Panel title={tenant ? 'Tenant announcements' : 'Your announcements'}><DataTable rows={resource.data?.data || []} empty="No announcements." columns={[{ key: 'title', label: 'Title', render: row => <span className="rf-wrap-anywhere">{row.title}</span> }, { key: 'status', label: 'Status' }, { key: 'body', label: 'Message', render: row => <span className="rf-wrap-anywhere">{row.body}</span> }, { key: 'created_at', label: tenant ? 'Published' : 'Created' }, { key: 'actions', label: tenant ? 'Read status' : 'Actions', render: row => tenant ? row.recipients?.[0]?.read_at ? 'Read' : <button className="text-burgundy underline" onClick={() => action(row)}>Mark as Read</button> : <div className="flex gap-3">{row.status === 'draft' && <button className="text-burgundy underline" onClick={() => action(row, 'publish')}>Publish</button>}<button disabled={deleting === row.id} className="text-red-700 underline disabled:opacity-50" onClick={() => action(row, 'delete')}>{deleting === row.id ? 'Deleting…' : 'Delete'}</button></div> }]} /></Panel></div>
}

export function TrashPage() {
  const resource = useApiResource('/landlord/trash')
  const [selected, setSelected] = useState(null)
  const [viewing, setViewing] = useState(null)
  const [action, setAction] = useState('')
  const [filter, setFilter] = useState('all')
  const [search, setSearch] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  async function confirmAction() {
    if (!selected || busy) return
    setBusy(true); setError('')
    try {
      if (action === 'restore') await api(`/landlord/trash/${selected.type}/${selected.id}/restore`, { method: 'POST' })
      else await api(`/landlord/trash/${selected.type}/${selected.id}`, { method: 'DELETE' })
      await resource.reload()
      notifySuccess(action === 'restore' ? `${selected.section} item restored successfully.` : 'Item permanently deleted.')
      setSelected(null); setAction('')
    } catch (failure) { setError(failure.message) } finally { setBusy(false) }
  }
  const allRows = resource.data?.data || []
  const rows = allRows.filter(row => (filter === 'all' || row.type === filter) && `${row.name} ${row.section} ${row.type}`.toLowerCase().includes(search.trim().toLowerCase()))
  return <div className="space-y-5"><h1 className="font-display text-3xl text-burgundy">Trash</h1>{err(error || resource.error)}<Panel title="Deleted items" subtitle="Most items are retained for 30 days; tenant concerns and their response history stay in Trash until restored."><div className="mb-4 grid gap-3 sm:grid-cols-2"><Field label="Search deleted items" value={search} onChange={event => setSearch(event.target.value)} placeholder="Search by name or section" /><Field as="select" label="Item type" value={filter} onChange={event => setFilter(event.target.value)} options={[{ value: 'all', label: 'All types' }, { value: 'announcement', label: 'Announcements' }, { value: 'tenant', label: 'Tenants' }, { value: 'room', label: 'Rooms' }, { value: 'rental', label: 'Rental history' }, { value: 'tenant_concern', label: 'Tenant concern' }]} /></div><DataTable rows={rows} empty="Trash is empty." columns={[{ key: 'name', label: 'Name' }, { key: 'section', label: 'Original section' }, { key: 'type', label: 'Type', render: row => row.type.replaceAll('_', ' ') }, { key: 'deleted_at', label: 'Deleted', render: row => formatDate(row.deleted_at) }, { key: 'actions', label: 'Actions', render: row => <div className="flex flex-wrap items-center gap-3">{row.type === 'tenant_concern' && <button className="text-burgundy underline" onClick={() => setViewing(row)}>View</button>}<button className="text-burgundy underline" onClick={() => { setSelected(row); setAction('restore') }}>Restore</button>{row.can_permanently_delete && <button className="text-red-700 underline" onClick={() => { setSelected(row); setAction('permanent') }}>Delete Permanently</button>}</div> }]} /></Panel>{selected && <ConfirmDialog title={action === 'restore' ? `Restore ${selected.type.replaceAll('_', ' ')}` : 'Permanently Delete Item?'} message={action === 'restore' ? `Restore “${selected.name}” to ${selected.section}?` : 'Are you sure you want to permanently delete this item and its associated records? This action cannot be undone.'} confirmLabel={action === 'restore' ? 'Restore' : 'Delete Permanently'} busy={busy} onCancel={() => { if (!busy) { setSelected(null); setAction('') } }} onConfirm={confirmAction} />}{viewing && <div className="fixed inset-0 z-[120] grid place-items-center bg-black/50 p-4"><section role="dialog" aria-modal="true" aria-labelledby="trash-concern-title" className="max-h-[85vh] w-full max-w-2xl overflow-y-auto rounded-2xl border border-[#702f4330] bg-white p-5 text-[#34252a] shadow-xl"><div className="flex items-start justify-between gap-3"><div><p className="text-xs font-bold uppercase tracking-wider text-[#9a5e70]">Deleted tenant concern</p><h2 id="trash-concern-title" className="mt-1 font-display text-2xl text-burgundy">{viewing.subject}</h2></div><button type="button" onClick={() => setViewing(null)}>Close</button></div><p className="mt-3 text-sm text-[#6e5c60]">{viewing.tenant_name} · Room {viewing.room_number || 'Room information missing'} · Submitted {formatDate(viewing.submitted_at)}</p><p className="mt-4 whitespace-pre-wrap break-words rounded-xl bg-cream/60 p-4 text-sm leading-6">{viewing.description}</p>{viewing.landlord_response && <p className="mt-3 whitespace-pre-wrap break-words rounded-xl border border-[#702f4318] p-4 text-sm leading-6"><strong className="text-burgundy">Landlord response:</strong> {viewing.landlord_response}</p>}</section></div>}</div>
}

export function CalendarPage() {
  const resource = useApiResource('/landlord/calendar')
  const formRef = useRef(null)
  const [selectedDate, setSelectedDate] = useState('')
  const [savedDate, setSavedDate] = useState('')
  const [saving, setSaving] = useState(false)
  const [saveError, setSaveError] = useState('')
  const [saveMessage, setSaveMessage] = useState('')
  const [confirmFutureDate, setConfirmFutureDate] = useState(false)
  const [confirmDateError, setConfirmDateError] = useState('')
  const saveInFlight = useRef(false)
  useEffect(() => {
    if (!resource.data?.system_date || savedDate) return
    const initialSystemDate = resource.data.system_date
    queueMicrotask(() => {
      setSavedDate(initialSystemDate)
      setSelectedDate(initialSystemDate)
    })
  }, [resource.data?.system_date, savedDate])
  function saveSelectedDate(event) {
    event.preventDefault()
    if (saveInFlight.current) return
    if (!parseDateOnly(selectedDate)) {
      setSaveError('Choose a valid calendar date before saving.')
      return
    }
    if (selectedDate > todayInManila()) {
      setConfirmDateError('')
      setSaveError('')
      setConfirmFutureDate(true)
      return
    }
    setConfirmFutureDate(false)
    setConfirmDateError('')
    void saveDate()
  }
  async function saveDate() {
    if (saveInFlight.current) return
    const dateToSave = selectedDate
    if (!parseDateOnly(dateToSave)) {
      const message = 'Choose a valid calendar date before saving.'
      if (confirmFutureDate) setConfirmDateError(message)
      else setSaveError(message)
      return
    }
    saveInFlight.current = true
    setSaving(true)
    setSaveError('')
    setConfirmDateError('')
    setSaveMessage('')
    try {
      const result = await api('/landlord/calendar/system-date', { method: 'PUT', body: buildSystemDateRequestBody(dateToSave) })
      const message = `Generated ${result.generated ?? 0} rent charges. ${result.notified ?? 0} tenants notified. Saved date: ${formatCalendarDate(result.date)}.`
      setSavedDate(result.date)
      setSelectedDate(result.date)
      setConfirmFutureDate(false)
      setSaveMessage(message)
      notifySuccess(message)
      await resource.reload()
    } catch (failure) {
      const message = failure.message || 'The system date could not be saved. Please try again.'
      if (confirmFutureDate) setConfirmDateError(message)
      else setSaveError(message)
    } finally {
      saveInFlight.current = false
      setSaving(false)
    }
  }
  function resetToToday() {
    setSelectedDate(today)
    setSaveMessage('')
    setSaveError('')
    setConfirmDateError('')
    setConfirmFutureDate(false)
    window.requestAnimationFrame(() => formRef.current?.requestSubmit())
  }
  const calendarDate = value => {
    const raw = String(value || '')
    if (/^\d{4}-\d{2}-\d{2}$/.test(raw)) return raw
    const parsed = new Date(raw)
    return Number.isNaN(parsed.getTime()) ? raw.slice(0, 10) : parsed.toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' })
  }
  const systemDate = savedDate || resource.data?.system_date
  const today = todayInManila()
  const rowsById = new Map()
  for (const charge of resource.data?.rent_charges || []) {
    if (!charge.due_date || !['unpaid', 'overdue', 'upcoming'].includes(charge.status)) continue
    const id = `rent-${charge.rental?.id || charge.rental_id || charge.id}-${charge.billing_month || charge.id}`
    const date = calendarDate(charge.due_date)
    const title = `${charge.rental?.tenant_full_name || 'Tenant unavailable'} · Room ${charge.rental?.room?.room_number || 'Unknown'} · ${money(charge.amount)}`
    const existing = rowsById.get(id)
    if (existing && !existing.projected && charge.projected) continue
    rowsById.set(id, { id, type: date < systemDate ? 'Overdue' : date === systemDate ? 'Due today' : 'Rent due', title, date: formatCalendarDate(date, 'numeric'), sortDate: date, projected: Boolean(charge.projected), rent: true })
  }
  for (const rental of resource.data?.move_schedules || []) {
    if (!['invitation_pending', 'move_in_pending', 'active', 'move_out_pending'].includes(rental.status)) continue
    const title = `${rental.tenant || 'Tenant unavailable'} · Room ${rental.room || 'Unknown'}`
    if (rental.planned_move_in_date && ['invitation_pending', 'move_in_pending'].includes(rental.status)) { const date = calendarDate(rental.planned_move_in_date); rowsById.set(`move-in-${rental.rental_id}`, { id: `move-in-${rental.rental_id}`, type: 'Move-in', title, date: formatCalendarDate(date, 'numeric'), sortDate: date }) }
    if (rental.planned_move_out_date && ['active', 'move_out_pending'].includes(rental.status)) { const date = calendarDate(rental.planned_move_out_date); rowsById.set(`move-out-${rental.rental_id}`, { id: `move-out-${rental.rental_id}`, type: 'Move-out', title, date: formatCalendarDate(date, 'numeric'), sortDate: date }) }
  }
  const rows = [...rowsById.values()].sort((a, b) => a.sortDate.localeCompare(b.sortDate) || a.title.localeCompare(b.title))
  return <div className="space-y-5"><h1 className="font-display text-3xl text-burgundy">Calendar</h1>{err(saveError || resource.error)}{systemDate && systemDate !== today && <p role="status" className="rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950">Test date active: {formatCalendarDate(systemDate)}</p>}
    <Panel title="Upcoming Due Dates and Moves"><DataTable rows={rows} empty="No scheduled dates." columns={[{ key: 'date', label: 'Date' }, { key: 'type', label: 'Event' }, { key: 'title', label: 'Details' }]} /></Panel>
    <Panel title="Automatic Tenant Reminders"><form ref={formRef} onSubmit={saveSelectedDate} className="flex flex-wrap items-end gap-3"><div><Field label="RentFlow system date" type="date" value={selectedDate} onChange={event => { setSelectedDate(event.target.value); setSaveMessage(''); setSaveError('') }} required />{parseDateOnly(selectedDate) && <p className="mt-1 text-xs text-[#806f72]">Selected: {formatCalendarDate(selectedDate, 'long')}</p>}</div><Button disabled={saving || !selectedDate}>{saving ? 'Saving…' : 'Save'}</Button><Button type="button" variant="secondary" disabled={saving || selectedDate === today && systemDate === today} onClick={() => resetToToday()}>Reset to today</Button></form>{saveMessage && <p role="status" className="mt-3 text-sm text-[#4e3b40]">{saveMessage}</p>}</Panel>
    {confirmFutureDate && <ConfirmDialog title="Confirm test date" message={`This creates real rent charges and notifications for your tenants up to ${formatCalendarDate(selectedDate)}. Continue?`} error={confirmDateError} confirmLabel="Continue" busy={saving} onCancel={() => setConfirmFutureDate(false)} onConfirm={() => saveDate()} />}
    </div>
}
export function ReportsPage() {
  const [type, setType] = useState('tenant_record'); const [selected, setSelected] = useState(null); const [exportError, setExportError] = useState('')
  const { user } = useAuth()
  const [filters, setFilters] = useState({ from: '', to: '', tenant: '', room: '' })
  const query = new URLSearchParams({ type })
  if (type === 'move_out_settlements') {
    Object.entries(filters).forEach(([key, value]) => { if (value) query.set(key, value) })
  }
  const queryString = query.toString()
  const resource = useApiResource(`/landlord/reports?${queryString}`)
  const rows = resource.data?.rows?.data || resource.data?.rows || []
  const exportDocument = async kind => {
    setExportError('')
    const title = selected ? 'Individual Tenant Record' : type === 'move_out_settlements' ? 'Move-out Settlements' : type === 'all_payment_record' ? 'All Payment Record' : type === 'individual_record' ? 'Individual Record' : 'Tenant Record'
    try {
      let reportRows = selected ? [selected] : []
      if (!selected) {
        const firstPage = await api(`/landlord/reports?${queryString}&page=1`)
        reportRows = [...(firstPage.rows?.data || firstPage.rows || [])]
        for (let nextPage = 2; nextPage <= (firstPage.rows?.last_page || 1); nextPage += 1) {
          const result = await api(`/landlord/reports?${queryString}&page=${nextPage}`)
          reportRows.push(...(result.rows?.data || result.rows || []))
        }
      }
      const tenantColumns = [
        { key: 'full_name', label: 'Full Name' }, { key: 'address', label: 'Address' },
        { key: 'contact_number', label: 'Contact Number' }, { key: 'email', label: 'Email' }, { key: 'gender', label: 'Gender' },
      ]
      const rentalColumns = [
        { key: 'full_name', label: 'Full Name' }, { key: 'room', label: 'Room' }, { key: 'room_type', label: 'Room Type' },
        { key: 'room_amount', label: 'Room Amount', align: 'right' }, { key: 'regular_monthly', label: 'Regular Monthly', align: 'right' },
        { key: 'move_in_date', label: 'Date of Move-in' }, { key: 'move_out_date', label: 'Date of Move-out' }, { key: 'status_label', label: 'Status' },
      ]
      const settlementColumns = [
        { key: 'tenant_name', label: 'Tenant' }, { key: 'room', label: 'Room' }, { key: 'move_out_date', label: 'Move-out Date' },
        { key: 'original_advance_amount', label: 'Original Advance', align: 'right' },
        { key: 'original_security_deposit_amount', label: 'Original Security Deposit', align: 'right' },
        { key: 'advance_used', label: 'Advance Used', align: 'right' }, { key: 'total_deductions', label: 'Total Deductions', align: 'right' },
        { key: 'remaining_refund', label: 'Remaining Refund', align: 'right' },
        { key: 'deduction_breakdown', label: 'Deduction Breakdown' },
      ]
      let section
      if (selected) {
        section = { heading: 'Tenant details', fields: [
          { label: 'Full name', value: selected.full_name }, { label: 'Address', value: selected.address },
          { label: 'Contact number', value: selected.contact_number }, { label: 'Email', value: selected.email },
          { label: 'Gender', value: selected.gender }, { label: 'Room', value: selected.room }, { label: 'Room type', value: selected.room_type },
        ] }
      } else if (type === 'move_out_settlements') {
        const tableRows = reportRows.map(row => ({
          tenant_name: row.tenant_name || '', room: row.room || '', move_out_date: formatDate(row.move_out_date),
          original_advance_amount: money(row.original_advance_amount), original_security_deposit_amount: money(row.original_security_deposit_amount),
          advance_used: money(row.advance_used), total_deductions: money(row.total_deductions), remaining_refund: money(row.remaining_refund),
          deduction_breakdown: (row.deduction_breakdown || []).map(item => `${item.category}: ${item.reason} (Advance ${money(item.advance_used)}, Deposit ${money(item.security_deposit_used)})`).join('; ') || 'None',
        }))
        section = { type: 'table', heading: 'Move-out settlement records', columns: settlementColumns, rows: tableRows.length ? tableRows : [{ tenant_name: 'No records available' }], total: {
          label: 'TOTALS',
          values: Object.fromEntries(['original_advance_amount', 'original_security_deposit_amount', 'advance_used', 'total_deductions', 'remaining_refund'].map(key => [key, money(reportRows.reduce((sum, row) => sum + Number(row[key] || 0), 0))])),
        } }
      } else if (type === 'all_payment_record') {
        const tableRows = reportRows.map(row => ({
          ...row, room_amount: money(row.room_amount), regular_monthly: money(row.regular_monthly),
          move_in_date: formatDate(row.move_in_date), move_out_date: formatDate(row.move_out_date),
        }))
        section = { type: 'table', heading: 'Rental and payment records', columns: rentalColumns, rows: tableRows.length ? tableRows : [{ full_name: 'No records available' }] }
      } else {
        const tableRows = reportRows.map(row => Object.fromEntries(tenantColumns.map(column => [column.key, row[column.key] ?? ''])))
        section = { type: 'table', heading: 'Tenant details', columns: tenantColumns, rows: tableRows.length ? tableRows : [{ full_name: 'No records available' }] }
      }
      const filterSummary = type === 'move_out_settlements'
        ? (filters.from && filters.to ? `${formatDate(filters.from)} - ${formatDate(filters.to)}` : filters.from ? `From ${formatDate(filters.from)}` : filters.to ? `Through ${formatDate(filters.to)}` : 'All dates')
        : `Report type: ${type.replaceAll('_', ' ')}`
      const report = {
        ...userDocumentContext(user), title, subtitle: filterSummary,
        filters: type === 'move_out_settlements' ? [filters.tenant || 'All tenants', filters.room || 'All rooms'] : [],
        filename: selected ? 'Landlord_Individual_Tenant_Record.pdf' : type === 'move_out_settlements' ? 'Landlord_Move_Out_Settlements.pdf' : type === 'all_payment_record' ? 'Landlord_All_Payment_Record.pdf' : 'Landlord_Tenant_Record.pdf',
        summary: [
          { label: 'Report type', value: type.replaceAll('_', ' ') },
          { label: 'Records', value: String(reportRows.length) },
          { label: 'Filters applied', value: type === 'move_out_settlements' ? ([filters.from, filters.to, filters.tenant, filters.room].some(Boolean) ? 'Yes' : 'None') : 'None' },
        ],
        sections: [section], signatures: ['Prepared by', 'Verified by'],
      }
      if (kind === 'print') await printSelectedDocument(report)
      else await saveReportPdf(report)
    } catch {
      setExportError('The report could not be created. Please try again.')
    }
  }
  function exportSettlementStatement(row, kind) {
    const report = createSettlementStatementDocument(row, userDocumentContext(user))
    if (kind === 'print') void printSelectedDocument(report).catch(() => setExportError('The settlement statement could not be created. Please try again.'))
    else void saveReportPdf(report).catch(() => setExportError('The settlement statement could not be created. Please try again.'))
  }
  const columns = type === 'move_out_settlements'
    ? [
      { key: 'tenant_name', label: 'Tenant' }, { key: 'room', label: 'Room' }, { key: 'move_out_date', label: 'Move-out Date', render: row => formatDate(row.move_out_date) },
      { key: 'original_advance_amount', label: 'Original Advance', render: row => money(row.original_advance_amount) },
      { key: 'original_security_deposit_amount', label: 'Original Security Deposit', render: row => money(row.original_security_deposit_amount) },
      { key: 'advance_used', label: 'Advance Used', render: row => money(row.advance_used) },
      { key: 'total_deductions', label: 'Total Deductions', render: row => money(row.total_deductions) },
      { key: 'remaining_refund', label: 'Remaining Refund', render: row => money(row.remaining_refund) },
      { key: 'deduction_breakdown', label: 'Deduction Breakdown', render: row => row.deduction_breakdown?.length ? <div className="min-w-52 space-y-2">{row.deduction_breakdown.map((item, index) => <p key={`${item.category}-${index}`}><strong>{item.category}</strong>: {item.reason} — {money(item.amount)} <span className="block text-xs text-[#806f72]">Advance: {money(item.advance_used)} · Deposit: {money(item.security_deposit_used)}</span></p>)}</div> : 'None' },
      { key: 'statement', label: 'Statement', render: row => <div className="flex flex-col gap-1"><button type="button" className="text-burgundy underline" onClick={() => exportSettlementStatement(row, 'print')}>Print statement</button><button type="button" className="text-burgundy underline" onClick={() => exportSettlementStatement(row, 'pdf')}>Save statement PDF</button></div> },
    ]
    : type === 'tenant_record' ? [{ key: 'full_name', label: 'Full Name' }, { key: 'address', label: 'Address' }, { key: 'contact_number', label: 'Contact Number' }, { key: 'email', label: 'Email' }, { key: 'gender', label: 'Gender' }]
      : type === 'all_payment_record' ? [{ key: 'full_name', label: 'Full Name' }, { key: 'room', label: 'Room' }, { key: 'room_type', label: 'Room Type' }, { key: 'room_amount', label: 'Room Amount', render: row => money(row.room_amount) }, { key: 'regular_monthly', label: 'Regular Monthly', render: row => money(row.regular_monthly) }, { key: 'move_in_date', label: 'Date of Move-in', render: row => formatDate(row.move_in_date) }, { key: 'move_out_date', label: 'Date of Move-out', render: row => formatDate(row.move_out_date) }, { key: 'status_label', label: 'Status' }]
        : [{ key: 'full_name', label: 'Full Name' }, { key: 'view', label: 'View', render: row => <Button className="px-3 py-2" onClick={() => setSelected(row)}>View</Button> }]
  const reportTitle = selected ? 'Individual Tenant Record' : type === 'move_out_settlements' ? 'Move-out Settlements' : type === 'all_payment_record' ? 'All Payment Record' : type === 'individual_record' ? 'Individual Record' : 'Tenant Record'
  return <div className="space-y-5">
    <div className="flex flex-wrap items-center justify-between gap-3"><h1 className="font-display text-3xl text-burgundy">Records</h1><div className="flex gap-2"><Button onClick={() => void exportDocument('print')}>Print</Button><Button variant="secondary" onClick={() => void exportDocument('pdf')}>Save PDF</Button></div></div>
    {err(resource.error || exportError)}
    <Field as="select" label="Report Type" value={type} onChange={event => { setType(event.target.value); setSelected(null) }} options={[{ value: 'tenant_record', label: 'Tenant Record' }, { value: 'all_payment_record', label: 'All Payment Record' }, { value: 'individual_record', label: 'Individual Record' }, { value: 'move_out_settlements', label: 'Move-out Settlements' }]} />
    {type === 'move_out_settlements' && <Panel title="Filter Settlements"><div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
      <Field label="From" type="date" value={filters.from} onChange={event => setFilters(current => ({ ...current, from: event.target.value }))} />
      <Field label="To" type="date" value={filters.to} onChange={event => setFilters(current => ({ ...current, to: event.target.value }))} />
      <Field label="Tenant" value={filters.tenant} onChange={event => setFilters(current => ({ ...current, tenant: event.target.value }))} placeholder="Search tenant name" />
      <Field label="Room" value={filters.room} onChange={event => setFilters(current => ({ ...current, room: event.target.value }))} placeholder="Search room number" />
    </div></Panel>}
    <Panel id={!selected ? 'report-print-area' : undefined} title={reportTitle}>
      {selected
        ? <div id="report-print-area" className="space-y-3 text-sm"><div className="rounded-xl border border-[#702f4330] bg-white p-5"><h3 className="mb-4 border-b border-[#702f4330] pb-3 font-display text-lg text-burgundy">Tenant Information</h3><div className="grid gap-3 sm:grid-cols-2">{[['Full Name', selected.full_name], ['Address', selected.address], ['Contact Number', selected.contact_number], ['Room Number', selected.room], ['Room Type', selected.room_type]].map(([label, value]) => <div key={label} className="rounded-lg border border-[#e5d8d5] bg-cream/30 p-3"><p className="text-xs font-semibold uppercase tracking-wide text-[#806f72]">{label}</p><p className="mt-1 break-words font-medium text-[#34252a]">{value || '—'}</p></div>)}</div></div><div className="flex gap-2 print:hidden"><Button variant="secondary" onClick={() => setSelected(null)}>Back</Button><Button onClick={() => void exportDocument('print')}>Print</Button><Button variant="secondary" onClick={() => void exportDocument('pdf')}>Save PDF</Button></div></div>
        : <DataTable rows={rows} empty={type === 'move_out_settlements' ? 'No move-out settlements match these filters.' : 'No tenant records.'} columns={columns} />}
    </Panel>
  </div>
}
export function ProfilePage() {
  const { user, refresh, logout, setUser } = useAuth(); const navigate = useNavigate(); const profile = user?.profile || {}
  const [form, setForm] = useState({ full_name: profile.full_name || user?.name || '', username: user?.username || '', email: user?.email || '', gender: user?.gender || 'Female', contact_number: profile.contact_number || '', address: profile.address || '', emergency_contact_name: profile.emergency_contact_name || '', emergency_contact_number: profile.emergency_contact_number || '' })
  const [error, setError] = useState(''); const [profileFieldErrors, setProfileFieldErrors] = useState({}); const [message, setMessage] = useState('')
  const [passwordForm, setPasswordForm] = useState({ current_password: '', password: '', password_confirmation: '' }); const [passwordError, setPasswordError] = useState(''); const [passwordFieldErrors, setPasswordFieldErrors] = useState({}); const [passwordSaving, setPasswordSaving] = useState(false)
  async function submit(e) {
    e.preventDefault(); setError(''); setProfileFieldErrors({})
    try { await api('/profile', { method: 'PATCH', body: form }); await refresh(); setMessage('Profile updated.') }
    catch (failure) { setProfileFieldErrors(failure.errors || {}); setError(getFormErrorSummary(failure, ['full_name', 'username', 'email', 'gender', 'contact_number', 'address', 'emergency_contact_name', 'emergency_contact_number'])) }
  }
  async function changePassword(event) {
    event.preventDefault()
    setPasswordError('')
    setPasswordSaving(true)
    try {
      await api('/profile/password', { method: 'PATCH', body: passwordForm })
      setPasswordForm({ current_password: '', password: '', password_confirmation: '' })
      setUser(null)
      notifySuccess('Password changed. Sign in with your new password.', true)
      navigate('/login', { replace: true })
    } catch (failure) {
      setPasswordFieldErrors(failure.errors || {})
      setPasswordError(getFormErrorSummary(failure, ['current_password', 'password', 'password_confirmation']))
    } finally { setPasswordSaving(false) }
  }
  async function deleteAccount() { if (!await confirmInApp({ title: 'Delete Landlord Account', message: 'Are you sure you want to delete your account?', confirmLabel: 'Delete' })) return; const password = await promptInApp({ title: 'Confirm Password', message: 'Enter your password to confirm account deletion.', inputLabel: 'Password', inputType: 'password' }); if (password === null) return; try { await api('/landlord/account', { method: 'DELETE', body: { confirmation: 'DELETE', password } }); await logout(); notifySuccess('Deleted successfully.', true); navigate('/login', { replace: true }) } catch (failure) { setError(getFormErrorSummary(failure, [])) } }
  return <div className="space-y-5">
    <h1 className="font-display text-3xl text-burgundy">My Profile</h1>{err(error)}{message && <p className="text-sm text-green-800">{message}</p>}
    <Panel title="Account information">
      <form onSubmit={submit} className="grid gap-3 sm:grid-cols-2">
        <Field label="Full name" name="full_name" error={getFieldError(profileFieldErrors, 'full_name')} value={form.full_name} onChange={e => setForm({ ...form, full_name: e.target.value })} required />
        <Field label="Gender" name="gender" error={getFieldError(profileFieldErrors, 'gender')} as="select" value={form.gender} onChange={e => setForm({ ...form, gender: e.target.value })} options={[{ value: 'Female', label: 'Female' }, { value: 'Male', label: 'Male' }]} required />
        <Field label="Contact Number" name="contact_number" error={getFieldError(profileFieldErrors, 'contact_number')} type="tel" inputMode="numeric" pattern="[0-9]{11}" maxLength={11} value={form.contact_number} onChange={e => setForm({ ...form, contact_number: e.target.value.replace(/\D/g, '').slice(0, 11) })} required />
        <Field label="Username" name="username" error={getFieldError(profileFieldErrors, 'username')} value={form.username} onChange={e => setForm({ ...form, username: e.target.value })} required />
        <Field label="Email address" name="email" error={getFieldError(profileFieldErrors, 'email')} type="email" value={form.email} onChange={e => setForm({ ...form, email: e.target.value })} required />
        {user?.role === 'tenant' && <>
          <Field label="Address" name="address" error={getFieldError(profileFieldErrors, 'address')} value={form.address} onChange={e => setForm({ ...form, address: e.target.value })} required />
          <Field label="Emergency contact name" name="emergency_contact_name" error={getFieldError(profileFieldErrors, 'emergency_contact_name')} value={form.emergency_contact_name} onChange={e => setForm({ ...form, emergency_contact_name: e.target.value })} required />
          <Field label="Emergency Contact Number" name="emergency_contact_number" error={getFieldError(profileFieldErrors, 'emergency_contact_number')} type="tel" inputMode="numeric" pattern="[0-9]{11}" maxLength={11} value={form.emergency_contact_number} onChange={e => setForm({ ...form, emergency_contact_number: e.target.value.replace(/\D/g, '').slice(0, 11) })} required />
        </>}
        <Button>Save profile</Button>
      </form>
    </Panel>
    <Panel title="Change password" subtitle="Changing your password signs you out on this device and invalidates remembered sign-ins elsewhere.">
      {err(passwordError)}
      <form onSubmit={changePassword} className="grid gap-3 sm:grid-cols-2">
        <Field label="Current password" name="current_password" error={getFieldError(passwordFieldErrors, 'current_password')} type="password" autoComplete="current-password" value={passwordForm.current_password} onChange={event => setPasswordForm({ ...passwordForm, current_password: event.target.value })} required />
        <Field label="New password" name="password" error={getFieldError(passwordFieldErrors, 'password')} type="password" autoComplete="new-password" minLength={10} maxLength={128} value={passwordForm.password} onChange={event => setPasswordForm({ ...passwordForm, password: event.target.value })} required />
        <Field label="Confirm new password" name="password_confirmation" error={getFieldError(passwordFieldErrors, 'password_confirmation')} type="password" autoComplete="new-password" minLength={10} maxLength={128} value={passwordForm.password_confirmation} onChange={event => setPasswordForm({ ...passwordForm, password_confirmation: event.target.value })} required />
        <Button disabled={passwordSaving}>{passwordSaving ? 'Changing password…' : 'Change password'}</Button>
      </form>
    </Panel>
    {user?.role === 'landlord' && <Panel title="Delete your account" subtitle="Your account will be disabled. Rental and financial history will be kept."><button type="button" onClick={deleteAccount} className="rounded-xl bg-red-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-red-800">Delete account</button></Panel>}
  </div>
}
















