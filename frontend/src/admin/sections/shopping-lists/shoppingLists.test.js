import { describe, it, expect } from 'vitest'
import { money, costText, moreLabel, shownNote, itemsText } from './shoppingLists.js'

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

  it('counts the next page for "show more"', () => {
    expect(moreLabel(90, 50)).toContain('40')
    expect(moreLabel(55, 50)).toContain('5')
  })

  it('tells how many of how many are shown', () => {
    expect(shownNote(50, 90)).toContain('90')
    expect(shownNote(3, 3)).toContain('3')
  })

  it('pluralises the item count', () => {
    expect(itemsText(1)).toContain('1')
    expect(itemsText(4)).toContain('4')
  })
})
