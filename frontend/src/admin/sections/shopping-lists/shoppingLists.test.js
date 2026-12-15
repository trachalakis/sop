import { describe, it, expect } from 'vitest'
import { money, costText, itemsText, itemCount, shiftDay, dayFullOf } from './shoppingLists.js'

describe('shopping-lists helpers', () => {
  it('formats money el-GR with a comma, "—" for null', () => {
    expect(money(12.5)).toBe('€12,50')
    expect(money(0)).toBe('€0,00')
    expect(money(null)).toBe('—')
    expect(money(undefined)).toBe('—')
  })

  it('prepends "≥" to a cost that excludes unknown lines', () => {
    expect(costText(10, false)).toBe('€10,00')
    expect(costText(10, true)).toBe('≥ €10,00')
  })

  it('pluralises the item count', () => {
    expect(itemsText(1)).toBe('1 είδος')
    expect(itemsText(4)).toBe('4 είδη')
  })

  it('counts a list\'s lines over all its supplier groups', () => {
    expect(itemCount({ groups: [{ items: [1, 2] }, { items: [3] }] })).toBe(3)
    expect(itemCount({ groups: [] })).toBe(0)
    expect(itemCount(null)).toBe(0)
  })

  it('moves a day key by whole calendar days, across months and years', () => {
    expect(shiftDay('2026-12-01', -1)).toBe('2026-11-30')
    expect(shiftDay('2026-12-31', 1)).toBe('2027-01-01')
    expect(shiftDay('2026-03-29', 1)).toBe('2026-03-30') // the clock-change day is still one day
  })

  it('names a day in Greek from its key alone', () => {
    expect(dayFullOf('2026-11-05')).toBe('Πέμπτη 5 Νοεμβρίου 2026')
    expect(dayFullOf('nope')).toBe('')
  })
})
