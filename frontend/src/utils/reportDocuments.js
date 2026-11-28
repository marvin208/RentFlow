import { formatDate, formatDateTime, formatPeso } from './formatters.js'

export function userDocumentContext(user, landlordName = null) {
  const roles = { administrator: 'Administrator', landlord: 'Landlord', tenant: 'Tenant' }
  return {
    actorName: user?.profile?.full_name || user?.name || 'RentFlow user', actorRole: roles[user?.role] || user?.role || 'User',
    landlordName: landlordName || (user?.role === 'landlord' ? (user?.profile?.full_name || user?.name) : 'RentFlow'),
  }
}

export function createPaymentReceiptDocument(payment, context) {
  const tenant = payment.rental?.tenant?.tenantProfile?.full_name || payment.rental?.tenant?.name || payment.rental?.tenant_full_name || payment.payer?.name || context.tenantName || 'Tenant'
  const room = payment.rental?.room?.room_number || payment.rental?.room_number || '—'
  const categories = (payment.initial_allocations || []).map(item => ({ description: categoryLabel(item.category), amount: formatPeso(item.amount) }))
  if (!categories.length) categories.push({ description: categoryLabel(payment.payment_type), amount: formatPeso(payment.amount) })
  const landlord = context.landlordName || payment.rental?.landlord?.landlordProfile?.full_name || payment.rental?.landlord?.name || '—'
  const isTenant = context.actorRole === 'Tenant'
  return {
    ...context, title: 'Payment receipt', displayTitle: 'Payment receipt', subtitle: `No. #${payment.id}`,
    filename: `RentFlow_Payment_Receipt_${payment.id}.pdf`, audience: isTenant ? 'tenant' : 'landlord', tenantName: tenant, room, singlePage: true,
    summary: [
      { label: 'Received from', value: tenant }, { label: 'Room', value: room },
      { label: 'Date paid', value: formatDate(payment.paid_at) }, { label: 'Method', value: methodLabel(payment.method) },
      ...(payment.reference_number ? [{ label: 'Reference', value: payment.reference_number }] : []),
    ],
    summaryRows: [
      [{ label: 'Received from', value: tenant }, { label: 'Room', value: room }, { label: 'Date paid', value: formatDate(payment.paid_at) }, { label: 'Method', value: methodLabel(payment.method) }],
      ...(payment.reference_number ? [[{ label: 'Reference', value: payment.reference_number }]] : []),
    ],
    sections: [{ type: 'table', columns: [{ key: 'description', label: 'Description' }, { key: 'amount', label: 'Amount', align: 'right' }], rows: categories, total: { label: 'Total paid', value: formatPeso(payment.amount) } }],
    status: 'Verified', verifiedLine: `Verified by ${payment.verifier?.name || payment.verified_by_name || landlord} on ${formatDate(payment.verified_at)}`,
    signatures: ['Received by (landlord signature)'], footerText: 'System-generated receipt | RentFlow',
  }
}

export function createSettlementStatementDocument(row, context) {
  const deductions = (row.deduction_breakdown || []).map(item => {
    const advance = Number(item.advance_used || 0), deposit = Number(item.security_deposit_used || 0)
    return { description: item.category || 'Deduction', reason: item.reason || '—', funded_from: [advance > 0 ? `Advance ${formatPeso(advance)}` : '', deposit > 0 ? `Deposit ${formatPeso(deposit)}` : ''].filter(Boolean).join(' + ') || '—', amount: formatPeso(item.amount) }
  })
  const summaryRows = [
    [{ label: 'Tenant', value: row.tenant_name || '—' }, { label: 'Room', value: row.room || '—' }, { label: 'Move-out date', value: formatDate(row.move_out_date) }],
    [{ label: 'Original advance', value: formatPeso(row.original_advance_amount) }, { label: 'Original deposit', value: formatPeso(row.original_security_deposit_amount) }, { label: 'Advance used', value: formatPeso(row.advance_used) }, { label: 'Total deduction', value: formatPeso(row.total_deductions) }],
  ]
  return {
    ...context, title: 'Move-out settlement', displayTitle: 'Move-out settlement', filename: `RentFlow_Settlement_${row.id || row.rental_id || 'record'}.pdf`,
    singlePage: true, summary: summaryRows.flat(), summaryRows,
    sections: [{ type: 'table', heading: 'Deductions', columns: [
      { key: 'description', label: 'Description' }, { key: 'reason', label: 'Reason' }, { key: 'funded_from', label: 'Funded from' }, { key: 'amount', label: 'Amount', align: 'right' },
    ], rows: deductions.length ? deductions : [{ description: 'None', reason: 'No deductions recorded', funded_from: '—', amount: formatPeso(0) }] }],
    refund: formatPeso(row.remaining_refund), signatures: ['Tenant', 'Landlord'],
  }
}

