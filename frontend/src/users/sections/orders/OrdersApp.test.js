import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

const printRound = vi.fn(async () => ({ queued: 1, failed: 0 }))
const reprintRound = vi.fn(async () => ({ queued: 1, failed: 0 }))
const printLineUnits = vi.fn(async () => ({ queued: 1, failed: 0 }))
const printBill = vi.fn(async () => ({ queued: 1, failed: 0 }))
vi.mock('./useOrdersPrint.js', async (importOriginal) => {
  const { ref } = await import('vue')
  const real = await importOriginal()
  return { ...real, useOrdersPrint: () => ({ printRound, reprintRound, printLineUnits, printBill, failures: ref([]), dismiss: vi.fn() }) }
})

import { api } from '../../lib/api.js'
import OrdersApp from './OrdersApp.vue'
import { boardFixture, orderFixture, menuFixture, line } from './fixtures.js'

let width
let mounted
function installMatchMedia() {
  window.matchMedia = vi.fn((query) => {
    const min = Number(/min-width:\s*(\d+)px/.exec(query)?.[1])
    return { get matches() { return width >= min }, media: query, addEventListener: () => {}, removeEventListener: () => {} }
  })
}
const open = (props = boardFixture()) => (mounted = mount(OrdersApp, { props, attachTo: document.body }))
const tid = (w, id) => w.find(`[data-testid="${id}"]`)

beforeEach(() => {
  window.history.replaceState(null, '', '/orders-app/')
  document.title = 'Παραγγελίες | Ταβέρνα Δοκιμή'
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset()
  api.get.mockImplementation((url) => Promise.resolve(url.endsWith('/data') ? boardFixture() : url.endsWith('/menu') ? menuFixture() : orderFixture()))
  printRound.mockClear(); reprintRound.mockClear(); printLineUnits.mockClear()
  window.sessionStorage.clear()
  width = 390
  installMatchMedia()
})
afterEach(() => { mounted?.unmount(); document.body.innerHTML = '' })

