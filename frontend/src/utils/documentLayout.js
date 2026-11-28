import { formatDate, formatDateTime, formatPeso } from './formatters.js'

export const documentTheme = {
  maroon: '#702f43', lightMaroon: '#f6eef0', zebra: '#ffffff', text: '#1f1f1f',
  muted: '#777777', rule: '#999999', paper: '#ffffff', cardBorder: '#e0cfd4', rowRule: '#dddddd',
  verifiedBg: '#e3f1e3', verifiedText: '#1e5a1e', pendingBg: '#fdf0d5', pendingText: '#7a4b00',
  rejectedBg: '#fbe3e3', rejectedText: '#8a1f1f', otherBg: '#eeeeee', otherText: '#444444',
}

export const documentLayout = {
  marginMm: 16, marginPt: 16 * 72 / 25.4, pxToPt: 0.75, stripPx: 6, continuationStripPx: 4,
  pageWidthPx: 960, logoPx: 34, cardLeftPx: 4, cardGapPx: 8, bodyPadX: 22, bodyPadTop: 16, bodyPadBottom: 18,
  paymentColumnWidths: [6, 11, 9, 6, 19, 8, 15, 14, 12],
}

export function chooseDocumentOrientation(document) {
  const widestTable = Math.max(0, ...(document.sections || []).map(section => section.type === 'table' ? (section.columns || []).length : 0))
  return widestTable >= 7 ? 'landscape' : 'portrait'
}

export function pageNumberLabel(current, total) { return `Page ${current} of ${total}` }

export function normalizeDocument(document) {
  if (!document || !document.title) throw new Error('A document title is required.')
  return {
    ...document, title: String(document.title), subtitle: String(document.subtitle || ''),
    landlordName: String(document.landlordName || 'RentFlow'), actorName: String(document.actorName || 'RentFlow user'),
    actorRole: String(document.actorRole || 'User'), generatedAt: document.generatedAt ? new Date(document.generatedAt) : new Date(),
    orientation: document.orientation || chooseDocumentOrientation(document), summary: (document.summary || []).slice(0, 8),
    sections: (document.sections || []).map(section => ({ type: 'details', ...section })), signatures: document.signatures || [],
    filters: (document.filters || []).filter(Boolean),
  }
}

export function documentTimestamp(value) { return formatDateTime(value).replace(',', '') }

