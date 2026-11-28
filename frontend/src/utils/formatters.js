import { formatCalendarDate, parseDateOnly } from './calendarDates.js'

const manila = 'Asia/Manila'

export function formatPeso(value) {
  const amount = Number(value ?? 0)
  return `\u20b1${new Intl.NumberFormat('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(amount)}`
}

export function formatDate(value) {
  if (!value) return '\u2014'
  if (parseDateOnly(String(value))) return formatCalendarDate(String(value), 'numeric')
  const dateOnly = /^\d{4}-\d{2}-\d{2}$/.test(String(value))
  const date = dateOnly ? new Date(`${value}T00:00:00+08:00`) : new Date(value)
  if (Number.isNaN(date.getTime())) return String(value)
  return new Intl.DateTimeFormat('en-US', { timeZone: manila, month: '2-digit', day: '2-digit', year: 'numeric' }).format(date)
}

export function formatTime(value) {
  if (!value) return '\u2014'
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return String(value)
  return new Intl.DateTimeFormat('en-US', { timeZone: manila, hour: '2-digit', minute: '2-digit', hour12: true }).format(date)
}

export function formatDateTime(value) {
  if (!value) return '\u2014'
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return String(value)
  return new Intl.DateTimeFormat('en-US', {
    timeZone: manila, month: '2-digit', day: '2-digit', year: 'numeric',
    hour: '2-digit', minute: '2-digit', hour12: true,
  }).format(date)
}
