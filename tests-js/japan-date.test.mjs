import test from 'node:test'
import assert from 'node:assert/strict'
import { japanDate } from '../resources/js/lib/japanDate.mjs'

test('business dates switch at midnight in Tokyo, including New Year', () => {
  for (const [instant, expected] of [
    ['2026-12-31T14:59:59Z', '2026-12-31'],
    ['2026-12-31T15:00:00Z', '2027-01-01'],
    ['2026-11-30T23:59:59Z', '2026-12-01'],
    ['2026-12-01T00:00:00Z', '2026-12-01'],
  ]) assert.equal(japanDate(new Date(instant)), expected)
})