describe('OrdersApp: phone', () => {
  it('shows the board and exactly the server nav', () => {
    const w = open()
    expect(w.find('.ord-app').attributes('data-layout')).toBe('phone')
    expect(w.findAll('[data-testid="tile"]')).toHaveLength(5)
    expect(w.findAll('.ord-mini a').map((a) => a.text())).toEqual(['Take away', 'Αρχική', 'Κρατήσεις'])
    expect(tid(w, 'nav-home').attributes('href')).toBe('/users-app/')
  })

  it('a tile opens the table full screen; back returns to the board', async () => {
    const w = open()
    await w.findAll('[data-testid="tile"]')[2].trigger('click')
    await flushPromises()
    expect(tid(w, 'detail').exists()).toBe(true)
    expect(w.findAll('[data-testid="tile"]')).toHaveLength(0)
    await tid(w, 'back').trigger('click')
    expect(tid(w, 'detail').exists()).toBe(false)
  })

  it('Add items opens the menu (read afresh); back returns to the table', async () => {
    const w = open()
    await w.findAll('[data-testid="tile"]')[2].trigger('click')
    await flushPromises()
    await tid(w, 'add-items').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenCalledWith('/orders-app/api/menu')
    expect(tid(w, 'menu-view').exists()).toBe(true)
    expect(w.findAll('[data-testid="menu-item"]').length).toBeGreaterThan(0)
    await tid(w, 'menu-back').trigger('click')
    expect(tid(w, 'detail').exists()).toBe(true)
  })

  it('send a round: POST …/rounds, then the round\'s lines are queued (EXTRA after round 1)', async () => {
    const o = orderFixture({ nextRound: 4 })
    o.rounds = [...o.rounds, { id: 33, number: 3, sentAt: o.serverNow, by: 'Μαρία', note: '', lines: [line(90, 'Ψωμί & ντιπ')] }]
    api.post.mockResolvedValue({ ...o, roundId: 33, printLineIds: [90] })
    const w = open()
    await w.findAll('[data-testid="tile"]')[2].trigger('click')
    await flushPromises()
    await tid(w, 'add-items').trigger('click')
    await flushPromises()
    await w.findAll('[data-testid="item-tap"]')[0].trigger('click')
    await tid(w, 'to-review').trigger('click')
    await tid(w, 'send').trigger('click')
    await flushPromises()
    expect(api.post.mock.calls[0][0]).toBe('/orders-app/api/orders/7/rounds')
    expect(printRound).toHaveBeenCalledWith(33, [90], 'EXTRA')
    expect(tid(w, 'sent-title').text()).toBe('Ο γύρος 3 στάλθηκε')
  })

  it('round 1 prints with an empty label', async () => {
    const o = orderFixture({ nextRound: 2, rounds: [{ id: 50, number: 1, sentAt: '2026-12-08T21:15:00+02:00', by: null, note: '', lines: [line(90, 'Ψωμί & ντιπ')] }] })
    api.post.mockResolvedValue({ ...o, roundId: 50, printLineIds: [90] })
    api.get.mockImplementation((url) => Promise.resolve(url.endsWith('/data') ? boardFixture() : url.endsWith('/menu') ? menuFixture() : orderFixture({ rounds: [], nextRound: 1 })))
    const w = open()
    await w.findAll('[data-testid="tile"]')[2].trigger('click')
    await flushPromises()
    await tid(w, 'add-items').trigger('click')
    await flushPromises()
    await w.findAll('[data-testid="item-tap"]')[0].trigger('click')
    await tid(w, 'to-review').trigger('click')
    await tid(w, 'send').trigger('click')
    await flushPromises()
    expect(printRound).toHaveBeenCalledWith(50, [90], '')
  })

  it('Fire: POST …/fire with the line ids, prints printLineIds labelled FIRE, toasts the time from serverNow', async () => {
    const fired = orderFixture()
    fired.rounds[1].lines[3] = { ...fired.rounds[1].lines[3], held: false }
    api.post.mockResolvedValue({ ...fired, printLineIds: [8] })
    const w = open()
    await w.findAll('[data-testid="tile"]')[2].trigger('click')
    await flushPromises()
    await w.findAll('[data-testid="fire"]')[1].trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/orders-app/api/orders/7/fire', { lineIds: [8] })
    expect(printRound).toHaveBeenCalledWith(32, [8], 'FIRE')
    expect(tid(w, 'toast').text()).toBe('21:15 · 2× Παγωτό, δύο μπάλες στάλθηκαν στην κουζίνα')
  })

  it('a refused fire shows the server sentence and prints nothing', async () => {
    const { ApiError } = await import('../../lib/api.js')
    api.post.mockRejectedValue(new ApiError(422, 'validation', 'Η γραμμή δεν ανήκει στην παραγγελία'))
    const w = open()
    await w.findAll('[data-testid="tile"]')[2].trigger('click')
    await flushPromises()
    await tid(w, 'fire-all').trigger('click')
    await flushPromises()
    expect(tid(w, 'toast').text()).toBe('Η γραμμή δεν ανήκει στην παραγγελία')
    expect(printRound).not.toHaveBeenCalled()
  })

  it('each numbered round has a reprint button', async () => {
    const w = open()
    await w.findAll('[data-testid="tile"]')[2].trigger('click')
    await flushPromises()
    const buttons = w.findAll('[data-testid="reprint"]')
    expect(buttons.map((b) => b.attributes('aria-label'))).toEqual(['Επανεκτύπωση γύρου 1', 'Επανεκτύπωση γύρου 2'])
    await buttons[1].trigger('click')
    await flushPromises()
    expect(reprintRound).toHaveBeenCalledWith(32)
    expect(tid(w, 'toast').text()).toBe('Ο γύρος 2 μπήκε ξανά στην ουρά εκτύπωσης')
  })

  it('open a table and add items: creates, opens the order on the menu view', async () => {
    api.post.mockResolvedValue(orderFixture({ id: 40, table: { id: 1, name: '1' } }))
    const w = open()
    await tid(w, 'new').trigger('click')
    await w.findAll('[data-testid="free-table"]')[0].trigger('click')
    await tid(w, 'go').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/orders-app/api/orders', { tableId: 1, adults: 2, children: 0 })
    expect(tid(w, 'menu-view').exists()).toBe(true)
    expect(window.location.search).toBe('?order=40&view=menu')
  })

  it('just seat them: creates and returns to the board', async () => {
    api.post.mockResolvedValue(orderFixture({ id: 40 }))
    const w = open()
    await tid(w, 'new').trigger('click')
    await w.findAll('[data-testid="free-table"]')[0].trigger('click')
    await tid(w, 'seat').trigger('click')
    await flushPromises()
    expect(w.findAll('[data-testid="tile"]').length).toBeGreaterThan(0)
    expect(window.location.search).toBe('')
  })

  it('guest counters write through PUT …/guests and show the answer', async () => {
    api.put.mockResolvedValue(orderFixture({ adults: 5 }))
    const w = open()
    await w.findAll('[data-testid="tile"]')[2].trigger('click')
    await flushPromises()
    await w.find('[data-testid="counter-adults"] [data-testid="more"]').trigger('click')
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/orders-app/api/orders/7/guests', { adults: 5, children: 2 })
    expect(w.find('[data-testid="counter-adults"] [data-testid="value"]').text()).toBe('5')
  })
})

