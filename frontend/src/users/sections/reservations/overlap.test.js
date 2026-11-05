import { describe, it, expect } from 'vitest'
import { conflicts, overlapFlags } from './overlap.js'
import { payloadFixture, reservationRow } from './fixtures.js'

const day = '2026-11-05'
const mk = (id, h, m, dur, tables, status = 'pending') => reservationRow(id, `R${id}`, [day, h, m], dur, tables, status)

describe('overlap.js (the client copy of Domain\\Services\\ReservationOverlap)', () => {
  it('agrees with the payload\'s own overlap flags on the shared fixture', () => {
    const { reservations } = payloadFixture()
    const flags = overlapFlags(reservations)
    for (const r of reservations) expect(flags[r.id], `reservation ${r.id}`).toBe(r.overlap)
    expect(Object.values(flags).filter(Boolean)).toHaveLength(2)
  })

  it('is half-open on the duration: ending exactly when the next starts is not a clash', () => {
    expect(conflicts(mk(1, 19, 0, 120, ['3']), mk(2, 21, 0, 60, ['3']))).toBe(false)
    expect(conflicts(mk(1, 19, 0, 120, ['3']), mk(2, 20, 59, 60, ['3']))).toBe(true)
  })

  it('needs a shared table name; a joined booking clashes on either of its names', () => {
    expect(conflicts(mk(1, 19, 0, 120, ['3']), mk(2, 19, 0, 120, ['4']))).toBe(false)
    expect(conflicts(mk(1, 19, 0, 120, ['4', '5']), mk(2, 19, 30, 120, ['5']))).toBe(true)
    expect(conflicts(mk(1, 19, 0, 120, ['4', '5']), mk(2, 19, 30, 120, ['4']))).toBe(true)
    expect(conflicts(mk(1, 19, 0, 120, []), mk(2, 19, 0, 120, []))).toBe(false)
  })

  it('only pending and arrived occupy a table: cancelled and no_show free it', () => {
    expect(conflicts(mk(1, 19, 0, 120, ['3'], 'arrived'), mk(2, 19, 0, 120, ['3'], 'pending'))).toBe(true)
    expect(conflicts(mk(1, 19, 0, 120, ['3'], 'cancelled'), mk(2, 19, 0, 120, ['3']))).toBe(false)
    expect(conflicts(mk(1, 19, 0, 120, ['3'], 'no_show'), mk(2, 19, 0, 120, ['3']))).toBe(false)
  })

  it('flags BOTH sides of a clash and every id is present', () => {
    const flags = overlapFlags([mk(1, 19, 0, 120, ['3']), mk(2, 20, 0, 60, ['3']), mk(3, 12, 0, 60, ['9'])])
    expect(flags).toEqual({ 1: true, 2: true, 3: false })
  })
})
