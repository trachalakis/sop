import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }
})
const loadOrder = vi.fn()
const reprint = vi.fn()
vi.mock('./useTakeoutPrint.js', async (importOriginal) => ({ ...(await importOriginal()), useTakeoutPrint: () => ({ loadOrder, reprint, printEntries: vi.fn() }) }))

import { api, ApiError } from '../../lib/api.js'
import EditOrder from './EditOrder.vue'
import { orderFixture } from './fixtures.js'

let mounted
const open = async (props = {}) => {
  mounted = mount(EditOrder, { props: { orderId: 12, ...props }, attachTo: document.body })
  await flushPromises()
  return mounted
}
const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const all = (w, id) => w.findAll(`[data-testid="${id}"]`)
const lines = (w) => all(w, 'edit-line')
const text = (w) => w.text().replace(/\s/g, ' ')

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); reprint.mockReset(); loadOrder.mockReset()
  loadOrder.mockResolvedValue(orderFixture())
  api.post.mockResolvedValue(null)
})
afterEach(() => { mounted?.unmount(); document.body.innerHTML = '' })

describe('EditOrder: loading', () => {
  it('reads the order through GraphQL order(id:) and lists its groups and lines with the running total', async () => {
    const w = await open()
    expect(loadOrder).toHaveBeenCalledWith(12)
    expect(tid(w, 'edit-title').text()).toBe('Παραγγελία #7')
    expect(all(w, 'edit-group')).toHaveLength(2)
    expect(all(w, 'edit-group')[0].text()).toContain('20:12')
    expect(all(w, 'edit-group')[0].text()).toContain('χωρίς κρεμμύδι')
    expect(lines(w)).toHaveLength(3)
    expect(lines(w)[0].find('[data-testid="line-name"]').text()).toBe('Γύρος χοιρινός')
    expect(lines(w)[0].text()).toContain('Πίτα')
    expect(lines(w)[0].text()).toContain('καλοψημένο')
    expect(lines(w)[0].find('[data-testid="line-qty"]').text()).toBe('2')
    expect(tid(w, 'edit-total').text().replace(/\s/g, ' ')).toMatch(/20,50\s?€/)
  })

  it('shows a retry when the order cannot be read, and a retry loads it', async () => {
    loadOrder.mockRejectedValueOnce(new Error('boom'))
    const w = await open()
    expect(tid(w, 'edit-load-error').exists()).toBe(true)
    await tid(w, 'edit-retry').trigger('click')
    await flushPromises()
    expect(lines(w)).toHaveLength(3)
  })

  it('has no way to add a new line to a placed order', async () => {
    const w = await open()
    expect(w.find('[data-testid*="add"]').exists()).toBe(false)
    expect(text(w)).not.toMatch(/Προσθήκη/)
  })

  it('saving is off until something changed', async () => {
    const w = await open()
    expect(tid(w, 'edit-save').attributes('disabled')).toBeDefined()
  })
})

describe('EditOrder: quantity (cancelling units)', () => {
  it('− asks for a reason, then POSTs one unit cancelled with the legacy body shape', async () => {
    const w = await open()
    await lines(w)[0].find('[data-testid="line-less"]').trigger('click')
    expect(tid(w, 'reason').exists()).toBe(true)
    expect(tid(w, 'reason-ok').attributes('disabled')).toBeDefined()
    await tid(w, 'reason-input').setValue('λάθος παραγγελία')
    await tid(w, 'reason-ok').trigger('click')
    expect(tid(w, 'reason').exists()).toBe(false)
    expect(lines(w)[0].find('[data-testid="line-qty"]').text()).toBe('1')
    expect(lines(w)[0].text()).toContain('λάθος παραγγελία')
    await tid(w, 'edit-save').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledTimes(1)
    expect(api.post).toHaveBeenCalledWith('/take-out/update?id=12', {
      order: { id: 12, orderEntryGroups: [{ id: 1, orderEntries: [{ id: 101, quantity: 1, discount: 0, discountReason: '', orderEntryCancellations: [{ cancellationReason: 'λάθος παραγγελία' }] }] }] },
    })
  })

  it('a reason chip fills the reason', async () => {
    const w = await open()
    await lines(w)[1].find('[data-testid="line-less"]').trigger('click')
    await all(w, 'reason-chip')[0].trigger('click')
    expect(tid(w, 'reason-input').element.value).not.toBe('')
    expect(tid(w, 'reason-ok').attributes('disabled')).toBeUndefined()
  })

  it('+ takes back a unit cancelled in this edit, and never goes past what was ordered', async () => {
    const w = await open()
    const first = () => lines(w)[0]
    expect(first().find('[data-testid="line-more"]').attributes('disabled')).toBeDefined()
    await first().find('[data-testid="line-less"]').trigger('click')
    await tid(w, 'reason-input').setValue('r')
    await tid(w, 'reason-ok').trigger('click')
    await first().find('[data-testid="line-more"]').trigger('click')
    expect(first().find('[data-testid="line-qty"]').text()).toBe('2')
    expect(tid(w, 'edit-save').attributes('disabled')).toBeDefined()
  })

  it('the closing × of the reason dialog changes nothing', async () => {
    const w = await open()
    await lines(w)[0].find('[data-testid="line-less"]').trigger('click')
    await tid(w, 'reason-close').trigger('click')
    expect(tid(w, 'reason').exists()).toBe(false)
    expect(lines(w)[0].find('[data-testid="line-qty"]').text()).toBe('2')
  })
})

