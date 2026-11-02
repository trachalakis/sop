import { describe, it, expect, afterEach, vi } from 'vitest'
import { clock, created, relative } from './queue.js'

const NOW = '2026-11-02T21:47:30+02:00'

describe('queue time helpers', () => {
  afterEach(() => vi.useRealTimers())

  it('reads the wall clock off the server string, whatever zone the browser is in', () => {
    expect(clock('2026-11-02T21:47:30+02:00')).toBe('21:47')
    expect(clock('2026-07-02T09:05:00+03:00')).toBe('09:05')
    expect(clock(null)).toBe('')
    expect(clock('garbage')).toBe('')
  })

  it('says today for the server\'s today and a date otherwise', () => {
    expect(created('2026-11-02T20:05:00+02:00', NOW)).toBe('Σήμερα 20:05')
    expect(created('2026-10-19T20:05:00+03:00', NOW)).toBe('19/10 20:05')
    expect(created(null, NOW)).toBe('')
  })

  it('measures against serverNow in whole units, singular and plural', () => {
    const ago = (s) => relative(new Date(Date.parse(NOW) - s * 1000).toISOString(), NOW)
    expect(ago(20)).toBe('μόλις τώρα')
    expect(ago(60)).toBe('πριν από 1 λεπτό')
    expect(ago(59 * 60)).toBe('πριν από 59 λεπτά')
    expect(ago(3600)).toBe('πριν από 1 ώρα')
    expect(ago(5 * 3600)).toBe('πριν από 5 ώρες')
    expect(ago(86400)).toBe('πριν από 1 ημέρα')
    expect(ago(3 * 86400)).toBe('πριν από 3 ημέρες')
  })

  it('a timestamp ahead of serverNow is "just now", and an unreadable one is empty, never NaN', () => {
    expect(relative('2026-11-02T21:50:00+02:00', NOW)).toBe('μόλις τώρα')
    expect(relative(null, NOW)).toBe('')
    expect(relative('2026-11-02T21:45:00+02:00', null)).toBe('')
  })

  it('does not read the browser clock', () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2031-01-01T00:00:00Z'))
    expect(relative('2026-11-02T21:45:00+02:00', NOW)).toBe('πριν από 2 λεπτά')
  })
})
