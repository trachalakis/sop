import { describe, it, expect } from 'vitest'
import * as C from './cart.js'
import { staffMenu } from './fixtures.js'
import { indexMenu } from '../../lib/orderLines.js'

const idx = indexMenu(staffMenu())
const it_ = (id) => idx.get(id).item

describe('cart.js', () => {
  it('plain taps merge per item; − takes one off and removes the line at 0', () => {
    let c = C.emptyCart()
    c = C.addPlain(c, it_(901))
    c = C.addPlain(c, it_(901))
    c = C.addPlain(c, it_(911))
    expect(c.lines.map((l) => [l.itemId, l.quantity, l.plain])).toEqual([[901, 2, true], [911, 1, true]])
    c = C.removePlain(c, it_(911))
    expect(c.lines.map((l) => l.itemId)).toEqual([901])
    expect(C.count(c)).toBe(2)
  })

  it('leaves its argument alone', () => {
    const c = C.emptyCart()
    C.addPlain(c, it_(901))
    expect(c.lines).toEqual([])
  })

  it('refuses an out-of-stock item and an item that needs the sheet as a plain tap', () => {
    const c = C.emptyCart()
    expect(C.addPlain(c, it_(905))).toBe(c)
    expect(C.addConfigured(c, { item: it_(905) })).toBe(c)
    expect(C.addPlain(c, it_(903))).toBe(c) // has option groups
    expect(C.addPlain(c, it_(904))).toBe(c) // sold by kg
    expect(C.opensSheet(it_(903))).toBe(true)
    expect(C.opensSheet(it_(904))).toBe(true)
    expect(C.opensSheet(it_(901))).toBe(false)
  })

  it('configured lines never merge, with each other or with a plain line', () => {
    let c = C.emptyCart()
    c = C.addConfigured(c, { item: it_(903), quantity: 1, choiceIds: [81] })
    c = C.addConfigured(c, { item: it_(903), quantity: 1, choiceIds: [81] })
    expect(c.lines).toHaveLength(2)
    expect(c.lines.every((l) => !l.plain)).toBe(true)
    expect(C.configuredLinesOf(c, it_(903))).toHaveLength(2)
    expect(C.plainLineOf(c, it_(903))).toBeNull()
  })

  it('updateLine patches; quantity 0 removes; removeLine and clear', () => {
    let c = C.addConfigured(C.emptyCart(), { item: it_(903), quantity: 2, note: ' χωρίς σάλτσα ', choiceIds: [81] })
    const key = c.lines[0].key
    expect(c.lines[0].note).toBe('χωρίς σάλτσα')
    c = C.updateLine(c, key, { choiceIds: [82, 'x9'], quantity: 3 })
    expect(c.lines[0]).toMatchObject({ quantity: 3, choiceIds: [82, 'x9'] })
    expect(C.updateLine(c, key, { quantity: 0 }).lines).toEqual([])
    expect(C.removeLine(c, key).lines).toEqual([])
    const withKey = { ...c, clientKey: 'k', note: 'x' }
    expect(C.clear(withKey)).toEqual(C.emptyCart())
  })

  it('total: Σ line totals, each rounded half up to 10 cents', () => {
    let c = C.emptyCart()
    c = C.addPlain(c, it_(911)) // 0.30
    c = C.addConfigured(c, { item: it_(903), quantity: 1, choiceIds: [81, 'x10'] }) // 5.00 + 0.75 = 5.75 → 5.80
    c = C.addConfigured(c, { item: it_(904), quantity: 1, weight: 333 }) // 15.00 × 0.333 = 4.995 → 5.00
    expect(c.lines.map((l) => C.lineTotalOf(l, idx))).toEqual([30, 580, 500])
    expect(C.total(c, staffMenu())).toBe(1110)
  })

  it('summary: one part per item, in first-added order, plain and configured counted together', () => {
    let c = C.emptyCart()
    c = C.addPlain(c, it_(901))
    c = C.addPlain(c, it_(901))
    c = C.addConfigured(c, { item: it_(903), choiceIds: [81] })
    c = C.addPlain(c, it_(911))
    c = C.addConfigured(c, { item: it_(903), choiceIds: [82] })
    expect(C.summary(c, idx)).toEqual({ count: 5, parts: ['2× Πιάτο ημέρας', '2× Μπέργκερ', 'Νερό 500 ml'] })
  })

  it('toBody: the server shape — never family or hold; weight only when there is one', () => {
    let c = { ...C.emptyCart(), clientKey: 'key-1', note: '  για μετά ' }
    c = C.addPlain(c, it_(901))
    c = C.addConfigured(c, { item: it_(904), weight: 350, note: 'ψητό' })
    const body = C.toBody(c)
    expect(body).toEqual({
      clientKey: 'key-1',
      note: 'για μετά',
      lines: [
        { itemId: 901, quantity: 1, note: '', choiceIds: [] },
        { itemId: 904, quantity: 1, note: 'ψητό', choiceIds: [], weight: 350 },
      ],
    })
    expect(JSON.stringify(body)).not.toMatch(/family|hold/)
    expect(C.toBody(c, 'άλλη', 'key-2')).toMatchObject({ clientKey: 'key-2', note: 'άλλη' })
  })

  it('a stored cart: shape check, and pruning to the menu drops the key of a cart left empty', () => {
    expect(C.isCartShape(C.emptyCart())).toBe(true)
    expect(C.isCartShape({ lines: 'x' })).toBe(false)
    const stored = { ...C.emptyCart(), clientKey: 'k', seq: 2, lines: [{ key: 'l1', itemId: 999, quantity: 1, note: '', weight: null, choiceIds: [], plain: true }, { key: 'l2', itemId: 901, quantity: 1, note: '', weight: null, choiceIds: [], plain: true }] }
    expect(C.pruneToMenu(stored, idx).lines.map((l) => l.itemId)).toEqual([901])
    const gone = C.pruneToMenu({ ...stored, lines: [stored.lines[0]] }, idx)
    expect(gone).toMatchObject({ lines: [], clientKey: null })
    expect(C.pruneToMenu({ ...stored, inDoubt: true, lines: [stored.lines[0]] }, idx).clientKey).toBe('k')
  })
})
