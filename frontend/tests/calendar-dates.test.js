import assert from 'node:assert/strict'
import test from 'node:test'
import { buildSystemDateRequestBody, formatCalendarDate, parseDateOnly } from '../src/utils/calendarDates.js'
import { serializeApiBody } from '../src/utils/apiRequestBody.js'

test('formats selected date strings without timezone shifts or day/month ambiguity', () => {
  const examples = [
    ['2026-12-26', 'December 26, 2026 (12/26/2026)'],
    ['2026-11-12', 'November 12, 2026 (11/12/2026)'],
    ['2026-12-11', 'December 11, 2026 (12/11/2026)'],
    ['2027-01-05', 'January 5, 2027 (01/05/2027)'],
    ['2026-02-28', 'February 28, 2026 (02/28/2026)'],
    ['2028-02-29', 'February 29, 2028 (02/29/2028)'],
    ['2026-04-30', 'April 30, 2026 (04/30/2026)'],
  ]

  for (const [input, expected] of examples) assert.equal(formatCalendarDate(input), expected)
})

test('builds the system date save body from one validated date string', () => {
  const body = buildSystemDateRequestBody('2026-12-26')
  assert.equal(Object.getPrototypeOf(body), Object.prototype)
  assert.deepEqual(Object.keys(body), ['date'])
  assert.equal(body.date, '2026-12-26')
  assert.equal(serializeApiBody(body), '{"date":"2026-12-26"}')
})

test('rejects invalid selected dates and non-plain API request bodies clearly', () => {
  class HTMLButtonElement {
    constructor() { this._reactFiber = this }
  }
  assert.equal(parseDateOnly('2026-02-29'), null)
  assert.throws(() => buildSystemDateRequestBody('26/12/2026'), /valid YYYY-MM-DD/)
  assert.throws(() => serializeApiBody(new HTMLButtonElement()), /received HTMLButtonElement/)
  assert.throws(() => serializeApiBody(new Date()), /plain object, FormData, or string/)
})
