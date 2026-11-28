function messagesFor(value) {
  if (Array.isArray(value)) return value.filter(message => typeof message === 'string' && message.trim())
  return typeof value === 'string' && value.trim() ? [value] : []
}

export function getFieldError(errors, ...keys) {
  for (const key of keys) {
    const message = messagesFor(errors?.[key])[0]
    if (message) return message
  }
  return ''
}

export function getFormErrorSummary(failure, mappedFields = [], fieldSummary = 'Please correct the highlighted fields.', includeSummaryWithUnmapped = false) {
  const entries = Object.entries(failure?.errors || {}).filter(([, value]) => messagesFor(value).length)
  if (!entries.length) return failure?.message || 'Something went wrong. Please try again.'

  const mapped = new Set(mappedFields)
  const mappedEntries = entries.filter(([key]) => mapped.has(key))
  const unmappedMessages = entries
    .filter(([key]) => !mapped.has(key))
    .flatMap(([, value]) => messagesFor(value))

  if (mappedEntries.length && unmappedMessages.length) {
    return `${fieldSummary} ${unmappedMessages.join(' ')}`
  }
  if (mappedEntries.length) return fieldSummary
  if (includeSummaryWithUnmapped) return `${fieldSummary} ${unmappedMessages.join(' ')}`
  return unmappedMessages.join(' ')
}
