import test from 'node:test'
import assert from 'node:assert/strict'
import { formatDate, formatDateTime, formatPeso, formatTime } from '../src/utils/formatters.js'
import { chooseDocumentOrientation, normalizeDocument, pageNumberLabel, renderDocumentHtml, statusClass, capitalizeStatus } from '../src/utils/documentLayout.js'
import { createTenantRegistrationDocument } from '../src/utils/reportDocuments.js'
import { getDocumentPageLabels, paginateDocumentRows } from '../src/utils/documentPagination.js'

test('peso formatting always includes the peso sign and two decimal places', () => {
  assert.equal(formatPeso(1500), '\u20b11,500.00')
})

test('date and time formatting uses Manila time and the requested formats', () => {
  const instant = '2026-11-24T18:00:00.000Z'
  assert.equal(formatDate(instant), '11/25/2026')
  assert.equal(formatTime(instant), '02:00 AM')
  assert.match(formatDateTime(instant), /^11\/25\/2026,? 02:00 AM$/)
})

test('documents switch to landscape at seven table columns', () => {
  assert.equal(chooseDocumentOrientation({ sections: [{ type: 'table', columns: Array(6).fill({}) }] }), 'portrait')
  assert.equal(chooseDocumentOrientation({ sections: [{ type: 'table', columns: Array(7).fill({}) }] }), 'landscape')
})

test('page numbering helper supplies a stable current/total label', () => {
  assert.equal(pageNumberLabel(2, 5), 'Page 2 of 5')
})

test('tenant registration documents omit invitation codes and account secrets', () => {
  const document = createTenantRegistrationDocument({
    rental_id: 9,
    invitation: { code: 'NEVER-PRINT-THIS' },
    account: { username: 'sampletenant', email: 'sample@example.test', password: 'SECRET-PASSWORD' },
    registration_details: { full_name: 'Sample Tenant' },
    room: { number: 'A-1' },
    rental: {},
    additional_occupants: [],
    requirements: [],
  }, { landlordName: 'Sample Landlord', actorName: 'Sample Landlord', actorRole: 'Landlord' })
  const html = renderDocumentHtml(normalizeDocument(document), '/image/rentflow-logo.png')
  assert.equal(html.includes('NEVER-PRINT-THIS'), false)
  assert.equal(html.includes('SECRET-PASSWORD'), false)
  assert.match(html, /sampletenant/)
})

test('report pagination covers representative lengths with a signature tail and continuation headers', () => {
  for (const count of [1, 5, 8, 12, 25, 60]) {
    const pages = paginateDocumentRows({ rowHeights: Array(count).fill(20), availablePageHeights: [300, 300], headerHeights: [30, 30], minimumSignatureRows: 3, trailingHeight: 70 })
    assert.ok(pages.length >= 1)
    assert.ok(pages.every(page => page.rows.length > 0), `count ${count} has no header-only page`)
    assert.equal(pages[0].header, 'full')
    assert.ok(pages.slice(1).every(page => page.header === 'slim'))
    const signaturePage = pages.find(page => page.signatures)
    assert.ok(signaturePage)
    assert.ok(signaturePage.rows.length >= Math.min(3, count))
    assert.deepEqual(pages.flatMap(page => page.rows), Array.from({ length: count }, (_, index) => index))
    assert.deepEqual(getDocumentPageLabels(pages.length).at(-1), `Page ${pages.length} of ${pages.length}`)
  }
})

test('pagination keeps exact-boundary signature tail and moves it when one point over', () => {
  const exact = paginateDocumentRows({ rowHeights: [100, 100, 40, 40, 40], availablePageHeights: [240, 240], headerHeights: [40, 40], minimumSignatureRows: 3, trailingHeight: 80 })
  const over = paginateDocumentRows({ rowHeights: [100.01, 100, 40, 40, 40], availablePageHeights: [240, 240], headerHeights: [40, 40], minimumSignatureRows: 3, trailingHeight: 80 })
  assert.equal(exact.length, 2)
  assert.equal(exact.at(-1).rows.length, 3)
  assert.equal(exact.at(-1).signatures, true)
  assert.equal(over.at(-1).rows.length, 3)
  assert.equal(over.at(-1).signatures, true)
  assert.ok(over.at(-1).header === 'slim')
})

test('print document follows Option F styles and keeps rows and signatures from splitting', () => {
  const html = renderDocumentHtml(normalizeDocument({
    title: 'Payment Report', landlordName: 'Landlord',
    sections: [{ type: 'table', columns: [{ key: 'n', label: 'Payment' }], rows: Array.from({ length: 5 }, (_, n) => ({ n })), total: { label: 'TOTAL' } }],
    signatures: ['Prepared by', 'Verified by'],
  }), '/logo.png')
  assert.match(html, /-webkit-print-color-adjust:exact;print-color-adjust:exact/)
  assert.match(html, /thead\{display:table-header-group\}/)
  assert.match(html, /tr\{break-inside:avoid;page-break-inside:avoid\}/)
  assert.match(html, /class="sign"/)
  assert.match(html, /height:6px;background:#702f43/)
  assert.match(html, /border-left:4px solid #702f43/)
  assert.match(html, /border-bottom:\.5px solid #ddd/)
  assert.match(html, /RentFlow<\/div><div class="sub">Landlord: Landlord/)
  assert.match(html, /counter\(pages\)/)
})

test('payment status badges map the exact Option F palettes and always have readable text', () => {
  assert.equal(statusClass('Verified'), 'verified')
  assert.equal(statusClass('Pending verification'), 'pending')
  assert.equal(statusClass('Rejected'), 'rejected')
  assert.equal(statusClass('Cancelled'), 'other')
  assert.equal(capitalizeStatus('pending_verification'), 'Pending verification')
})

test('pagination leaves at least three rows with totals and signatures when enough rows exist', () => {
  const counts = [1, 5, 8, 12, 25, 60]
  for (const count of counts) {
    const pages = paginateDocumentRows({ rowHeights: Array(count).fill(20), availablePageHeights: [300, 300], headerHeights: [30, 30], minimumSignatureRows: 3, trailingHeight: 75 })
    assert.equal(pages.flatMap(page => page.rows).length, count)
    assert.ok(pages.every(page => page.rows.length > 0))
    assert.ok(pages.slice(1).every(page => page.header === 'slim'))
    const last = pages.at(-1)
    assert.equal(last.signatures, true)
    assert.ok(last.rows.length >= Math.min(3, count))
    assert.equal(pageNumberLabel(pages.length, pages.length), `Page ${pages.length} of ${pages.length}`)
  }
})
