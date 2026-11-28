import { jsPDF } from 'jspdf'
import regularFontUrl from '../assets/fonts/Arial-Regular.ttf?url'
import boldFontUrl from '../assets/fonts/Arial-Bold.ttf?url'
import {
  chooseDocumentOrientation,
  documentLayout,
  documentTheme,
  normalizeDocument,
  pageNumberLabel,
  renderDocumentHtml,
  statusClass,
  capitalizeStatus,
} from './documentLayout.js'
import { paginateDocumentRows } from './documentPagination.js'

const pointsPerMillimeter = 72 / 25.4
const margin = documentLayout.marginMm * pointsPerMillimeter
const logoPath = '/image/rentflow-logo.png'

export async function printSelectedDocument(input) {
  const document = normalizeDocument(input)
  const frame = window.document.createElement('iframe')
  frame.setAttribute('aria-hidden', 'true')
  frame.title = document.title
  Object.assign(frame.style, { position: 'fixed', left: '-10000px', top: '0', width: '1000px', height: '1000px', border: '0' })
  window.document.body.appendChild(frame)
  const target = frame.contentWindow
  if (!target) { frame.remove(); return false }
  let cleaned = false
  const cleanup = () => {
    if (!cleaned) {
      cleaned = true
      clearTimeout(fallback)
      frame.remove()
    }
  }
  let fallback
  fallback = setTimeout(cleanup, 120000)
  target.addEventListener('afterprint', cleanup, { once: true })
  target.document.open()
  target.document.write(renderDocumentHtml(document, logoPath, regularFontUrl, boldFontUrl))
  target.document.close()
  await new Promise(resolve => {
    if (target.document.readyState === 'complete') resolve()
    else target.addEventListener('load', resolve, { once: true })
  })
  await Promise.all([
    target.document.fonts?.ready || Promise.resolve(),
    ...[...target.document.images].map(image => image.decode?.().catch(() => {}) || Promise.resolve()),
  ])
  target.document.title = document.title
  clearTimeout(fallback)
  fallback = setTimeout(cleanup, 120000)
  target.focus()
  target.print()
  return true
}