export function renderDocumentHtml(document, logoUrl, regularFontUrl = '', boldFontUrl = '') {
  const e = escapeHtml
  const summary = document.summary.length ? `<section class="card-rows">${(document.summaryRows || [document.summary]).map(row => `<div class="cards" style="--card-count:${row.length}">${row.map(tile => `<div class="card"><div class="l">${e(tile.label)}</div><div class="v">${e(tile.value)}</div></div>`).join('')}</div>`).join('')}</section>` : ''
  const signatures = document.signatures.length ? `<section class="sign">${document.signatures.map(label => `<div>${e(label)}</div>`).join('')}</section>` : ''
  const verifiedLine = document.verifiedLine ? `<div class="verified-line">${e(document.verifiedLine)}</div>` : ''
  const statusBadge = document.status ? `<div class="status-line"><span class="status ${statusClass(document.status)}">${e(document.status)}</span></div>` : ''
  const refund = document.refund ? `<div class="refund"><span>Refund to tenant</span><span>${e(document.refund)}</span></div>` : ''
  const lastTableIndex = document.sections.map(section => section.type).lastIndexOf('table')
  const sections = document.sections.map((section, index) => renderSectionHtml(section, e, {
    signatureTail: document.signatures.length > 0 && index === lastTableIndex,
    signaturesHtml: document.signatures.length > 0 && index === lastTableIndex ? `${refund}${statusBadge}${verifiedLine}${signatures}` : '',
  })).join('')
  const tenantHeading = document.audience === 'tenant' ? `Tenant: ${document.tenantName || document.actorName}${document.room ? ` | Room ${document.room}` : ''}` : `Landlord: ${document.landlordName}`
  const filters = document.filters.length ? document.filters.join(' | ') : ''
  const subtitle = document.subtitle || ''
  return `<!doctype html><html lang="en"><head><meta charset="utf-8"><title>${e(document.title)}</title><style>
    @page{size:A4 ${document.orientation};margin:16mm}
    @font-face{font-family:RentFlowArial;src:url('${escapeHtml(regularFontUrl)}') format('truetype');font-weight:400}@font-face{font-family:RentFlowArial;src:url('${escapeHtml(boldFontUrl)}') format('truetype');font-weight:700}
    *{box-sizing:border-box}html,body{margin:0;padding:0}body{background:#fff;color:#1f1f1f;font:11px RentFlowArial,Arial,sans-serif;line-height:normal;-webkit-print-color-adjust:exact;print-color-adjust:exact}
    .document{width:${documentLayout.pageWidthPx}px;max-width:100%;margin:0 auto;position:relative}.strip{height:6px;background:#702f43;-webkit-print-color-adjust:exact;print-color-adjust:exact}.body{padding:16px 22px 18px}.head{display:flex;justify-content:space-between;align-items:center;gap:16px}.brand{display:flex;gap:10px;align-items:center;min-width:0}.logo{width:34px;height:34px;object-fit:contain;border-radius:6px;flex:none}.name{font-size:15px;font-weight:bold}.sub{font-size:11px;color:#555}.doc{text-align:right;min-width:0}.title{font-size:16px;font-weight:bold;color:#702f43}.gen{font-size:11px;color:#777;margin:6px 0 10px}
    .cards{display:grid;grid-template-columns:repeat(var(--card-count),minmax(0,1fr));gap:8px;margin-bottom:12px}.card-rows{margin-bottom:4px}.card{border:1px solid #e0cfd4;border-left:4px solid #702f43;padding:6px 8px;min-width:0}.card .l{font-size:11px;color:#777}.card .v{font-size:14px;font-weight:bold;overflow-wrap:anywhere}
    h2{margin:10px 0 5px;padding:5px 6px;background:#f6eef0;color:#702f43;font-size:11px;font-weight:bold;-webkit-print-color-adjust:exact;print-color-adjust:exact}.details{width:100%;border-collapse:collapse}.details td{padding:4px 6px;border-bottom:.5px solid #ddd;vertical-align:top}.details .label{width:32%;color:#777}.status{display:inline-block;padding:1px 8px;border-radius:10px;white-space:nowrap}.verified{background:#e3f1e3;color:#1e5a1e;-webkit-print-color-adjust:exact;print-color-adjust:exact}.pending{background:#fdf0d5;color:#7a4b00;-webkit-print-color-adjust:exact;print-color-adjust:exact}.rejected{background:#fbe3e3;color:#8a1f1f;-webkit-print-color-adjust:exact;print-color-adjust:exact}.other{background:#eee;color:#444;-webkit-print-color-adjust:exact;print-color-adjust:exact}
    table{width:100%;border-collapse:collapse;table-layout:fixed;font-size:11px}thead{display:table-header-group}tr{break-inside:avoid;page-break-inside:avoid}th{background:#f6eef0;color:#702f43;font-weight:bold;text-align:left;padding:5px 6px;-webkit-print-color-adjust:exact;print-color-adjust:exact}td{padding:5px 6px;border-bottom:.5px solid #ddd;vertical-align:top;overflow-wrap:anywhere}.r{text-align:right}.c{text-align:center}.totalwrap{display:flex;justify-content:flex-end;margin-top:8px;break-inside:avoid}.total{background:#f6eef0;color:#702f43;padding:6px 14px;font-size:12px;font-weight:bold;-webkit-print-color-adjust:exact;print-color-adjust:exact}.signature-tail{break-inside:avoid;page-break-inside:avoid}.refund{margin-top:9px;padding:8px 10px;border-left:4px solid #702f43;background:#f6eef0;color:#702f43;font-size:14px;font-weight:bold;display:flex;justify-content:space-between;-webkit-print-color-adjust:exact;print-color-adjust:exact}
    .sign{display:flex;justify-content:space-between;gap:8%;margin-top:22px;font-size:11px;color:#555;break-inside:avoid}.sign div{width:40%;border-top:1px solid #999;padding-top:3px}.verified-line{margin-top:8px;color:#555}.foot{display:flex;justify-content:space-between;border-top:.5px solid #ddd;margin-top:12px;padding-top:4px;font-size:11px;color:#777}.page-number:before{content:'Page 1 of 1'}
    @media print{.document{padding:0}.summary,.head,.gen,.strip{break-inside:avoid}.single-page .body{padding:12px 16px 12px}.single-page h2{margin:5px 0 2px;padding:3px 5px}.single-page .details td{padding:2px 4px}.single-page .cards{margin-bottom:5px;gap:5px}.single-page .sign{margin-top:8px}.single-page .gen{margin:3px 0 5px}.foot{position:fixed;left:0;right:0;bottom:-10mm;background:#fff}.page-number:before{content:'Page ' counter(page) ' of ' counter(pages)}}
    @media screen{body{padding:0}.document{max-width:100%;margin:0 auto}}
  </style></head><body><main class="document ${document.singlePage ? 'single-page' : ''}"><div class="strip"></div><div class="body">
    <header class="head"><div class="brand"><img class="logo" src="${e(logoUrl)}" alt="RentFlow"><div><div class="name">RentFlow</div><div class="sub">${e(tenantHeading)}</div></div></div><div class="doc"><div class="title">${e(document.displayTitle || document.title)}</div>${subtitle ? `<div class="sub">${e(subtitle)}</div>` : ''}</div></header>
    <div class="gen">Generated ${e(documentTimestamp(document.generatedAt))} (Asia/Manila) by ${e(document.actorName)}, ${e(document.actorRole)}${filters ? ` | ${e(filters)}` : ''}</div>${summary}${lastTableIndex < 0 ? statusBadge : ''}${sections}${lastTableIndex < 0 ? refund : ''}${lastTableIndex < 0 ? verifiedLine : ''}${lastTableIndex < 0 ? signatures : ''}<footer class="foot"><span>${e(document.footerText || 'System-generated by RentFlow')}</span><span class="page-number"></span></footer></div></main></body></html>`
}

