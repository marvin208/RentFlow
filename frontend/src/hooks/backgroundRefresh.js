import { hasActiveMutation } from '../services/requestActivity.js'

export function replaceDataIfChanged(current, next, update) {
  let equal = Object.is(current, next)
  if (!equal) {
    try { equal = JSON.stringify(current) === JSON.stringify(next) } catch { equal = false }
  }
  if (!equal) update(next)
  return !equal
}

export function abortAfterUnmount(controller, shouldAbort, enqueue = queueMicrotask) {
  enqueue(() => { if (shouldAbort()) controller?.abort() })
}

export function isBackgroundRefreshPaused(documentRef = document) {
  if (hasActiveMutation()) return true
  if (documentRef.visibilityState === 'hidden') return true
  if (documentRef.querySelector('[role="dialog"], [aria-modal="true"]')) return true
  if ([...documentRef.forms].some(form => form.dataset.submitting === 'true')) return true
  return [...documentRef.querySelectorAll('input, textarea, select')].some((control) => {
    if (control.disabled || control.type === 'button' || control.type === 'submit' || control.type === 'reset') return false
    if (control.type === 'file') return Boolean(control.files?.length)
    if (control.type === 'checkbox' || control.type === 'radio') return control.checked !== control.defaultChecked
    if (control.tagName === 'SELECT') return [...control.options].some(option => option.selected !== option.defaultSelected)
    return 'value' in control && control.value !== control.defaultValue
  })
}

export function createBackgroundRefreshScheduler({ refresh, enabled, interval = 60000, random = Math.random, timers = globalThis, documentRef = globalThis.document, windowRef = globalThis.window, now = Date.now }) {
  let timer = null
  let inFlight = false
  let stopped = false
  let failures = 0
  let lastSuccessAt = now()

  async function run() {
    if (!enabled() || stopped) return
    if (inFlight || isBackgroundRefreshPaused(documentRef)) { schedule(); return }
    inFlight = true
    try {
      const result = await refresh()
      if (result === false) failures += 1
      else { failures = 0; lastSuccessAt = now() }
    } catch (error) {
      failures += 1
      if (error?.status === 401) stopped = true
    } finally {
      inFlight = false
      schedule()
    }
  }

  function schedule() {
    if (timer !== null) timers.clearTimeout(timer)
    if (stopped || !enabled()) { timer = null; return }
    const backoff = Math.min(2 ** failures, 16)
    const jitter = 0.9 + random() * 0.2
    timer = timers.setTimeout(() => { timer = null; void run() }, Math.round(interval * backoff * jitter))
  }

  function onFocus() {
    if (now() - lastSuccessAt > 60000) void run()
  }
  function onVisibility() {
    if (documentRef.visibilityState === 'visible') onFocus()
  }
  windowRef?.addEventListener('focus', onFocus)
  documentRef?.addEventListener('visibilitychange', onVisibility)
  schedule()

  return {
    refreshNow: run,
    update() { schedule() },
    dispose() {
      stopped = true
      if (timer !== null) timers.clearTimeout(timer)
      windowRef?.removeEventListener('focus', onFocus)
      documentRef?.removeEventListener('visibilitychange', onVisibility)
    },
  }
}