export async function saveReportPdf(input) {
  const document = normalizeDocument(input)
  if (!document.sections.length && !document.summary.length) throw new Error('There is no report content to export.')
  const orientation = document.orientation || chooseDocumentOrientation(document)
  const pdf = new jsPDF({ unit: 'pt', format: 'a4', orientation, compress: true })
  await embedUnicodeFonts(pdf)
  const logo = await loadLogoDataUrl()
  const pageWidth = pdf.internal.pageSize.getWidth()
  const pageHeight = pdf.internal.pageSize.getHeight()
  const contentWidth = pageWidth - margin * 2
  const pageDocWidth = Math.min(contentWidth, documentLayout.pageWidthPx * documentLayout.pxToPt)
  const docLeft = (pageWidth - pageDocWidth) / 2
  const bodyPadX = documentLayout.bodyPadX * documentLayout.pxToPt
  const left = docLeft + bodyPadX
  const width = pageDocWidth - bodyPadX * 2
  const footerHeight = 30
  const bodySize = document.singlePage ? 7.5 : 8.25
  let y = margin

  const setFont = (style = 'normal', size = bodySize, color = documentTheme.text) => {
    pdf.setFont('RentFlowArial', style)
    pdf.setFontSize(size)
    pdf.setTextColor(color)
  }
  const wrapped = (value, width, size = bodySize, style = 'normal') => {
    setFont(style, size)
    return pdf.splitTextToSize(String(value ?? ''), Math.max(width, 1))
  }
  const lineHeight = size => size * 1.28
  const drawLines = (lines, x, top, { size = bodySize, style = 'normal', color = documentTheme.text, align = 'left' } = {}) => {
    setFont(style, size, color)
    lines.forEach((line, index) => pdf.text(line, x, top + size + index * lineHeight(size), { align }))
    return lines.length * lineHeight(size)
  }
  const addPage = () => {
    pdf.addPage('a4', orientation)
    y = margin
    drawRunningHeader()
  }
  const ensureSpace = height => {
    if (y + height > pageHeight - margin - footerHeight && y > margin) addPage()
  }
  const drawHeader = () => {
    const stripHeight = documentLayout.stripPx * documentLayout.pxToPt
    pdf.setFillColor(documentTheme.maroon)
    pdf.rect(docLeft, y, pageDocWidth, stripHeight, 'F')
    y += stripHeight + documentLayout.bodyPadTop * documentLayout.pxToPt
    const logoSize = documentLayout.logoPx * documentLayout.pxToPt
    if (logo) pdf.addImage(logo, 'PNG', left, y, logoSize, logoSize)
    setFont('bold', 11.25, '#1f1f1f')
    pdf.text('RentFlow', left + logoSize + 7.5, y + 11)
    setFont('normal', 8.25, '#555555')
    const identity = document.audience === 'tenant' ? `Tenant: ${document.tenantName || document.actorName}${document.room ? ` | Room ${document.room}` : ''}` : `Landlord: ${document.landlordName}`
    pdf.text(identity, left + logoSize + 7.5, y + 23, { maxWidth: width * 0.5 })
    setFont('bold', 12, documentTheme.maroon)
    pdf.text(document.displayTitle || document.title, left + width, y + 10, { align: 'right', maxWidth: width * 0.48 })
    setFont('normal', 8.25, '#555555')
    if (document.subtitle) pdf.text(document.subtitle, left + width, y + 23, { align: 'right', maxWidth: width * 0.48 })
    y += logoSize + 4
    const filters = document.filters.length ? ` | ${document.filters.join(' | ')}` : ''
    setFont('normal', 8.25, documentTheme.muted)
    pdf.text(`Generated ${manilaDateTime(document.generatedAt)} (Asia/Manila) by ${document.actorName}, ${document.actorRole}${filters}`, left, y + 7, { maxWidth: width })
    y += 18
  }
  const drawRunningHeader = () => {
    const height = 3
    pdf.setFillColor(documentTheme.maroon)
    pdf.rect(docLeft, y, pageDocWidth, height, 'F')
    setFont('bold', 8.25, documentTheme.maroon)
    pdf.text(`RentFlow - ${document.title}`, left, y + 14, { maxWidth: width * 0.65 })
    setFont('normal', 8.25, documentTheme.muted)
    pdf.text(`Landlord: ${document.landlordName}`, left + width, y + 14, { align: 'right', maxWidth: width * 0.32 })
    pdf.setDrawColor(documentTheme.rowRule); pdf.setLineWidth(0.375); pdf.line(left, y + 18, left + width, y + 18)
    y += 24
  }

  const drawSummary = () => {
    if (!document.summary.length) return
    const rows = document.summaryRows || [document.summary]
    for (const row of rows) {
      const gap = documentLayout.cardGapPx * documentLayout.pxToPt
      const tileWidth = (width - gap * (row.length - 1)) / row.length
      const tileHeight = 31.5
      ensureSpace(tileHeight + 4)
      row.forEach((tile, index) => {
        const x = left + index * (tileWidth + gap)
        pdf.setDrawColor(documentTheme.cardBorder); pdf.setLineWidth(0.75); pdf.rect(x, y, tileWidth, tileHeight, 'S')
        pdf.setFillColor(documentTheme.maroon); pdf.rect(x, y, documentLayout.cardLeftPx * documentLayout.pxToPt, tileHeight, 'F')
        drawLines(wrapped(tile.label, tileWidth - 10, 8.25, 'normal').slice(0, 1), x + 7, y + 4, { size: 8.25, color: documentTheme.muted })
        drawLines(wrapped(tile.value, tileWidth - 10, 10.5, 'bold').slice(0, 1), x + 7, y + 16, { size: 10.5, style: 'bold', color: documentTheme.text })
      })
      y += tileHeight + 4
    }
  }

  const drawHeading = heading => {
    const height = 18
    ensureSpace(height)
    pdf.setFillColor(documentTheme.lightMaroon); pdf.rect(left, y, width, height, 'F')
    drawLines(wrapped(heading, width - 10, 8.25, 'bold').slice(0, 1), left + 5, y + 3, { size: 8.25, style: 'bold', color: documentTheme.maroon })
    y += height + 3
  }

  const drawDetails = (section, reserveSignatures = false) => {
    const fields = section.fields || []
    const gap = 12
    const colWidth = (width - gap) / 2
    const colHeights = [0, 0]
    const prepared = fields.map(field => {
      const col = colHeights[0] <= colHeights[1] ? 0 : 1
      const label = wrapped(field.label, colWidth, 7.5, 'normal')
      const value = wrapped(field.value ?? '—', colWidth, bodySize, 'normal')
      const height = label.length * lineHeight(7.5) + value.length * lineHeight(bodySize) + 8
      colHeights[col] += height
      return { col, label, value, height }
    })
    const blockHeight = Math.max(...colHeights, 0)
    ensureSpace(blockHeight + 4 + (reserveSignatures ? 48 : 0))
    const starts = [y, y]
    prepared.forEach(field => {
      const x = left + field.col * (colWidth + gap)
      let top = starts[field.col]
      drawLines(field.label, x, top, { size: 7.5, color: documentTheme.muted })
      top += field.label.length * lineHeight(7.5) + 2
      drawLines(field.value, x, top, { size: bodySize })
      top += field.value.length * lineHeight(bodySize) + 5
      pdf.setDrawColor('#e8e0e2')
      pdf.setLineWidth(0.5)
      pdf.line(x, top, x + colWidth, top)
      starts[field.col] = top + 3
    })
    y += blockHeight + 5
  }

  const drawTable = section => {
    const columns = section.columns || []
    if (!columns.length) return
    const gap = 5
    const weights = section.widths || columns.map(column => column.width || Math.max(12, Math.min(42, String(column.label || '').length * (column.align === 'right' ? 1.15 : 1))))
    const totalWeight = weights.reduce((sum, weight) => sum + weight, 0)
    const widths = weights.map(weight => width * weight / totalWeight)
    const fontSize = document.singlePage ? 7.5 : 8.25
    const headerHeight = Math.max(18, ...columns.map((column, index) => wrapped(column.label, widths[index] - gap * 2, fontSize, 'bold').length * lineHeight(fontSize) + 7))
    const drawTableHeader = () => {
      ensureSpace(headerHeight)
      pdf.setFillColor(documentTheme.lightMaroon)
      pdf.rect(left, y, width, headerHeight, 'F')
      let x = left
      columns.forEach((column, index) => {
        const lines = wrapped(column.label, widths[index] - gap * 2, fontSize, 'bold')
        drawLines(lines, column.align === 'right' ? x + widths[index] - gap : x + gap, y + 3, { size: fontSize, style: 'bold', color: documentTheme.maroon, align: column.align === 'center' ? 'center' : column.align || 'left' })
        x += widths[index]
      })
      y += headerHeight
    }
    drawTableHeader()
    const rows = section.rows || []
    const measuredHeights = rows.map(row => {
      const cells = columns.map((column, index) => wrapped(column.key === 'status' ? capitalizeStatus(row[column.key]) : row[column.key] ?? '', widths[index] - gap * 2, fontSize))
      return Math.max(17, ...cells.map(lines => lines.length * lineHeight(fontSize) + 6))
    })
    const isLastTable = document.sections.filter(item => item.type === 'table').at(-1) === section
    let signatureReserve = isLastTable && document.signatures.length ? 48 : 0
    if (isLastTable && document.refund) signatureReserve += 38
    if (isLastTable && document.status) signatureReserve += 18
    if (isLastTable && document.verifiedLine) signatureReserve += 22
    const pageCapacity = pageHeight - margin - footerHeight
    const startCapacity = Math.max(0, pageCapacity - y)
    const continuationCapacity = pageCapacity - margin - 36 - headerHeight
    const pagePlan = paginateDocumentRows({
      rowHeights: measuredHeights,
      availablePageHeights: [startCapacity, continuationCapacity],
      headerHeights: [0, 0],
      minimumSignatureRows: 3,
      trailingHeight: (section.total ? 20 : 0) + signatureReserve,
    })
    let activePage = 0
    rows.forEach((row, rowIndex) => {
      const cells = columns.map((column, index) => wrapped(row[column.key] ?? '', widths[index] - gap * 2, fontSize))
      const rowHeight = Math.max(17, ...cells.map(lines => lines.length * lineHeight(fontSize) + 6))
      const plannedPage = pagePlan.findIndex(page => page.rows.includes(rowIndex))
      if (plannedPage > activePage || y + rowHeight > pageHeight - margin - footerHeight) {
        addPage()
        drawTableHeader()
        activePage = Math.max(activePage + 1, plannedPage)
      }
      let x = left
      columns.forEach((column, index) => {
        const textX = column.align === 'right' ? x + widths[index] - gap : x + gap
        if (column.key === 'status') {
          const value = String(row[column.key] || 'Unknown')
          const badge = statusClass(value)
          const palettes = { verified: [documentTheme.verifiedBg, documentTheme.verifiedText], pending: [documentTheme.pendingBg, documentTheme.pendingText], rejected: [documentTheme.rejectedBg, documentTheme.rejectedText], other: [documentTheme.otherBg, documentTheme.otherText] }
          const [fill, color] = palettes[badge]
          const label = capitalizeStatus(value)
          const badgeWidth = Math.min(widths[index] - 4, pdf.getTextWidth(label) + 12)
          const badgeX = x + Math.max(2, (widths[index] - badgeWidth) / 2)
          pdf.setFillColor(fill); pdf.roundedRect(badgeX, y + 2.25, badgeWidth, 9.75, 7.5, 7.5, 'F')
          setFont('normal', 7.5, color); pdf.text(label, badgeX + badgeWidth / 2, y + 9.5, { align: 'center', maxWidth: badgeWidth - 4 })
        } else drawLines(cells[index], textX, y + 4, { size: fontSize, align: column.align || 'left' })
        x += widths[index]
      })
      pdf.setDrawColor(documentTheme.rowRule)
      pdf.setLineWidth(0.375)
      pdf.line(left, y + rowHeight, left + width, y + rowHeight)
      y += rowHeight
    })
    if (section.total) {
      const height = 20
      if (y + height > pageHeight - margin - footerHeight) addPage()
      const value = section.total.value || Object.values(section.total.values || {}).filter(Boolean).join(' · ')
      const text = `${section.total.label}   ${value}`
      setFont('bold', 9, documentTheme.maroon)
      const boxWidth = pdf.getTextWidth(text) + 24
      const boxX = left + width - boxWidth
      pdf.setFillColor(documentTheme.lightMaroon); pdf.rect(boxX, y, boxWidth, height, 'F')
      pdf.text(text, boxX + 12, y + 13.5)
      y += height + 3
    }
  }

  const drawHighlight = (section, reserveSignatures = false) => {
    const height = 31
    ensureSpace(height + (reserveSignatures ? 48 : 0))
    pdf.setDrawColor(documentTheme.maroon)
    pdf.setLineWidth(1.5)
    pdf.line(margin, y, margin + contentWidth, y)
    drawLines(wrapped(section.label, contentWidth * 0.65, 11.25, 'bold'), margin + 6, y + 6, { size: 11.25, style: 'bold', color: documentTheme.maroon })
    drawLines(wrapped(section.value, contentWidth * 0.32, 11.25, 'bold'), margin + contentWidth - 6, y + 6, { size: 11.25, style: 'bold', color: documentTheme.maroon, align: 'right' })
    pdf.line(margin, y + height, margin + contentWidth, y + height)
    y += height + 6
  }

  const drawTextSection = (section, reserveSignatures = false) => {
    const lines = wrapped(section.text, contentWidth, bodySize)
    ensureSpace(lines.length * lineHeight(bodySize) + 6 + (reserveSignatures ? 48 : 0))
    y += drawLines(lines, margin, y, { size: bodySize }) + 6
  }

  const drawSignatures = () => {
    if (!document.signatures.length) return
    const signatureWidth = width * 0.4
    const height = 28
    ensureSpace(height + 12)
    document.signatures.forEach((label, index) => {
      const x = left + (document.signatures.length === 1 ? 0 : index * (width - signatureWidth))
      pdf.setDrawColor(documentTheme.rule)
      pdf.setLineWidth(0.75)
      pdf.line(x, y + 17, x + signatureWidth, y + 17)
      drawLines(wrapped(label, signatureWidth, 8.25), x, y + 19, { size: 8.25, color: '#555555' })
    })
    y += height
  }

  drawHeader()
  drawSummary()
  for (const [sectionIndex, section] of document.sections.entries()) {
    const reserveSignatures = sectionIndex === document.sections.length - 1 && document.signatures.length > 0
    if (section.heading) drawHeading(section.heading)
    if (section.type === 'table') drawTable(section)
    else if (section.type === 'highlight') drawHighlight(section, reserveSignatures)
    else if (section.type === 'text') drawTextSection(section, reserveSignatures)
    else drawDetails(section, reserveSignatures)
    y += 4
  }
  if (document.refund) {
    const height = 27
    ensureSpace(height + (document.signatures.length ? 40 : 0))
    pdf.setFillColor(documentTheme.lightMaroon); pdf.rect(left, y, width, height, 'F')
    pdf.setFillColor(documentTheme.maroon); pdf.rect(left, y, documentLayout.cardLeftPx * documentLayout.pxToPt, height, 'F')
    setFont('bold', 10.5, documentTheme.maroon)
    pdf.text('Refund to tenant', left + 8, y + 17)
    pdf.text(document.refund, left + width - 8, y + 17, { align: 'right' })
    y += height + 5
  }
  if (document.status) {
    const palette = document.status === 'Verified' ? [documentTheme.verifiedBg, documentTheme.verifiedText] : [documentTheme.otherBg, documentTheme.otherText]
    const statusWidth = 48
    pdf.setFillColor(palette[0]); pdf.roundedRect(left, y, statusWidth, 10, 7.5, 7.5, 'F')
    setFont('normal', 7.5, palette[1]); pdf.text(document.status, left + statusWidth / 2, y + 7.5, { align: 'center' })
    y += 15
  }
  if (document.verifiedLine) {
    setFont('normal', 8.25, '#555555')
    const lines = wrapped(document.verifiedLine, width, 8.25)
    y += drawLines(lines, left, y, { size: 8.25, color: '#555555' }) + 4
  }
  drawSignatures()

  const pageCount = pdf.internal.getNumberOfPages()
  for (let current = 1; current <= pageCount; current += 1) {
    pdf.setPage(current)
    pdf.setDrawColor(documentTheme.rowRule)
    pdf.setLineWidth(0.375)
    pdf.line(left, pageHeight - margin - 12, left + width, pageHeight - margin - 12)
    setFont('normal', 8.25, documentTheme.muted)
    pdf.text(document.footerText || 'System-generated by RentFlow', left, pageHeight - margin + 1)
    pdf.text(pageNumberLabel(current, pageCount), left + width, pageHeight - margin + 1, { align: 'right' })
  }
  const output = pdf.output('arraybuffer')
  const bytes = new Uint8Array(output)
  if (bytes[0] !== 0x25 || bytes[1] !== 0x50 || bytes[2] !== 0x44 || bytes[3] !== 0x46 || bytes.length < 1000 || pageCount < 1) {
    throw new Error('PDF rendering produced an empty or invalid document.')
  }
  const blob = new Blob([output], { type: 'application/pdf' })
  if (document.filename !== false) {
    const url = URL.createObjectURL(blob)
    const link = window.document.createElement('a')
    link.href = url
    link.download = document.filename || 'RentFlow_Document.pdf'
    window.document.body.appendChild(link)
    link.click()
    link.remove()
    setTimeout(() => URL.revokeObjectURL(url), 1000)
  }
  return blob
}

