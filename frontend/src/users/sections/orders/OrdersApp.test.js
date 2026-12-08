import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api } from '../../lib/api.js'
import OrdersApp from './OrdersApp.vue'
import { boardFixture, orderFixture } from './fixtures.js'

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
  api.get.mockImplementation((url) => Promise.resolve(url.endsWith('/data') ? boardFixture() : orderFixture()))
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

  it('Add items opens the menu placeholder', async () => {
    const w = open()
    await w.findAll('[data-testid="tile"]')[2].trigger('click')
    await flushPromises()
    await tid(w, 'add-items').trigger('click')
    expect(tid(w, 'pending-view').attributes('data-view')).toBe('menu')
    await tid(w, 'pending-back').trigger('click')
    expect(tid(w, 'detail').exists()).toBe(true)
  })

  it('open a table and add items: creates, opens the order on the menu view', async () => {
    api.post.mockResolvedValue(orderFixture({ id: 40, table: { id: 1, name: '1' } }))
    const w = open()
    await tid(w, 'new').trigger('click')
    await w.findAll('[data-testid="free-table"]')[0].trigger('click')
    await tid(w, 'go').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/orders-app/api/orders', { tableId: 1, adults: 2, children: 0 })
    expect(tid(w, 'pending-view').attributes('data-view')).toBe('menu')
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
