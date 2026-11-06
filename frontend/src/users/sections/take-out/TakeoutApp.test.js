import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }
})
const reprint = vi.fn()
const printEntries = vi.fn()
const loadOrder = vi.fn()
vi.mock('./useTakeoutPrint.js', async (importOriginal) => ({ ...(await importOriginal()), useTakeoutPrint: () => ({ reprint, printEntries, loadOrder }) }))

vi.mock('./menu.js', async (importOriginal) => ({ ...(await importOriginal()), fetchMenu: vi.fn() }))

import { api } from '../../lib/api.js'
import { fetchMenu } from './menu.js'
import TakeoutApp from './TakeoutApp.vue'
import { WIDE_QUERY } from './useBreakpoint.js'
import { payloadFixture, without, requestRow, menuFixture, orderFixture } from './fixtures.js'

let width
function installMatchMedia() {
  window.matchMedia = vi.fn((query) => {
    const min = Number(/min-width:\s*(\d+)px/.exec(query)?.[1])
    return { get matches() { return width >= min }, media: query, addEventListener: () => {}, removeEventListener: () => {} }
  })
}
let mounted
const open = (props = payloadFixture()) => (mounted = mount(TakeoutApp, { props, attachTo: document.body }))
const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const cards = (w) => w.findAll('[data-testid="order-card"]')
const text = (w) => w.text().replace(/\s/g, ' ')

beforeEach(() => {
  vi.useFakeTimers()
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); reprint.mockReset(); printEntries.mockReset(); loadOrder.mockReset(); loadOrder.mockResolvedValue(orderFixture()); fetchMenu.mockReset(); fetchMenu.mockResolvedValue(menuFixture())
  width = 390
  installMatchMedia()
})
afterEach(() => { mounted?.unmount(); vi.useRealTimers(); document.body.innerHTML = '' })