export function createTenantRegistrationDocument(record, context) {
  const occupants = (record.additional_occupants || []).flatMap((occupant, index) => [
    { label: `Occupant ${index + 1}`, value: occupant.full_name }, { label: 'Gender', value: occupant.gender || '—' },
    { label: 'Contact number', value: occupant.contact_number || '—' }, { label: 'Relationship', value: occupant.relationship || '—' },
  ])
  const terms = [
    ['Room number', record.room?.number], ['Room type', record.room?.type], ['Monthly rent', formatPeso(record.rental?.monthly_rent)],
    ['Advance required', formatPeso(record.rental?.advance)], ['Advance received', formatPeso(record.rental?.advance_received)], ['Advance due', formatPeso(record.rental?.advance_due)],
    ['Deposit required', formatPeso(record.rental?.deposit)], ['Deposit received', formatPeso(record.rental?.deposit_received)], ['Deposit due', formatPeso(record.rental?.deposit_due)],
    ['Rent due day', record.rental?.due_day], ['Planned move-in', formatDate(record.rental?.planned_move_in_date)], ['Actual move-in', formatDate(record.rental?.actual_move_in_date)],
    ['Planned move-out', formatDate(record.rental?.planned_move_out_date)], ['Actual move-out', formatDate(record.rental?.actual_move_out_date)],
  ].map(([label, value]) => ({ label, value: value ?? '—' }))
  const requirements = (record.requirements || []).flatMap(submission => [
    { label: 'Review status', value: String(submission.status || '').replaceAll('_', ' ') },
    ...(submission.requirements_snapshot || []).map((requirement, index) => ({ label: requirement, value: (Array.isArray(submission.responses) ? submission.responses[index] : submission.responses?.[requirement]) || '—' })),
    ...(submission.review_note ? [{ label: 'Review note', value: submission.review_note }] : []),
    { label: 'Submitted / reviewed', value: `${formatDateTime(submission.created_at)} / ${formatDateTime(submission.reviewed_at)}` },
  ])
  const sections = [
    { heading: 'Tenant details', fields: [
      { label: 'Full name', value: record.registration_details?.full_name }, { label: 'Gender', value: record.registration_details?.gender },
      { label: 'Contact number', value: record.registration_details?.contact_number }, { label: 'Email', value: record.registration_details?.email || 'No email provided' }, { label: 'Address', value: record.registration_details?.address },
    ] },
    { heading: 'Emergency contact', fields: [{ label: 'Name', value: record.emergency_contact?.name || 'Not provided' }, { label: 'Contact number', value: record.emergency_contact?.number || 'Not provided' }] },
  ]
  if (occupants.length) sections.push({ heading: 'Additional occupant', fields: occupants })
  sections.push(
    { heading: 'Room and rent terms', fields: terms },
    { heading: 'Account', fields: record.account ? [
      { label: 'Username', value: record.account.username }, { label: 'Email', value: record.account.email }, { label: 'Registration date', value: formatDateTime(record.account.registration_date) },
    ] : [{ label: 'Account', value: 'The tenant has not registered an account yet.' }] },
    { heading: 'Requirements', fields: requirements.length ? requirements : [{ label: 'Requirements', value: 'No requirements have been submitted.' }] },
  )
  return {
    ...context, title: 'Tenant registration record', displayTitle: 'Tenant registration record', subtitle: `Room ${record.room?.number || '—'}`,
    filename: `RentFlow_Tenant_Registration_${record.rental_id || 'record'}.pdf`, singlePage: true, sections, signatures: ['Tenant acknowledgement', 'Date'],
  }
}

export function categoryLabel(category) { return ({ rent: 'Monthly Bill', advance: 'Advance', security_deposit: 'Deposit', initial_payment: 'Initial payment' })[category] || String(category || '').replaceAll('_', ' ') }
export function methodLabel(method) { return ({ bank_transfer: 'Bank transfer', gcash: 'GCash', cash: 'Cash' })[method] || String(method || '—') }
