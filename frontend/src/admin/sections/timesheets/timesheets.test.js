import { describe, it, expect } from 'vitest'
import { athensDate, athensTime, dayLabel, dayName, duration, initials, monthShort, money, runningMinutes, shiftMonth, worstOf } from './timesheets.js'

describe('timesheets formatting', () => {
  it('names days and months in Greek, whatever the runtime locale is', () => {
    expect(dayLabel('2026-11-05')).toBe('Πέμ 5 Νοε')
    expect(dayLabel('2026-10-31')).toBe('Σάβ 31 Οκτ')
    expect(dayName('2026-11-05')).toBe('Πέμπτη 5 Νοεμβρίου')
    expect(monthShort('2026-09')).toBe('Σεπ')
  })

  it('formats a duration like the Hours app and money like the Reports page', () => {
    expect(duration(187)).toBe('3ω 07λ')
    expect(duration(0)).toBe('0ω 00λ')
    expect(duration(1750)).toBe('29ω 10λ')
    expect(money(1234.5)).toBe('€1.234,50')
    expect(money(0)).toBe('€0,00')
  })

  it('reads a time off the instant in Athens, and tells a next-day check-out from the same day', () => {
    expect(athensTime('2026-11-02T17:00:00+02:00')).toBe('17:00')
    // 22:30 UTC is 00:30 the next day in Athens: the time is Athens's, not the runtime's.
    expect(athensTime('2026-11-02T22:30:00+00:00')).toBe('00:30')
    expect(athensDate('2026-11-02T22:30:00+00:00')).toBe('2026-11-03')
  })

  it('counts a running shift from the server clock, never from the client one', () => {
    expect(runningMinutes('2026-11-05T11:20:00+02:00', '2026-11-05T21:40:00+02:00')).toBe(620)
    // A check-in after serverNow (clock skew, a typo) is 0, not negative.
    expect(runningMinutes('2026-11-05T22:00:00+02:00', '2026-11-05T21:40:00+02:00')).toBe(0)
  })

  it('moves a YYYY-MM key across a year boundary', () => {
    expect(shiftMonth('2026-01', -1)).toBe('2025-12')
    expect(shiftMonth('2025-12', 1)).toBe('2026-01')
    expect(shiftMonth('2026-11', 0)).toBe('2026-11')
  })

  it('takes initials from the first two words', () => {
    expect(initials('Μαρία Παπαδάκη')).toBe('ΜΠ')
    expect(initials('Μαρία')).toBe('Μ')
  })

  it('says a day is red when any shift is wrong, amber when it only lacks a check-out or a rate', () => {
    expect(worstOf([{ flag: 'no_checkout' }, { flag: 'over12' }])).toBe('bad')
    expect(worstOf([{ flag: 'no_checkout' }])).toBe('warn')
    expect(worstOf([{ flag: 'no_rate' }])).toBe('warn')
    expect(worstOf([{ flag: 'wrong' }])).toBe('bad')
    expect(worstOf([{ flag: null }])).toBe('')
    expect(worstOf([])).toBe('')
  })
})
