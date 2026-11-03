import { describe, it, expect } from 'vitest'
import { shiftDay, duration, money, athensTime } from './attendance.js'

describe('attendance helpers', () => {
  it('moves a day key by whole calendar days, across month and year ends', () => {
    expect(shiftDay('2026-11-05', -1)).toBe('2026-11-04')
    expect(shiftDay('2026-11-01', -1)).toBe('2026-10-31')
    expect(shiftDay('2026-12-31', 1)).toBe('2027-01-01')
    expect(shiftDay('2028-02-28', 1)).toBe('2028-02-29')
  })

  it('formats figures the Greek way, on the Athens clock', () => {
    expect(duration(698)).toBe('11ω 38λ')
    expect(money(1234.5)).toBe('€1.234,50')
    expect(athensTime('2026-11-05T19:40:00+00:00')).toBe('21:40')
  })
})
