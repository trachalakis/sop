import { describe, it, expect } from 'vitest'
import { familyLabel, agoLabel, elapsedLabel, timeLabel, money, percent, minutesBetween } from './labels.js'

const at = (hh, mm, ss = 0) => `2026-12-08T${String(hh).padStart(2, '0')}:${String(mm).padStart(2, '0')}:${String(ss).padStart(2, '0')}+02:00`

describe('labels', () => {
  it('familyLabel: 1..26 are A..Z, then the number', () => {
    expect(familyLabel(1)).toBe('A')
    expect(familyLabel(2)).toBe('B')
    expect(familyLabel(26)).toBe('Z')
    expect(familyLabel(27)).toBe('27')
    expect(familyLabel(0)).toBe('0')
  })

  it('agoLabel at 0 min, 59 min and 70 min', () => {
    expect(agoLabel(at(20, 0), at(20, 0, 59))).toBe('μόλις τώρα')
    expect(agoLabel(at(20, 0), at(20, 1))).toBe('πριν 1 λεπτό')
    expect(agoLabel(at(20, 0), at(20, 59, 59))).toBe('πριν 59 λεπτά')
    expect(agoLabel(at(20, 0), at(21, 10))).toBe('πριν 1ω 10λ')
  })

  it('elapsedLabel at 0, 59, 70 and 120 min', () => {
    expect(elapsedLabel(at(20, 0), at(20, 0))).toBe('0λ')
    expect(elapsedLabel(at(20, 0), at(20, 59))).toBe('59λ')
    expect(elapsedLabel(at(20, 5), at(21, 15))).toBe('1ω 10λ')
    expect(elapsedLabel(at(20, 0), at(22, 0))).toBe('2ω')
  })

  it('a timestamp after serverNow counts as zero', () => {
    expect(minutesBetween(at(21, 0), at(20, 0))).toBe(0)
    expect(agoLabel(at(21, 0), at(20, 0))).toBe('μόλις τώρα')
  })

  it('timeLabel is the Athens clock whatever the offset written', () => {
    expect(timeLabel('2026-12-08T20:05:00+02:00')).toBe('20:05')
    expect(timeLabel('2026-12-08T18:05:00Z')).toBe('20:05')
  })

  it('money formats cents in Greek', () => {
    expect(money(8400)).toMatch(/^84,00\s?€$/)
    expect(money(0)).toMatch(/^0,00\s?€$/)
  })

  it('percent is clamped and safe on a zero total', () => {
    expect(percent(3000, 8400)).toBe(36)
    expect(percent(9000, 8400)).toBe(100)
    expect(percent(10, 0)).toBe(0)
  })
})
