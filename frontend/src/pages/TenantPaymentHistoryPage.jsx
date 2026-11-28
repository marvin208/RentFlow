import { useState } from 'react'
import useApiResource from '../hooks/useApiResource.js'
import useBackgroundRefresh from '../hooks/useBackgroundRefresh.js'
import Button from '../components/ui/Button.jsx'
import Panel from '../components/ui/Panel.jsx'
import DataTable from '../components/ui/DataTable.jsx'
import { formatDate, formatPeso } from '../utils/formatters.js'
import { printSelectedDocument, saveReportPdf } from '../utils/reportExport.js'
import { createPaymentReceiptDocument, userDocumentContext, categoryLabel, methodLabel } from '../utils/reportDocuments.js'
import { api } from '../services/api.js'
import useAuth from '../app/useAuth.js'

export default function TenantPaymentHistoryPage() {
  const { user } = useAuth()
  const payments = useApiResource('/tenant/payments?per_page=100')
  const advance = useApiResource('/tenant/advance')
  const deposits = useApiResource('/tenant/security-deposit')
  const rentals = useApiResource('/tenant/rentals')
  const [exportError, setExportError] = useState('')
  const error = payments.error || advance.error || deposits.error || rentals.error
  const hasPendingSubmission = (payments.data?.data || []).some(payment => payment.status === 'pending_verification') || (rentals.data || []).some(rental => ['advance', 'security_deposit'].some(category => (rental.advance_deposit_payment_status?.[category] || []).some(payment => payment.status === 'pending_verification')))
  useBackgroundRefresh(async () => (await Promise.all([payments.refreshSilently(), advance.refreshSilently(), deposits.refreshSilently(), rentals.refreshSilently()])).every(Boolean), hasPendingSubmission, 30000)

  async function loadAllPayments() {
    const first = await api('/tenant/payments?per_page=100&page=1')
    const all = [...(first.data || [])]
    for (let page = 2; page <= (first.last_page || 1); page += 1) {
      const result = await api(`/tenant/payments?per_page=100&page=${page}`)
      all.push(...(result.data || []))
    }
    return all
  }

  function printReceipt(payment) {
    if (payment.status !== 'verified') return
    const rental = (rentals.data || []).find(item => String(item.id) === String(payment.rental_id))
    const landlord = rental?.landlord?.landlordProfile?.full_name || rental?.landlord?.name || 'RentFlow'
    const context = { ...userDocumentContext(user, landlord), tenantName: user?.profile?.full_name || user?.name }
    void printSelectedDocument(createPaymentReceiptDocument(payment, context)).catch(() => setExportError('The receipt could not be created. Please try again.'))
  }

  function saveReceipt(payment) {
    if (payment.status !== 'verified') return
    const rental = (rentals.data || []).find(item => String(item.id) === String(payment.rental_id))
    const landlord = rental?.landlord?.landlordProfile?.full_name || rental?.landlord?.name || 'RentFlow'
    const context = { ...userDocumentContext(user, landlord), tenantName: user?.profile?.full_name || user?.name }
    void saveReportPdf(createPaymentReceiptDocument(payment, context)).catch(() => setExportError('The receipt PDF could not be created. Please try again.'))
  }

  async function exportDocument(kind) {
    setExportError('')
    if (advance.loading || deposits.loading || rentals.loading || !advance.data || !deposits.data || !rentals.data) {
      setExportError('Payment history is still loading. Please try again in a moment.')
      return
    }
    if (error) {
      setExportError('Payment history could not be loaded, so no document was created.')
      return
    }
    try {
      const allPayments = await loadAllPayments()
      const rentalRows = rentals.data || []
      const landlords = [...new Set(rentalRows.map(rental => rental.landlord?.landlordProfile?.full_name || rental.landlord?.name).filter(Boolean))]
      const context = userDocumentContext(user, landlords.length === 1 ? landlords[0] : landlords.length ? 'Multiple landlords' : 'RentFlow')
      const paymentRows = allPayments.map(payment => ({
        id: `#${payment.id}`,
        category: payment.payment_type === 'initial_payment'
          ? (payment.initial_allocations || []).map(item => categoryLabel(item.category)).join(', ')
          : categoryLabel(payment.payment_type),
        amount: formatPeso(payment.amount),
        method: methodLabel(payment.method),
        reference: payment.reference_number || '—',
        status: String(payment.status || '').replaceAll('_', ' ').replace(/^./, char => char.toUpperCase()),
        date: formatDate(payment.paid_at),
      }))
      const verified = allPayments.filter(payment => payment.status === 'verified')
      const document = {
        ...context,
        title: 'Tenant Payment History',
        subtitle: 'Advance, security deposit, and payment records',
        audience: 'tenant', tenantName: user?.profile?.full_name || user?.name || 'Tenant', room: 'All rooms',
        filters: ['All dates', 'All rooms', 'My payments'],
        filename: 'Tenant_Payment_History.pdf',
        summary: [
          { label: 'Verified total', value: formatPeso(verified.reduce((sum, payment) => sum + Number(payment.amount || 0), 0)) },
          { label: 'Payments', value: String(allPayments.length) },
          { label: 'Pending verification', value: String(allPayments.filter(payment => payment.status === 'pending_verification').length) },
        ],
        sections: [
          { type: 'table', columns: [
            { key: 'id', label: 'Payment ID' }, { key: 'date', label: 'Date' }, { key: 'category', label: 'Covered categories' },
            { key: 'method', label: 'Method' }, { key: 'reference', label: 'Reference' }, { key: 'amount', label: 'Amount', align: 'right' }, { key: 'status', label: 'Status', align: 'center' },
          ], rows: paymentRows.length ? paymentRows : [{ id: '', date: 'No records available', category: '', method: '', reference: '', amount: '', status: '' }], total: {
            label: 'Verified total', value: formatPeso(verified.reduce((sum, payment) => sum + Number(payment.amount || 0), 0)),
          } },
        ],
        signatures: ['Prepared by', 'Verified by'],
      }
      if (kind === 'print') await printSelectedDocument(document)
      else await saveReportPdf(document)
    } catch {
      setExportError('Something went wrong. Please try again.')
    }
  }

  const paymentColumns = [
    { key: 'payment_type', label: 'Category', render: row => row.payment_type === 'initial_payment' ? (row.initial_allocations || []).map(item => categoryLabel(item.category)).join(', ') : categoryLabel(row.payment_type) },
    { key: 'amount', label: 'Amount', render: row => formatPeso(row.amount) },
    { key: 'status', label: 'Status', render: row => String(row.status || '').replaceAll('_', ' ') },
    { key: 'paid_at', label: 'Date', render: row => formatDate(row.paid_at) },
    { key: 'receipt', label: 'Receipt', render: row => row.status === 'verified' ? <div className="flex flex-col gap-1"><button type="button" className="text-burgundy underline" onClick={() => printReceipt(row)}>Print receipt</button><button type="button" className="text-burgundy underline" onClick={() => saveReceipt(row)}>Save receipt PDF</button></div> : 'Available after verification' },
  ]

  return <div className="space-y-5"><div className="flex flex-wrap items-center justify-between gap-3"><h1 className="font-display text-3xl text-burgundy">Payment History</h1><div className="flex gap-2"><Button onClick={() => void exportDocument('print')}>Print</Button><Button variant="secondary" onClick={() => void exportDocument('pdf')}>Save PDF</Button></div></div>{(error || exportError) && <p role="alert" className="rounded-xl bg-red-50 p-3 text-sm text-red-800">{error || exportError}</p>}
    <section className="space-y-5"><div className="grid gap-5 lg:grid-cols-2"><Panel title="Advance Payment">{(advance.data?.advance || []).length ? <div className="grid gap-3">{advance.data.advance.map(item => <article key={item.rental_id} className="rounded-xl bg-cream/60 p-4 text-sm"><h2 className="font-semibold text-burgundy">Rental #{item.rental_id}</h2><p className="mt-2">Required Amount: {formatPeso(item.required)}</p><p>Amount Received: {formatPeso(item.received)}</p><p className="mt-2 text-base font-bold text-burgundy">Available Balance: {formatPeso(item.available_balance)}</p></article>)}</div> : <p className="text-sm text-[#806f72]">No advance payment records.</p>}</Panel><Panel title="Security Deposit">{(deposits.data?.deposits || []).length ? <div className="grid gap-3">{deposits.data.deposits.map(item => <article key={item.rental_id} className="rounded-xl bg-cream/60 p-4 text-sm"><h2 className="font-semibold text-burgundy">Rental #{item.rental_id}</h2><p className="mt-2">Required Amount: {formatPeso(item.required)}</p><p>Amount Received: {formatPeso(item.received)}</p><p>Total Deductions: {formatPeso(item.deductions)}</p><p className="mt-2 text-base font-bold text-burgundy">Refundable Balance: {formatPeso(item.refundable)}</p></article>)}</div> : <p className="text-sm text-[#806f72]">No security deposit records.</p>}</Panel></div><Panel title="Payments"><DataTable rows={payments.data?.data || []} empty="No payment history." columns={paymentColumns} /></Panel></section>
  </div>
}
