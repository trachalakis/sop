import { describe, it, expect } from 'vitest'
import { draftOf, grossOf, priceOf, totalOf, cancelUnits, restoreUnit, withDiscount, isChanged, isDirty, updateBody, ON_THE_HOUSE } from './edit.js'
import { orderFixture } from './fixtures.js'

const first = () => draftOf(orderFixture()).groups[0].entries[0] // 2 × Γύρος @ 5 + Πίτα @ 0.5 = 11
const second = () => draftOf(orderFixture()).groups[0].entries[1] // 1 × Cola @ 2

describe('edit.js: a draft of an order', () => {
  it('keeps the groups and lines as loaded, prices them, and starts clean', () => {
    const draft = draftOf(orderFixture())
    expect(draft.id).toBe(12)
    expect(draft.ticketNumber).toBe(7)
    expect(draft.groups.map((g) => g.entries.length)).toEqual([2, 1])
    expect(grossOf(first())).toBe(11)
    expect(priceOf(first())).toBe(11)
    expect(totalOf(draft)).toBe(11 + 2 + 7.5)
    expect(isDirty(draft)).toBe(false)
    expect(updateBody(draft)).toEqual({ order: { id: 12, orderEntryGroups: [] } })
  })

  it('a null discount reason loads as an empty one', () => {
    expect(first().discountReason).toBe('')
  })
})

describe('edit.js: cancelling units', () => {
  it('cancels one unit: quantity down by one, one cancellation row with the reason, the discount reset', () => {
    const e = cancelUnits(withDiscount(first(), 1, 'x'), 1, 'λάθος')
    expect(e.quantity).toBe(1)
    expect(e.added).toEqual(['λάθος'])
    expect(e.discount).toBe(0)
    expect(e.discountReason).toBe('')
    expect(priceOf(e)).toBe(5.5)
    expect(isChanged(e)).toBe(true)
  })

  it('cancelling the whole line takes one row per unit (a report counts a cancelled unit per row) and leaves quantity 0', () => {
    const e = cancelUnits(first(), 2, 'δεν έρχεται')
    expect(e.quantity).toBe(0)
    expect(e.added).toEqual(['δεν έρχεται', 'δεν έρχεται'])
    expect(priceOf(e)).toBe(0)
  })

  it('never cancels more units than remain', () => {
    const e = cancelUnits(second(), 5, 'r')
    expect(e.quantity).toBe(0)
    expect(e.added).toEqual(['r'])
  })

  it('restoring undoes this edit\'s last cancellation, and the original discount comes back with the last one', () => {
    const base = withDiscount(first(), 1.5, 'φίλος')
    const saved = { ...base, base: { ...base.base, discount: 1.5, discountReason: 'φίλος' } }
    const cut = cancelUnits(saved, 2, 'r')
    expect(cut.discount).toBe(0)
    const back = restoreUnit(restoreUnit(cut))
    expect(back.quantity).toBe(2)
    expect(back.added).toEqual([])
    expect(back.discount).toBe(1.5)
    expect(back.discountReason).toBe('φίλος')
    expect(restoreUnit(back)).toEqual(back)
  })

  it('cancellations saved earlier are not restorable and not re-sent', () => {
    const e = { ...first(), orderEntryCancellations: [{ id: 3, cancellationReason: 'old', createdAt: '2026-10-31 20:20:00' }] }
    expect(restoreUnit(e)).toEqual(e)
  })
})

describe('edit.js: discounts', () => {
  it('sets an amount and a reason, never more than the line is worth, never negative', () => {
    const e = withDiscount(first(), 3, 'τιμή')
    expect(e.discount).toBe(3)
    expect(e.discountReason).toBe('τιμή')
    expect(priceOf(e)).toBe(8)
    expect(withDiscount(first(), 50, 'x').discount).toBe(11)
    expect(withDiscount(first(), -2, 'x').discount).toBe(0)
  })

  it('an amount of zero clears the reason too', () => {
    const e = withDiscount(withDiscount(first(), 3, 'τιμή'), 0, 'τιμή')
    expect(e.discount).toBe(0)
    expect(e.discountReason).toBe('')
  })

  it('on the house is the full line price with the legacy reason key', () => {
    const e = withDiscount(first(), grossOf(first()), ON_THE_HOUSE)
    expect(e.discountReason).toBe('ON_THE_HOUSE')
    expect(priceOf(e)).toBe(0)
  })
})

describe('edit.js: the update body', () => {
  it('names only the lines that changed, with exactly the shape UpdateOrder reads', () => {
    let draft = draftOf(orderFixture())
    const g = draft.groups[0]
    g.entries[0] = withDiscount(g.entries[0], 2, 'φίλος')
    g.entries[1] = cancelUnits(g.entries[1], 1, 'λάθος')
    expect(isDirty(draft)).toBe(true)
    expect(updateBody(draft)).toEqual({
      order: {
        id: 12,
        orderEntryGroups: [
          {
            id: 1,
            orderEntries: [
              { id: 101, quantity: 2, discount: 2, discountReason: 'φίλος', orderEntryCancellations: [] },
              { id: 102, quantity: 0, discount: 0, discountReason: '', orderEntryCancellations: [{ cancellationReason: 'λάθος' }] },
            ],
          },
        ],
      },
    })
  })

  it('leaves a group out when none of its lines changed', () => {
    const draft = draftOf(orderFixture())
    draft.groups[1].entries[0] = cancelUnits(draft.groups[1].entries[0], 1, 'r')
    expect(updateBody(draft).order.orderEntryGroups.map((g) => g.id)).toEqual([2])
  })
})
