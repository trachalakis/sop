import { describe, it, expect } from 'vitest'
import { monthName, duration, clock, euros, eurosWhole, timeOf, dayOf, dayOfDate, dayMonthOfNear, longDayOf, monthKeyOf, yearOf } from './format.js'

const plain = (s) => s.replace(/ /g, ' ')

describe('format', () => {
  it('names months in the Greek nominative, whatever the phone speaks', () => {
    expect(monthName('2026-11')).toBe('Νοέμβριος')
    expect(monthName('2026-10')).toBe('Οκτώβριος')
    expect(monthName('2026-03')).toBe('Μάρτιος')
  })

  it('formats instants in Athens, not in the phone zone', () => {
    // 22:30 UTC on the 2nd is 00:30 on the 3rd in Athens (UTC+2).
    expect(timeOf('2026-11-02T22:30:00Z')).toBe('00:30')
    expect(dayOf('2026-11-02T22:30:00Z')).toBe('Τρί 3')
    expect(longDayOf('2026-11-03T20:40:05+02:00')).toBe('Τρίτη 3 Νοεμβρίου')
  })

  it('names a calendar date by its own key, in Greek, in any zone', () => {
    expect(dayOfDate('2026-10-31')).toBe('Σάβ 31')
    expect(dayOfDate('2026-11-01')).toBe('Κυρ 1')
  })

  it('writes hours, durations and money the Greek way', () => {
    expect(duration(445)).toBe('7ω 25λ')
    expect(duration(0)).toBe('0ω 00λ')
    expect(clock(7805)).toBe('2:10:05')
    expect(plain(euros(19.5))).toBe('19,50 €')
    expect(plain(eurosWhole(1517.25))).toBe('1.517 €')
  })

  it('adds the year to a date that is not in the reference instant\'s Athens year', () => {
    const now = '2026-11-03T20:40:05+02:00'
    expect(dayMonthOfNear('2026-11-02T01:10:00+02:00', now)).toBe('Δευ 2 Νοε')
    expect(dayMonthOfNear('2024-09-30T10:00:00+03:00', now)).toBe('Δευ 30 Σεπ 2024')
    // the year is the Athens year: 23:30 UTC on New Year's Eve is already next year there, so it is the SAME year as a January now
    expect(dayMonthOfNear('2025-12-31T23:30:00Z', '2026-01-05T12:00:00+02:00')).toBe('Πέμ 1 Ιαν')
    expect(dayMonthOfNear('2025-12-31T21:30:00+02:00', '2026-01-05T12:00:00+02:00')).toBe('Τετ 31 Δεκ 2025')
  })

  it('reads the Athens month and year off the server ISO string', () => {
    expect(monthKeyOf('2026-11-03T20:40:05+02:00')).toBe('2026-11')
    expect(yearOf('2026-11-03T20:40:05+02:00')).toBe('2026')
  })
})