describe('EditOrder: cancel a line', () => {
  it('cancels every unit of the line with one reason: quantity 0, a row per unit, the line struck through', async () => {
    const w = await open()
    await lines(w)[0].find('[data-testid="line-cancel"]').trigger('click')
    await tid(w, 'reason-input').setValue('έφυγε ο πελάτης')
    await tid(w, 'reason-ok').trigger('click')
    expect(lines(w)[0].classes()).toContain('to-eline--gone')
    expect(lines(w)[0].find('[data-testid="line-cancel"]').attributes('disabled')).toBeDefined()
    await tid(w, 'edit-save').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/take-out/update?id=12', {
      order: { id: 12, orderEntryGroups: [{ id: 1, orderEntries: [{ id: 101, quantity: 0, discount: 0, discountReason: '', orderEntryCancellations: [{ cancellationReason: 'έφυγε ο πελάτης' }, { cancellationReason: 'έφυγε ο πελάτης' }] }] }] },
    })
  })

  it('shows cancellations already stored on a line, and they are not sent again', async () => {
    const order = orderFixture()
    order.orderEntryGroups[0].orderEntries[1].orderEntryCancellations = [{ id: 4, createdAt: '2026-10-31 20:30:00', cancellationReason: 'δεν υπάρχει' }]
    order.orderEntryGroups[0].orderEntries[1].quantity = 0
    loadOrder.mockResolvedValue(order)
    const w = await open()
    expect(lines(w)[1].text()).toContain('δεν υπάρχει')
    expect(lines(w)[1].text()).toContain('20:30')
    await lines(w)[0].find('[data-testid="line-discount"]').trigger('click')
    await tid(w, 'discount-amount').setValue('1')
    await tid(w, 'discount-reason').setValue('x')
    await tid(w, 'discount-ok').trigger('click')
    await tid(w, 'edit-save').trigger('click')
    await flushPromises()
    const body = api.post.mock.calls[0][1]
    expect(body.order.orderEntryGroups[0].orderEntries.map((e) => e.id)).toEqual([101])
  })
})

describe('EditOrder: discount', () => {
  it('amount plus reason POSTs discount and discountReason, and the line and total show it', async () => {
    const w = await open()
    await lines(w)[0].find('[data-testid="line-discount"]').trigger('click')
    expect(tid(w, 'discount-ok').attributes('disabled')).toBeDefined()
    await tid(w, 'discount-amount').setValue('1.5')
    expect(tid(w, 'discount-ok').attributes('disabled')).toBeDefined() // no reason yet
    await tid(w, 'discount-reason').setValue('φίλος του μαγαζιού')
    await tid(w, 'discount-ok').trigger('click')
    expect(tid(w, 'discount').exists()).toBe(false)
    expect(lines(w)[0].text()).toContain('φίλος του μαγαζιού')
    expect(tid(w, 'edit-total').text().replace(/\s/g, ' ')).toMatch(/19,00\s?€/)
    await tid(w, 'edit-save').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/take-out/update?id=12', {
      order: { id: 12, orderEntryGroups: [{ id: 1, orderEntries: [{ id: 101, quantity: 2, discount: 1.5, discountReason: 'φίλος του μαγαζιού', orderEntryCancellations: [] }] }] },
    })
  })

  it('"on the house" gives the whole line away with the legacy reason key', async () => {
    const w = await open()
    await lines(w)[2].find('[data-testid="line-discount"]').trigger('click')
    await tid(w, 'discount-house').trigger('click')
    expect(tid(w, 'discount-amount').element.value).toBe('7.5')
    await tid(w, 'discount-ok').trigger('click')
    expect(lines(w)[2].text()).toContain('Κέρασμα από μαγαζί')
    await tid(w, 'edit-save').trigger('click')
    await flushPromises()
    const sent = api.post.mock.calls[0][1].order.orderEntryGroups[0].orderEntries[0]
    expect(sent).toEqual({ id: 103, quantity: 1, discount: 7.5, discountReason: 'ON_THE_HOUSE', orderEntryCancellations: [] })
  })

  it('refuses an amount above the line price', async () => {
    const w = await open()
    await lines(w)[1].find('[data-testid="line-discount"]').trigger('click')
    await tid(w, 'discount-amount').setValue('5')
    await tid(w, 'discount-reason').setValue('x')
    expect(tid(w, 'discount-ok').attributes('disabled')).toBeDefined()
  })

  it('a line with units cancelled in this edit cannot also be discounted (the server resets it)', async () => {
    const w = await open()
    await lines(w)[0].find('[data-testid="line-less"]').trigger('click')
    await tid(w, 'reason-input').setValue('r')
    await tid(w, 'reason-ok').trigger('click')
    expect(lines(w)[0].find('[data-testid="line-discount"]').attributes('disabled')).toBeDefined()
  })

  it('opens on the discount a line already has, and an amount of zero removes it', async () => {
    const order = orderFixture()
    Object.assign(order.orderEntryGroups[0].orderEntries[0], { discount: 2, discountReason: 'παλιά' })
    loadOrder.mockResolvedValue(order)
    const w = await open()
    await lines(w)[0].find('[data-testid="line-discount"]').trigger('click')
    expect(tid(w, 'discount-amount').element.value).toBe('2')
    expect(tid(w, 'discount-reason').element.value).toBe('παλιά')
    await tid(w, 'discount-amount').setValue('0')
    await tid(w, 'discount-ok').trigger('click')
    await tid(w, 'edit-save').trigger('click')
    await flushPromises()
    expect(api.post.mock.calls[0][1].order.orderEntryGroups[0].orderEntries[0]).toMatchObject({ id: 101, discount: 0, discountReason: '' })
  })
})