describe('OrdersApp: tablet', () => {
  beforeEach(() => { width = 1280 })

  it('side nav with the site name, the user and sign-out; the board; an empty panel', () => {
    const w = open()
    expect(w.find('.ord-app').attributes('data-layout')).toBe('wide')
    expect(tid(w, 'site-name').text()).toBe('Ταβέρνα Δοκιμή')
    expect(tid(w, 'user-name').text()).toBe('Μαρία Παπαδάκη')
    expect(tid(w, 'sign-out').attributes('href')).toBe('/logout')
    expect(w.findAll('.ord-side__link').map((a) => a.text())).toEqual(['Take away', 'Αρχική', 'Κρατήσεις'])
    expect(tid(w, 'aside-empty').exists()).toBe(true)
  })

  it('a tile opens the detail beside the board, and the tile is marked', async () => {
    const w = open()
    await w.findAll('[data-testid="tile"]')[2].trigger('click')
    await flushPromises()
    expect(w.find('.ord-aside [data-testid="detail"]').exists()).toBe(true)
    expect(w.findAll('[data-testid="tile"]')[2].classes()).toContain('ord-tile--selected')
  })

  it('+ opens Open-a-table as a centred dialog; back closes it', async () => {
    const w = open()
    await tid(w, 'new').trigger('click')
    expect(tid(w, 'open-dialog').attributes('role')).toBe('dialog')
    await tid(w, 'back').trigger('click')
    expect(tid(w, 'open-dialog').exists()).toBe(false)
  })
})