async function embedUnicodeFonts(pdf) {
  const [regular, bold] = await Promise.all([fetch(regularFontUrl), fetch(boldFontUrl)])
  if (!regular.ok || !bold.ok) throw new Error('The embedded Arial font could not be loaded.')
  pdf.addFileToVFS('RentFlowArial-Regular.ttf', await toBase64(await regular.arrayBuffer()))
  pdf.addFileToVFS('RentFlowArial-Bold.ttf', await toBase64(await bold.arrayBuffer()))
  pdf.addFont('RentFlowArial-Regular.ttf', 'RentFlowArial', 'normal')
  pdf.addFont('RentFlowArial-Bold.ttf', 'RentFlowArial', 'bold')
}

async function loadLogoDataUrl() {
  const response = await fetch(logoPath)
  if (!response.ok) throw new Error('The RentFlow logo could not be loaded for the PDF.')
  return `data:image/png;base64,${await toBase64(await response.arrayBuffer())}`
}

async function toBase64(buffer) {
  const bytes = new Uint8Array(buffer)
  let binary = ''
  for (let offset = 0; offset < bytes.length; offset += 0x8000) binary += String.fromCharCode(...bytes.subarray(offset, offset + 0x8000))
  return btoa(binary)
}

function manilaDateTime(date) {
  return new Intl.DateTimeFormat('en-US', {
    timeZone: 'Asia/Manila', month: '2-digit', day: '2-digit', year: 'numeric',
    hour: '2-digit', minute: '2-digit', hour12: true,
  }).format(date).replace(',', '')
}
