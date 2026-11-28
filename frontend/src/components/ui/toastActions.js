export function notifySuccess(message, afterRedirect = false) {
  if (afterRedirect) sessionStorage.setItem('rentflow:toast', message)
  window.dispatchEvent(new CustomEvent('rentflow:toast', { detail: message }))
  if (afterRedirect) window.setTimeout(() => sessionStorage.removeItem('rentflow:toast'), 5000)
}

export function notifyNeutral(message) {
  window.dispatchEvent(new CustomEvent('rentflow:toast', { detail: { message, tone: 'neutral' } }))
}

export function confirmInApp({ title, message, confirmLabel = 'Continue' }) {
  return new Promise(resolve => window.dispatchEvent(new CustomEvent('rentflow:confirm', { detail: { title, message, confirmLabel, resolve } })))
}

export function promptInApp({ title, message, inputLabel = 'Details', inputType = 'text', initialValue = '', confirmLabel = 'Save' }) {
  return new Promise(resolve => window.dispatchEvent(new CustomEvent('rentflow:prompt', { detail: { title, message, inputLabel, inputType, initialValue, confirmLabel, resolve } })))
}