describe('OrdersApp: change a line, move the table', () => {
  const openTable = async (w) => {
    await w.findAll('[data-testid="tile"]')[2].trigger('click')
    await flushPromises()
  }
  const pencil = (w, i) => w.findAll('[data-testid="change-line"]')[i]

  it('phone: the pencil opens the change sheet for that line; close shuts it', async () => {
    const w = open()
    await openTable(w)
    await pencil(w, 1).trigger('click')
    expect(tid(w, 'change-item').exists()).toBe(true)
    expect(w.find('#ord-ci-title').text()).toBe('Σαλάτα')
    await tid(w, 'ci-close').trigger('click')
    expect(tid(w, 'change-item').exists()).toBe(false)
    expect(tid(w, 'detail').exists()).toBe(true)
  })

  it('a quantity increase PUTs, toasts, closes, and prints the extra units labelled EXTRA', async () => {
    const after = orderFixture()
    after.rounds[0].lines[1] = { ...after.rounds[0].lines[1], quantity: 2, total: 1500 }
    api.put.mockResolvedValue({ ...after, printLineId: 2, printQuantity: 1 })
    const w = open()
    await openTable(w)
    await pencil(w, 1).trigger('click')
    await tid(w, 'ci-more').trigger('click')
    await tid(w, 'ci-confirm').trigger('click')
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/orders-app/api/lines/2/quantity', { quantity: 2, expected: 1 })
    expect(printLineUnits).toHaveBeenCalledWith(2, 1, 'EXTRA')
    expect(tid(w, 'change-item').exists()).toBe(false)
    expect(tid(w, 'toast').text()).toBe('1× Σαλάτα προστέθηκαν')
  })

  it('a 409 changed closes the sheet with the server sentence', async () => {
    const { ApiError } = await import('../../lib/api.js')
    api.put.mockRejectedValue(new ApiError(409, 'changed', 'Η γραμμή άλλαξε στο μεταξύ'))
    const w = open()
    await openTable(w)
    await pencil(w, 1).trigger('click')
    await tid(w, 'ci-more').trigger('click')
    await tid(w, 'ci-confirm').trigger('click')
    await flushPromises()
    expect(tid(w, 'change-item').exists()).toBe(false)
    expect(tid(w, 'toast').text()).toBe('Η γραμμή άλλαξε στο μεταξύ')
  })

  it('the table name opens Move table; closing the order closes it', async () => {
    const w = open()
    await openTable(w)
    await tid(w, 'move-table').trigger('click')
    expect(tid(w, 'move-table-sheet').exists()).toBe(true)
    expect(tid(w, 'change-item').exists()).toBe(false)
    await w.vm.$nextTick()
    // Escape closes the sheet, not the table
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await w.vm.$nextTick()
    expect(tid(w, 'move-table-sheet').exists()).toBe(false)
    expect(tid(w, 'detail').exists()).toBe(true)
    await tid(w, 'move-table').trigger('click')
    await tid(w, 'back').trigger('click')
    await flushPromises()
    expect(tid(w, 'move-table-sheet').exists()).toBe(false)
  })

  it('only one sheet at a time', async () => {
    width = 1280
    const w = open()
    await openTable(w)
    await w.find('.ord-aside [data-testid="move-table"]').trigger('click')
    await w.findAll('.ord-aside [data-testid="change-line"]')[0].trigger('click')
    expect(tid(w, 'move-table-sheet').exists()).toBe(false)
    expect(tid(w, 'change-item').exists()).toBe(true)
  })

  it('tablet: both open from the right-hand panel as centred dialogs; a move POSTs and shows the done state', async () => {
    width = 1280
    api.post.mockResolvedValue(orderFixture({ table: { id: 1, name: '1' } }))
    const w = open()
    await openTable(w)
    await w.findAll('.ord-aside [data-testid="change-line"]')[0].trigger('click')
    expect(w.find('.ord-ci--wide[data-testid="change-item"]').exists()).toBe(true)
    await tid(w, 'ci-close').trigger('click')
    await w.find('.ord-aside [data-testid="move-table"]').trigger('click')
    expect(w.find('.ord-ci--wide[data-testid="move-table-sheet"]').exists()).toBe(true)
    await w.findAll('[data-testid="mt-table"]')[0].trigger('click')
    await tid(w, 'mt-go').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/orders-app/api/orders/7/move', { tableId: 1 })
    expect(tid(w, 'mt-done-title').text()).toBe('Μεταφέρθηκε στο τραπέζι 1')
    await tid(w, 'mt-done-button').trigger('click')
    expect(tid(w, 'move-table-sheet').exists()).toBe(false)
  })
})