describe('TakeoutApp: phone', () => {
  it('shows the day, the summary, the orders and the bottom new-order bar', () => {
    const w = open()
    expect(w.find('.to-app').attributes('data-layout')).toBe('phone')
    expect(tid(w, 'clock').text()).toBe('Σάββατο 31 Οκτωβρίου · 20:50')
    expect(tid(w, 'summary').text()).toMatch(/^3 παραγγελίες προς παραλαβή · 25,70\s?€ · οι αριθμοί ξεκινούν ξανά από το 1 αύριο$/)
    expect(cards(w)).toHaveLength(3)
    expect(w.find('.to-rail').exists()).toBe(false)
    expect(w.find('.to-bar [data-testid="new-order"]').text()).toBe('Νέα παραγγελία take-away')
    expect(tid(w, 'home').attributes('href')).toBe('/users-app/')
  })

  it('says nothing is waiting when the list is empty', () => {
    const w = open(payloadFixture({ orders: [], summary: { owedTotal: 0, owedCount: 0 } }))
    expect(tid(w, 'summary').text()).toMatch(/^Τίποτα προς είσπραξη/)
    expect(tid(w, 'list-empty').exists()).toBe(true)
  })

  it('mark as paid: confirm dialog, POST /take-out/payment, the order leaves the list, the dialog closes', async () => {
    const w = open()
    await cards(w)[1].find('[data-testid="order-pay"]').trigger('click')
    expect(tid(w, 'confirm').exists()).toBe(true)
    expect(tid(w, 'confirm-number').text()).toBe('#8')
    api.post.mockResolvedValue(null)
    api.get.mockResolvedValue(without(payloadFixture(), 13))
    await tid(w, 'confirm-yes').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/take-out/payment', { orderId: 13 })
    expect(tid(w, 'confirm').exists()).toBe(false)
    expect(cards(w)).toHaveLength(2)
    expect(tid(w, 'toast').text()).toMatch(/Εισπράχθηκαν/)
  })

  it('"not yet" closes the dialog and posts nothing', async () => {
    const w = open()
    await cards(w)[0].find('[data-testid="order-pay"]').trigger('click')
    await tid(w, 'confirm-no').trigger('click')
    expect(tid(w, 'confirm').exists()).toBe(false)
    expect(api.post).not.toHaveBeenCalled()
  })

  it('⋯ then reprint customer calls reprint(orderId, "customer"), closes the sheet and toasts', async () => {
    reprint.mockResolvedValue({ queued: 1 })
    const w = open()
    await cards(w)[0].find('[data-testid="order-more"]').trigger('click')
    expect(tid(w, 'sheet-title').text()).toBe('Παραγγελία #7 · ελήφθη 20:12')
    await tid(w, 'act-reprint-customer').trigger('click')
    await flushPromises()
    expect(reprint).toHaveBeenCalledWith(12, 'customer')
    expect(tid(w, 'sheet').exists()).toBe(false)
    expect(tid(w, 'toast').text()).toBe('Το #7 εκτυπώθηκε ξανά')
  })

  it('reprint kitchen, and a clear error when nothing was queued or the print failed', async () => {
    const w = open()
    reprint.mockResolvedValueOnce({ queued: 1 })
    await cards(w)[0].find('[data-testid="order-more"]').trigger('click')
    await tid(w, 'act-reprint-kitchen').trigger('click')
    await flushPromises()
    expect(reprint).toHaveBeenLastCalledWith(12, 'kitchen')
    expect(tid(w, 'toast').text()).toBe('Το #7 στάλθηκε ξανά στην κουζίνα')

    reprint.mockResolvedValueOnce({ queued: 0 })
    await cards(w)[0].find('[data-testid="order-more"]').trigger('click')
    await tid(w, 'act-reprint-customer').trigger('click')
    await flushPromises()
    expect(tid(w, 'toast').text()).toMatch(/Δεν βρέθηκε εκτυπωτής/)

    reprint.mockRejectedValueOnce(new Error('x'))
    await cards(w)[0].find('[data-testid="order-more"]').trigger('click')
    await tid(w, 'act-reprint-customer').trigger('click')
    await flushPromises()
    expect(tid(w, 'toast').text()).toMatch(/δεν μπήκε στην ουρά/)
    expect(tid(w, 'toast').classes()).toContain('to-toast--error')
  })

  it('⋯ then cancel (two taps) POSTs the cancel and applies the payload; a fiscal warning toasts as a warning', async () => {
    const w = open()
    await cards(w)[0].find('[data-testid="order-more"]').trigger('click')
    api.post.mockResolvedValue({ ...without(payloadFixture(), 12), fiscalAlreadyIssued: true })
    await tid(w, 'act-cancel').trigger('click')
    expect(api.post).not.toHaveBeenCalled()
    await tid(w, 'act-cancel').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/take-out/api/orders/12/cancel', {})
    expect(cards(w)).toHaveLength(2)
    expect(tid(w, 'sheet').exists()).toBe(false)
    expect(tid(w, 'toast').classes()).toContain('to-toast--warn')
  })

  it('⋯ then edit opens the editor for that order; back returns to the list', async () => {
    const w = open()
    await cards(w)[2].find('[data-testid="order-more"]').trigger('click')
    await tid(w, 'act-edit').trigger('click')
    await flushPromises()
    expect(tid(w, 'view-edit').exists()).toBe(true)
    expect(loadOrder).toHaveBeenCalledWith(14)
    expect(cards(w)).toHaveLength(0)
    await tid(w, 'back').trigger('click')
    expect(tid(w, 'view-edit').exists()).toBe(false)
    expect(cards(w)).toHaveLength(3)
  })

  it('saving an edit re-reads the list from /take-out/api/data and returns to it', async () => {
    const w = open()
    await cards(w)[0].find('[data-testid="order-more"]').trigger('click')
    await tid(w, 'act-edit').trigger('click')
    await flushPromises()
    await w.find('[data-testid="line-less"]').trigger('click')
    await tid(w, 'reason-input').setValue('λάθος')
    await tid(w, 'reason-ok').trigger('click')
    api.post.mockResolvedValue(null)
    api.get.mockResolvedValue(without(payloadFixture(), 13))
    await tid(w, 'edit-save').trigger('click')
    await flushPromises()
    expect(api.post.mock.calls[0][0]).toBe('/take-out/update?id=12')
    expect(api.get).toHaveBeenCalledWith('/take-out/api/data')
    expect(tid(w, 'view-edit').exists()).toBe(false)
    expect(cards(w)).toHaveLength(2)
    expect(tid(w, 'toast').text()).toMatch(/ενημερώθηκε/)
  })

  it('an order that leaves the list while it is being edited takes the editor with it', async () => {
    const w = open()
    await cards(w)[1].find('[data-testid="order-more"]').trigger('click')
    await tid(w, 'act-edit').trigger('click')
    await flushPromises()
    api.get.mockResolvedValue(without(payloadFixture(), 13))
    await vi.advanceTimersByTimeAsync(20000)
    await flushPromises()
    expect(tid(w, 'view-edit').exists()).toBe(false)
  })

  it('the new-order button opens the new-order flow (its first step), and its back returns to the list', async () => {
    const w = open()
    await tid(w, 'new-order').trigger('click')
    await flushPromises()
    expect(tid(w, 'view-new').exists()).toBe(true)
    expect(tid(w, 'picker').exists()).toBe(true)
    expect(tid(w, 'cart-bar').exists()).toBe(true)
    expect(cards(w)).toHaveLength(0)
    await tid(w, 'back').trigger('click')
    expect(cards(w)).toHaveLength(3)
  })

  it('placing a new order re-reads the list, and the placed view goes back to it', async () => {
    printEntries.mockResolvedValue({ queued: 2 })
    api.post.mockResolvedValue({ ticketNumber: 10 })
    const next = payloadFixture()
    next.orders = [...next.orders, { ...next.orders[0], id: 15, number: 10, itemsText: 'Σουβλάκι καλαμάκι' }]
    api.get.mockResolvedValue(next)
    const w = open()
    await tid(w, 'new-order').trigger('click')
    await flushPromises()
    await w.findAll('[data-testid="menu-row"]').find((r) => r.text().includes('Σουβλάκι')).find('[data-testid="row-add"]').trigger('click')
    await tid(w, 'to-payment').trigger('click')
    await tid(w, 'place').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/take-out/create', expect.objectContaining({ markAsPaid: false }))
    expect(api.get).toHaveBeenCalledWith('/take-out/api/data')
    expect(tid(w, 'placed').exists()).toBe(true)
    await tid(w, 'placed-back').trigger('click')
    expect(cards(w)).toHaveLength(4)
  })

  it('a dialog for an order that leaves the payload (paid elsewhere) closes with it', async () => {
    const w = open()
    await cards(w)[0].find('[data-testid="order-more"]').trigger('click')
    api.get.mockResolvedValue(without(payloadFixture(), 12))
    await vi.advanceTimersByTimeAsync(15000)
    await flushPromises()
    expect(tid(w, 'sheet').exists()).toBe(false)
    expect(cards(w)).toHaveLength(2)
  })
})

