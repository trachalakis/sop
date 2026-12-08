import { describe, it, expect } from 'vitest'
import { parseEuros, shares, tenderPresets } from './money.js'

describe('money.parseEuros', () => {
  it('accepts comma and dot, returns integer cents', () => {
    expect(parseEuros('12')).toBe(1200)
    expect(parseEuros('12,5')).toBe(1250)
    expect(parseEuros('12.50')).toBe(1250)
    expect(parseEuros('2,50')).toBe(250)
    expect(parseEuros(' 0,10 ')).toBe(10)
    expect(parseEuros('0.07')).toBe(7)
    expect(Number.isInteger(parseEuros('19.99'))).toBe(true)
  })

  it('rejects negatives, more than two decimals and garbage', () => {
    for (const bad of ['', '-1', '-0,50', '2,555', 'abc', '2,', ',5', '1e3', '1 000', null, undefined]) expect(parseEuros(bad)).toBeNull()
  })
})

describe('money.shares (mirrors OrderMoney::shares)', () => {
  it('floors each share; the last takes the remainder', () => {
    expect(shares(10000, 3)).toEqual([3333, 3333, 3334])
    expect(shares(5400, 2)).toEqual([2700, 2700])
    expect(shares(101, 8)).toEqual([12, 12, 12, 12, 12, 12, 12, 17])
  })

  it('always adds up to the base', () => {
    for (const [base, n] of [[1, 2], [999, 7], [123457, 8], [0, 4]]) {
      const s = shares(base, n)
      expect(s).toHaveLength(n)
      expect(s.reduce((a, b) => a + b, 0)).toBe(base)
    }
  })
})

describe('money.tenderPresets', () => {
  it('exact, then the next 5 / 10 / 20 / 50 euros', () => {
    expect(tenderPresets(2340)).toEqual([
      { label: 'exact', cents: 2340 },
      { label: null, cents: 2500 },
      { label: null, cents: 3000 },
      { label: null, cents: 4000 },
    ])
  })

  it('de-duplicates and keeps the first four', () => {
    // 5 → exact 500, then 500 (dup), 1000, 2000, 5000
    expect(tenderPresets(500)).toEqual([
      { label: 'exact', cents: 500 },
      { label: null, cents: 1000 },
      { label: null, cents: 2000 },
      { label: null, cents: 5000 },
    ])
    // 50 € exactly: the 5 / 10 / 50 roundings are 50 € again; only the 20 € one (60 €) is new
    expect(tenderPresets(5000)).toEqual([{ label: 'exact', cents: 5000 }, { label: null, cents: 6000 }])
    // 41 €: 45, 50, 60 (the 50 € rounding is a duplicate of 50)
    expect(tenderPresets(4100).map((p) => p.cents)).toEqual([4100, 4500, 5000, 6000])
  })
})