describe('OrdersApp: payment, bill, closing', () => {
  const openTable = async (w) => {
    await w.findAll('[data-testid="tile"]')[2].trigger('click')
    await flushPromises()
  }

  it('phone: Take payment and Print bill open their screens full screen; back returns to the table', async () => {
    const w = open()
    await openTable(w)
    await tid(w, 'take-payment').trigger('click')
    expect(tid(w, 'payment-view').exists()).toBe(true)
    expect(tid(w, 'detail').exists()).toBe(false)
    await tid(w, 'pay-back').trigger('click')
    expect(tid(w, 'detail').exists()).toBe(true)
    await tid(w, 'print-bill').trigger('click')
    expect(tid(w, 'print-bill').exists()).toBe(true)
    await tid(w, 'bill-back').trigger('click')
    expect(tid(w, 'detail').exists()).toBe(true)
  })

  it('tablet: payment opens as a dialog over the board, with the idle hint in its panel', async () => {
    width = 1280
    const w = open()
    await openTable(w)
    await w.find('.ord-aside [data-testid="take-payment"]').trigger('click')
    expect(w.find('.ord-dialog--view [role="dialog"] [data-testid="payment-view"]').exists()).toBe(true)
    expect(tid(w, 'pay-idle').exists()).toBe(true)
    expect(w.findAll('[data-testid="tile"]').length).toBeGreaterThan(0)
  })

  it('closing a paid-up table from the table screen: one POST, back to the board, ONE toast', async () => {
    const settled = orderFixture({ paid: 8400, due: 0, heldCount: 0 })
    api.get.mockImplementation((url) => Promise.resolve(url.endsWith('/data') ? boardFixture() : settled))
    api.post.mockResolvedValue({ ...settled, status: 'closed', closed: true })
    const w = open()
    await openTable(w)
    await tid(w, 'close-table').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/orders-app/api/orders/7/close', undefined)
    expect(tid(w, 'detail').exists()).toBe(false)
    expect(api.post).toHaveBeenCalledTimes(1)
    expect(w.findAll('[data-testid="toast"]')).toHaveLength(1)
    expect(tid(w, 'toast').text()).toBe('Το τραπέζι 7 έκλεισε')
    expect(tid(w, 'toast').classes()).toContain('ord-toast--info') // ours — not the "closed elsewhere" one
  })

  it('a held refusal is said inline on the table screen, from the server\'s count', async () => {
    const settled = orderFixture({ paid: 8400, due: 0 })
    api.get.mockImplementation((url) => Promise.resolve(url.endsWith('/data') ? boardFixture() : settled))
    api.post.mockRejectedValue(Object.assign(new Error('Υπάρχουν γραμμές σε αναμονή'), { status: 409, code: 'held', fields: { held: 4 } }))
    const w = open()
    await openTable(w)
    await tid(w, 'close-table').trigger('click')
    await flushPromises()
    expect(tid(w, 'close-error').text()).toBe('Υπάρχουν 4 είδη σε αναμονή — στείλτε τα ή ακυρώστε τα πριν κλείσετε το τραπέζι.')
    expect(tid(w, 'detail').exists()).toBe(true)
  })

  it('a due refusal re-reads the order and says what is owed', async () => {
    const settled = orderFixture({ paid: 8400, due: 0 })
    api.get.mockImplementation((url) => Promise.resolve(url.endsWith('/data') ? boardFixture() : settled))
    api.post.mockRejectedValue(Object.assign(new Error('Το τραπέζι έχει υπόλοιπο'), { status: 409, code: 'due', fields: { due: 250 } }))
    const w = open()
    await openTable(w)
    const reads = api.get.mock.calls.length
    await tid(w, 'close-table').trigger('click')
    await flushPromises()
    expect(tid(w, 'close-error').text().replace(/ /g, ' ')).toBe('Μένουν 2,50 € να πληρωθούν — το τραπέζι δεν μπορεί να κλείσει ακόμα.')
    expect(api.get.mock.calls.slice(reads).some(([url]) => url === '/orders-app/api/orders/7')).toBe(true)
  })

  it('closed on another device: the poll\'s re-read says so → back to the board with a toast', async () => {
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] })
    try {
      const w = open()
      await openTable(w)
      await tid(w, 'take-payment').trigger('click')
      api.get.mockImplementation((url) => Promise.resolve(url.endsWith('/data') ? boardFixture() : orderFixture({ status: 'closed' })))
      vi.advanceTimersByTime(15000)
      await flushPromises()
      expect(tid(w, 'payment-view').exists()).toBe(false)
      expect(tid(w, 'detail').exists()).toBe(false)
      expect(tid(w, 'toast').text()).toBe('Το τραπέζι 7 έκλεισε')
      expect(tid(w, 'toast').classes()).toContain('ord-toast--error')
      expect(new URL(window.location.href).searchParams.get('order')).toBeNull()
    } finally {
      vi.useRealTimers()
    }
  })
})
