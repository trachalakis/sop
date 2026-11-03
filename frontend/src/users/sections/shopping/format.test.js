import { describe, it, expect } from 'vitest'
import { longDateOfKey, qty, parseQty, euros, eurosWhole } from './format.js'

const plain = (s) => s.replace(/[\s\u00a0\u202f]+/g, ' ')

describe('shopping format', () => {
  it('names a calendar date by its own key, in Greek, whatever locale or zone the browser has', () => {
    // jsdom/node default to en-GB: the formatter must pin el-GR itself.
    expect(longDateOfKey('2026-11-05')).toBe('Πέμπτη 5 Νοεμβρίου')
    expect(longDateOfKey('2026-12-31')).toBe('Πέμπτη 31 Δεκεμβρίου')
    expect(longDateOfKey('2027-01-01')).toBe('Παρασκευή 1 Ιανουαρίου')
  })

  it('writes money the Greek way', () => {
    expect(plain(euros(14.5))).toBe('14,50 €')
    expect(plain(eurosWhole(103.2))).toBe('103 €')
  })

  it('writes quantities with a decimal comma and no grouping', () => {
    expect(qty(6)).toBe('6')
    expect(qty(1.5)).toBe('1,5')
    expect(qty(0.25)).toBe('0,25')
    expect(qty(1200)).toBe('1200')
    expect(qty(2.0004)).toBe('2')
  })

  it('reads a typed quantity with a comma or a dot, and refuses everything else', () => {
    expect(parseQty('2')).toBe(2)
    expect(parseQty(' 1,5 ')).toBe(1.5)
    expect(parseQty('1.5')).toBe(1.5)
    expect(parseQty('0')).toBe(0)
    expect(parseQty('-1')).toBeNaN()
    expect(parseQty('abc')).toBeNaN()
    expect(parseQty('1,5kg')).toBeNaN()
    expect(parseQty('')).toBeNaN()
  })
})
