const MONTH_NAMES = [
  'January', 'February', 'March', 'April', 'May', 'June',
  'July', 'August', 'September', 'October', 'November', 'December',
]

export function parseDateOnly(value) {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return null
  const [year, month, day] = value.split('-').map(Number)
  const monthLength = new Date(Date.UTC(year, month, 0)).getUTCDate()
  if (month < 1 || month > 12 || day < 1 || day > monthLength) return null
  return { year, month, day }
}

export function formatCalendarDate(value, style = 'combined') {
  const parts = parseDateOnly(value)
  if (!parts) return String(value || '')
  const long = `${MONTH_NAMES[parts.month - 1]} ${parts.day}, ${parts.year}`
  const numeric = `${String(parts.month).padStart(2, '0')}/${String(parts.day).padStart(2, '0')}/${parts.year}`
  if (style === 'long') return long
  if (style === 'numeric') return numeric
  return `${long} (${numeric})`
}

export function buildSystemDateRequestBody(date) {
  if (!parseDateOnly(date)) {
    throw new TypeError('System date must be a valid YYYY-MM-DD date string.')
  }
  return { date }
}
