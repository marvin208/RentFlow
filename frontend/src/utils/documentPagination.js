/**
 * Assign measured table rows to pages while reserving a final block for the
 * minimum trailing rows, totals, and signatures.
 */
export function paginateDocumentRows({ rowHeights, availablePageHeights, headerHeights, minimumSignatureRows = 3, trailingHeight = 0 }) {
  const pages = []
  const capacityAt = index => Math.max(0, (availablePageHeights[Math.min(index, availablePageHeights.length - 1)] || 0) - (headerHeights[Math.min(index, headerHeights.length - 1)] || 0))
  if (!availablePageHeights.length) return pages
  const tailCount = Math.min(minimumSignatureRows, rowHeights.length)
  const split = rowHeights.length - tailCount
  let pageIndex = 0
  let used = 0
  const startPage = () => pages.push({ header: pages.length ? 'slim' : 'full', rows: [], signatures: false, pageNumber: pages.length + 1 })
  startPage()
  for (let row = 0; row < split; row += 1) {
    if (used + rowHeights[row] > capacityAt(pageIndex)) {
      pageIndex += 1
      used = 0
      startPage()
    }
    pages[pageIndex].rows.push(row)
    used += rowHeights[row]
  }
  const tailHeight = rowHeights.slice(split).reduce((sum, height) => sum + height, 0) + trailingHeight
  if (used + tailHeight > capacityAt(pageIndex)) {
    pageIndex += 1
    startPage()
  }
  for (let row = split; row < rowHeights.length; row += 1) pages[pageIndex].rows.push(row)
  pages[pageIndex].signatures = true
  return pages
}

export function getDocumentPageLabels(pageCount) {
  return Array.from({ length: pageCount }, (_, index) => `Page ${index + 1} of ${pageCount}`)
}
