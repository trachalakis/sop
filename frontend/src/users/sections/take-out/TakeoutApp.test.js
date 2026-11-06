import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }
})
const reprint = vi.fn()
vi.mock('./useTakeoutPrint.js', () => ({ useTakeoutPrint: () => ({ reprint, printEntries: vi.fn() }) }))

import { api } from '../../lib/api.js'
import TakeoutApp from './TakeoutApp.vue'
import { WIDE_QUERY } from './useBreakpoint.js'
import { payloadFixture, without } from './fixtures.js'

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
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); reprint.mockReset()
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

  it('⋯ then edit opens the edit seam for that order; back returns to the list', async () => {
    const w = open()
    await cards(w)[2].find('[data-testid="order-more"]').trigger('click')
    await tid(w, 'act-edit').trigger('click')
    expect(tid(w, 'view-edit').exists()).toBe(true)
    expect(cards(w)).toHaveLength(0)
    await tid(w, 'back').trigger('click')
    expect(cards(w)).toHaveLength(3)
  })

  it('the new-order button opens the new-order seam', async () => {
    const w = open()
    await tid(w, 'new-order').trigger('click')
    expect(tid(w, 'view-new').exists()).toBe(true)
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