describe('EditOrder: save', () => {
  const change = async (w) => {
    await lines(w)[1].find('[data-testid="line-less"]').trigger('click')
    await tid(w, 'reason-input').setValue('r')
    await tid(w, 'reason-ok').trigger('click')
  }

  it('after a save the editor says saved, so the list can re-read and return', async () => {
    const w = await open()
    await change(w)
    await tid(w, 'edit-save').trigger('click')
    await flushPromises()
    expect(w.emitted('saved')).toHaveLength(1)
  })

  it('a refused save stays on the editor, shows the sentence, and keeps the edits', async () => {
    api.post.mockRejectedValue(new ApiError(500, 'error', 'Κάτι πήγε στραβά'))
    const w = await open()
    await change(w)
    await tid(w, 'edit-save').trigger('click')
    await flushPromises()
    expect(w.emitted('saved')).toBeUndefined()
    expect(tid(w, 'edit-save-error').text()).toBe('Κάτι πήγε στραβά')
    expect(lines(w)[1].classes()).toContain('to-eline--gone')
    expect(tid(w, 'edit-save').attributes('disabled')).toBeUndefined()
  })

  it('cannot be double-submitted while the POST is in flight', async () => {
    let release
    api.post.mockReturnValue(new Promise((r) => { release = r }))
    const w = await open()
    await change(w)
    await tid(w, 'edit-save').trigger('click')
    await tid(w, 'edit-save').trigger('click')
    expect(api.post).toHaveBeenCalledTimes(1)
    release(null)
    await flushPromises()
  })

  it('back leaves without posting anything', async () => {
    const w = await open()
    await change(w)
    await tid(w, 'back').trigger('click')
    expect(w.emitted('back')).toHaveLength(1)
    expect(api.post).not.toHaveBeenCalled()
  })
})

describe('EditOrder: reprint', () => {
  it('reprints for the customer and for the kitchen through useTakeoutPrint, and says it queued', async () => {
    reprint.mockResolvedValue({ queued: 1 })
    const w = await open()
    await tid(w, 'reprint-customer').trigger('click')
    await flushPromises()
    expect(reprint).toHaveBeenLastCalledWith(12, 'customer')
    expect(tid(w, 'reprint-status').text()).toMatch(/ουρά/)
    await tid(w, 'reprint-kitchen').trigger('click')
    await flushPromises()
    expect(reprint).toHaveBeenLastCalledWith(12, 'kitchen')
  })

  it('says so when nothing was queued, and when the print fails', async () => {
    reprint.mockResolvedValueOnce({ queued: 0 })
    const w = await open()
    await tid(w, 'reprint-kitchen').trigger('click')
    await flushPromises()
    expect(tid(w, 'reprint-status').text()).toMatch(/εκτυπωτή/)
    reprint.mockRejectedValueOnce(new Error('x'))
    await tid(w, 'reprint-kitchen').trigger('click')
    await flushPromises()
    expect(tid(w, 'reprint-status').text()).toMatch(/δεν/)
  })

  it('is held while there are unsaved edits, because a reprint prints what is saved', async () => {
    const w = await open()
    await lines(w)[1].find('[data-testid="line-less"]').trigger('click')
    await tid(w, 'reason-input').setValue('r')
    await tid(w, 'reason-ok').trigger('click')
    expect(tid(w, 'reprint-customer').attributes('disabled')).toBeDefined()
    expect(tid(w, 'reprint-kitchen').attributes('disabled')).toBeDefined()
  })
})
