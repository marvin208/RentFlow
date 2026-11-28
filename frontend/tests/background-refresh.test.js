import assert from 'node:assert/strict'
import test from 'node:test'
import { abortAfterUnmount, createBackgroundRefreshScheduler, replaceDataIfChanged } from '../src/hooks/backgroundRefresh.js'

function harness() {
  let now = 0
  let nextId = 1
  const pending = new Map()
  const listeners = new Map()
  const timers = {
    setTimeout(callback, delay) { const id = nextId++; pending.set(id, { callback, at: now + delay }); return id },
    clearTimeout(id) { pending.delete(id) },
  }
  const events = {
    listeners,
    addEventListener(type, callback) { listeners.set(type, callback) },
    removeEventListener(type) { listeners.delete(type) },
    dispatch(type) { listeners.get(type)?.() },
  }
  const documentRef = {
    visibilityState: 'visible', forms: [],
    addEventListener: events.addEventListener.bind(events),
    removeEventListener: events.removeEventListener.bind(events),
    querySelector: () => null,
    querySelectorAll: () => documentRef.forms.flatMap(form => [...form.elements]),
  }
  function advance(ms) {
    const target = now + ms
    while (true) {
      const due = [...pending.entries()].filter(([, timer]) => timer.at <= target).sort((a, b) => a[1].at - b[1].at)[0]
      if (!due) break
      now = due[1].at
      pending.delete(due[0])
      due[1].callback()
    }
    now = target
  }
  return { timers, events, documentRef, advance, now: () => now, windowRef: events, delays: () => [...pending.values()].map(timer => timer.at - now) }
}

const setup = (h, refresh, enabled = () => true, interval = 60000) => createBackgroundRefreshScheduler({ refresh, enabled, interval, timers: h.timers, documentRef: h.documentRef, windowRef: h.windowRef, now: h.now, random: () => 0.5 })

test('background refresh is paused for hidden tabs, dialogs, and dirty or submitting forms', async () => {
  const h = harness(); let calls = 0
  const scheduler = setup(h, async () => { calls += 1; return true })
  h.documentRef.visibilityState = 'hidden'; h.advance(60000)
  assert.equal(calls, 0)
  h.documentRef.visibilityState = 'visible'; h.documentRef.querySelector = () => ({})
  h.advance(60000); assert.equal(calls, 0)
  h.documentRef.querySelector = () => null
  const input = { value: 'typed', defaultValue: '', type: 'text' }
  h.documentRef.forms = [{ dataset: {}, elements: [input] }]
  h.advance(60000); assert.equal(calls, 0)
  input.value = ''; h.documentRef.forms[0].dataset.submitting = 'true'
  h.advance(60000); assert.equal(calls, 0)
  scheduler.dispose()
})

test('focus refreshes only after more than 60 seconds since success', async () => {
  const h = harness(); let calls = 0
  const scheduler = setup(h, async () => { calls += 1; return true }, () => true, 600000)
  h.events.dispatch('focus'); await Promise.resolve(); assert.equal(calls, 0)
  h.advance(60001); h.events.dispatch('focus'); await Promise.resolve(); await Promise.resolve()
  assert.equal(calls, 1)
  scheduler.dispose()
})

test('only one refresh is in flight, unchanged data skips updates, and errors back off', async () => {
  const h = harness(); let calls = 0; let finish
  const scheduler = setup(h, () => { calls += 1; return new Promise(resolve => { finish = resolve }) }, () => true, 30000)
  h.advance(30000); h.events.dispatch('focus'); assert.equal(calls, 1)
  finish(true); await Promise.resolve(); await Promise.resolve()
  scheduler.dispose()

  const unchanged = { value: 1 }; let updates = 0
  assert.equal(replaceDataIfChanged(unchanged, { value: 1 }, () => { updates += 1 }), false)
  assert.equal(updates, 0)
  assert.equal(replaceDataIfChanged(unchanged, { value: 2 }, () => { updates += 1 }), true)
  assert.equal(updates, 1)

  const retryHarness = harness(); let attempts = 0
  const retry = setup(retryHarness, async () => { attempts += 1; return false }, () => true, 30000)
  retryHarness.advance(30000); await Promise.resolve(); await Promise.resolve()
  assert.equal(attempts, 1)
  assert.deepEqual(retryHarness.delays(), [60000])
  retry.dispose()
})

test('a 401 stops the schedule and a failed refresh does not dispatch logout', async () => {
  const h = harness(); let attempts = 0; let logouts = 0
  h.windowRef.addEventListener('rentflow:unauthorized', () => { logouts += 1 })
  const scheduler = setup(h, async () => { attempts += 1; const error = new Error('unauthorized'); error.status = 401; throw error })
  h.advance(60000); await Promise.resolve(); await Promise.resolve()
  h.advance(600000)
  assert.equal(attempts, 1); assert.equal(logouts, 0)
  scheduler.dispose()
})

test('disposing the scheduler clears its timer and focus listeners', () => {
  const h = harness(); const scheduler = setup(h, async () => true)
  scheduler.dispose()
  assert.equal(h.delays().length, 0)
  assert.equal(h.events.listeners.has('focus'), false)
})

test('resource request abort is deferred across StrictMode effect cleanup and runs on real unmount', async () => {
  const controller = new AbortController(); let mounted = true; const queue = []
  abortAfterUnmount(controller, () => !mounted, callback => queue.push(callback))
  mounted = true; queue.shift()()
  assert.equal(controller.signal.aborted, false)
  abortAfterUnmount(controller, () => !mounted, callback => queue.push(callback))
  mounted = false; queue.shift()()
  assert.equal(controller.signal.aborted, true)
})