export function renderSectionHtml(section, e = escapeHtml, { signatureTail = false, signaturesHtml = '' } = {}) {
  const heading = section.heading ? `<h2>${e(section.heading)}</h2>` : ''
  if (section.type === 'table') {
    const columns = section.columns || []
    const widths = section.widths || columns.map(column => column.width)
    const colgroup = columns.map((column, index) => widths[index] ? `<col style="width:${widths[index]}%">` : '<col>').join('')
    const head = columns.map(column => `<th class="${column.align === 'right' ? 'r' : column.align === 'center' ? 'c' : ''}">${e(column.label)}</th>`).join('')
    const rows = (section.rows || []).map(row => `<tr>${columns.map(column => {
      const value = row[column.key] ?? ''
      const className = column.align === 'right' ? 'r' : column.align === 'center' ? 'c' : ''
      if (column.key === 'status' || column.status) return `<td class="${className}"><span class="status ${statusClass(value)}">${e(capitalizeStatus(value))}</span></td>`
      return `<td class="${className}">${e(value)}</td>`
    }).join('')}</tr>`)
    const total = section.total ? `<div class="totalwrap"><div class="total">${e(section.total.label)} &nbsp; ${e(section.total.value || Object.values(section.total.values || {}).filter(Boolean).join(' · '))}</div></div>` : ''
    const table = list => `<table><colgroup>${colgroup}</colgroup><thead><tr>${head}</tr></thead><tbody>${list}</tbody></table>`
    if (signatureTail) {
      return `<section>${heading}<div class="signature-tail">${table(rows.join(''))}${total}${signaturesHtml}</div></section>`
    }
    return `<section>${heading}${table(rows.join(''))}${total}</section>`
  }
  if (section.type === 'highlight') return `${heading}<div class="refund"><span>${e(section.label)}</span><span>${e(section.value)}</span></div>`
  if (section.type === 'text') return `${heading}<p>${e(section.text || '')}</p>`
  const fields = section.fields || []
  const rows = []
  for (let index = 0; index < fields.length; index += 2) {
    rows.push(`<tr>${fields.slice(index, index + 2).map(field => `<td><span class="label">${e(field.label)}</span> ${e(field.value ?? '—')}</td>`).join('')}${fields.length - index === 1 ? '<td></td>' : ''}</tr>`)
  }
  return `<section>${heading}<table class="details"><tbody>${rows.join('')}</tbody></table></section>`
}

export function statusClass(value) {
  const status = String(value || '').toLowerCase()
  if (status === 'verified') return 'verified'
  if (status === 'pending' || status.includes('pending')) return 'pending'
  if (status === 'rejected') return 'rejected'
  return 'other'
}

export function capitalizeStatus(value) { return String(value || 'Unknown').replaceAll('_', ' ').replace(/^./, character => character.toUpperCase()) }
export function escapeHtml(value) { return String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]) }
export function formatSummaryValue(value) { return typeof value === 'number' ? formatPeso(value) : String(value ?? '') }
export { formatDate, formatDateTime, formatPeso }
