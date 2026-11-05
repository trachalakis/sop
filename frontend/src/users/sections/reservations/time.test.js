import { describe, it, expect } from 'vitest'
import { addDays, clampDuration, durText, hm, isoAt, minutesOf, tradingDateOf, RANGES, SERVICE_END } from './time.js'

describe('reservations time helpers', () => {
  it('measures a payload instant in minutes from 00:00 of the trading day\'s date, past midnight included', () => {
    expect(minutesOf('2026-11-05T19:30:00+02:00', '2026-11-05')).toBe(19 * 60 + 30)
    expect(minutesOf('2026-11-06T00:30:00+02:00', '2026-11-05')).toBe(24 * 60 + 30)
    expect(minutesOf('2026-11-04T23:00:00+02:00', '2026-11-05')).toBe(-60)
  })

  it('names an axis minute on a 24h clock that wraps at midnight', () => {
    expect(hm(19 * 60 + 5)).toBe('19:05')
    expect(hm(24 * 60)).toBe('00:00')
    expect(hm(25 * 60 + 30)).toBe('01:30')
  })

  it('builds the offset-less Athens wall-clock string the write API takes, rolling the date past midnight', () => {
    expect(isoAt('2026-11-05', 20 * 60)).toBe('2026-11-05T20:00')
    expect(isoAt('2026-11-05', 25 * 60)).toBe('2026-11-06T01:00')
    expect(isoAt('2026-12-31', 24 * 60 + 15)).toBe('2027-01-01T00:15')
  })

  it('does date arithmetic on calendar keys without a clock', () => {
    expect(addDays('2026-11-30', 1)).toBe('2026-12-01')
    expect(addDays('2026-03-01', -1)).toBe('2026-02-28')
  })

  it('puts a before-05:00 instant on the previous trading day', () => {
    expect(tradingDateOf('2026-11-06T01:10:00+02:00')).toBe('2026-11-05')
    expect(tradingDateOf('2026-11-06T05:00:00+02:00')).toBe('2026-11-06')
    expect(tradingDateOf('2026-11-05T19:05:00+02:00')).toBe('2026-11-05')
  })

  it('writes a stay in Greek', () => {
    expect(durText(120)).toBe('2ω')
    expect(durText(90)).toBe('1ω 30λ')
    expect(durText(45)).toBe('45λ')
  })

  it('mirrors the server clamp: 15-minute snap (half rounds up), 30 minute floor that beats the 02:00 cap', () => {
    const at19 = 19 * 60
    expect(clampDuration(37, at19)).toBe(30)
    expect(clampDuration(38, at19)).toBe(45)
    expect(clampDuration(5, at19)).toBe(30)
    expect(clampDuration(9999, at19)).toBe(SERVICE_END - at19)
    expect(clampDuration(9999, 25 * 60)).toBe(60)
    // starts at 01:45, after the last 15-minute step before 02:00: the floor wins
    expect(clampDuration(120, 25 * 60 + 45)).toBe(30)
  })

  it('extends the All-day axis past midnight to 02:00 while Dinner stays 18-24', () => {
    expect(RANGES.all).toEqual({ from: 12 * 60, to: 26 * 60 })
    expect(RANGES.dinner).toEqual({ from: 18 * 60, to: 24 * 60 })
    expect(RANGES.lunch).toEqual({ from: 12 * 60, to: 18 * 60 })
  })
})
