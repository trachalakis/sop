import { describe, it, expect } from 'vitest'
import { nextTableNumber, moveInList } from './tables.js'

describe('nextTableNumber', () => {
  it('is 1 with no tables', () => expect(nextTableNumber([])).toBe(1))
  it('uses the highest trailing number across names', () => {
    expect(nextTableNumber(['Τραπέζι 3', 'Μπαρ', 'Τ 12', 'Τραπέζι 12 ', '7a'])).toBe(13)
  })
})

describe('moveInList', () => {
  it('swaps neighbours and ignores out-of-range moves', () => {
    expect(moveInList(['a', 'b', 'c'], 0, 1)).toEqual(['b', 'a', 'c'])
    expect(moveInList(['a', 'b', 'c'], 2, 1)).toEqual(['a', 'b', 'c'])
    expect(moveInList(['a', 'b', 'c'], 0, -1)).toEqual(['a', 'b', 'c'])
  })
})