describe('TakeoutApp: tablet', () => {
  it('has the left rail with the owed total and count, the header button and the grid', () => {
    width = 1100
    const w = open()
    expect(WIDE_QUERY).toBe('(min-width: 900px)')
    expect(w.find('.to-app').attributes('data-layout')).toBe('wide')
    expect(text(w.find('.to-rail'))).toMatch(/Προς είσπραξη/)
    expect(tid(w, 'rail-owed').text().replace(/\s/g, ' ')).toMatch(/25,70\s?€/)
    expect(tid(w, 'rail-count').text()).toBe('3 παραγγελίες')
    expect(w.find('.to-bar').exists()).toBe(false)
    expect(w.find('.to-top [data-testid="new-order"]').exists()).toBe(true)
    expect(cards(w)).toHaveLength(3)
  })
})

describe('TakeoutApp: online requests', () => {
  const withRequests = () => payloadFixture({ requests: [requestRow(5), requestRow(6, { customerName: 'Μαρία Κ.' })] })
  const accepted = { ticketNumber: 10, notes: 'χωρίς αλάτι', entries: [{ quantity: 2 }] }

  it('phone: a segment carries the waiting count (also 0); it opens the requests list in place of the orders', async () => {
    const w = open(withRequests())
    expect(tid(w, 'segment-requests-count').text()).toBe('2')
    expect(cards(w)).toHaveLength(3)
    expect(w.findAll('[data-testid="request-card"]')).toHaveLength(0)
    await tid(w, 'segment-requests').trigger('click')
    expect(w.findAll('[data-testid="request-card"]')).toHaveLength(2)
    expect(cards(w)).toHaveLength(0)
    await tid(w, 'segment-orders').trigger('click')
    expect(cards(w)).toHaveLength(3)
    mounted.unmount()
    const none = open()
    expect(tid(none, 'segment-requests-count').text()).toBe('0')
  })

  it('tablet: the panel with the count sits above the grid, the rail shows the count, and with none there is no panel', () => {
    width = 1100
    const w = open(withRequests())
    expect(tid(w, 'requests-count').text()).toBe('2')
    expect(w.findAll('[data-testid="request-card"]')).toHaveLength(2)
    expect(cards(w)).toHaveLength(3)
    expect(tid(w, 'rail-requests-count').text()).toBe('2')
    expect(w.find('[data-testid="segment-requests"]').exists()).toBe(false)
    mounted.unmount()
    const none = open()
    expect(none.find('[data-testid="requests-panel"]').exists()).toBe(false)
    expect(tid(none, 'rail-requests-count').text()).toBe('0')
  })

  it('accept: POSTs the chosen ETA, prints the returned entries as an UNPAID take-away ticket, re-reads, toasts', async () => {
    width = 1100
    const w = open(withRequests())
    api.post.mockResolvedValue(accepted)
    printEntries.mockResolvedValue({ queued: 2 })
    api.get.mockResolvedValue(payloadFixture({ requests: [requestRow(6, { customerName: 'Μαρία Κ.' })] }))
    await w.findAll('[data-testid="request-accept"]')[0].trigger('click')
    await w.findAll('[data-testid="eta-preset"]')[2].trigger('click')
    await tid(w, 'accept-confirm').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/take-out/requests/5/accept', { etaMinutes: 40 })
    expect(printEntries).toHaveBeenCalledWith(accepted.entries, { ticketNumber: 10, notes: 'χωρίς αλάτι', label: 'TAKE AWAY', markAsPaid: false })
    expect(api.get).toHaveBeenCalledWith('/take-out/api/data')
    expect(w.findAll('[data-testid="request-card"]')).toHaveLength(1)
    expect(tid(w, 'toast').text()).toBe('Το αίτημα έγινε δεκτό · #10 · σε 40 λεπτά')
  })

  it('accept: if nothing could be queued or printing fails, the order is still taken and the toast says to reprint', async () => {
    width = 1100
    const w = open(withRequests())
    api.post.mockResolvedValue(accepted)
    api.get.mockResolvedValue(payloadFixture())
    printEntries.mockRejectedValue(new Error('x'))
    await w.findAll('[data-testid="request-accept"]')[0].trigger('click')
    await tid(w, 'accept-confirm').trigger('click')
    await flushPromises()
    expect(tid(w, 'toast').classes()).toContain('to-toast--error')
    expect(tid(w, 'toast').text()).toMatch(/#10/)
    expect(tid(w, 'toast').text()).toMatch(/Εκτυπώστε/)
  })

  it('a refused accept prints nothing', async () => {
    width = 1100
    const w = open(withRequests())
    const { ApiError } = await import('../../lib/api.js')
    api.post.mockRejectedValue(new ApiError(409, 'error', 'Δεν εκκρεμεί'))
    api.get.mockResolvedValue(payloadFixture())
    await w.findAll('[data-testid="request-accept"]')[0].trigger('click')
    await tid(w, 'accept-confirm').trigger('click')
    await flushPromises()
    expect(printEntries).not.toHaveBeenCalled()
    expect(tid(w, 'toast').classes()).toContain('to-toast--error')
  })

  it('reject: POSTs /reject, drops the card, toasts', async () => {
    width = 1100
    const w = open(withRequests())
    api.post.mockResolvedValue(null)
    api.get.mockResolvedValue(payloadFixture({ requests: [requestRow(6)] }))
    const reject = w.findAll('[data-testid="request-reject"]')[0]
    await reject.trigger('click')
    await reject.trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/take-out/requests/5/reject')
    expect(w.findAll('[data-testid="request-card"]')).toHaveLength(1)
    expect(tid(w, 'toast').text()).toMatch(/απορρίφθηκε/)
  })

  it('the ~15 s poll brings a new request in and the count follows', async () => {
    width = 1100
    const w = open()
    expect(tid(w, 'rail-requests-count').text()).toBe('0')
    api.get.mockResolvedValue(payloadFixture({ requests: [requestRow(7)] }))
    await vi.advanceTimersByTimeAsync(15000)
    await flushPromises()
    expect(tid(w, 'rail-requests-count').text()).toBe('1')
    expect(w.findAll('[data-testid="request-card"]')).toHaveLength(1)
  })

  it('the new-order flow shows the menu and the order side by side', async () => {
    width = 1100
    const w = open()
    await w.find('.to-top [data-testid="new-order"]').trigger('click')
    await flushPromises()
    expect(tid(w, 'view-new').exists()).toBe(true)
    expect(tid(w, 'picker').exists()).toBe(true)
    expect(tid(w, 'cart').exists()).toBe(true)
    expect(tid(w, 'cart-bar').exists()).toBe(false)
  })
})
