import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { defineComponent, h } from 'vue'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

import { api } from '../../lib/api.js'
import { useOrders } from './useOrders.js'

const mk = (n, start = 1) => Array.from({ length: n }, (_, i) => ({ id: start + i, no: `#${start + i}`, status: 'paid' }))
const payload = (o = {}) => ({
  serverNow: '2026-10-31T21:30:00+02:00',
  date: '2026-10-31', today: '2026-10-31', minDate: '2026-01-01',
  menu: null, menus: [{ id: null, name: null, count: 90 }], kpis: {}, rows: mk(40), total: 90, limit: 40, offset: 0, ...o,
})

function host(props = payload()) {
  let state
  mount(defineComponent({ setup() { state = useOrders(props); return () => h('div') } }))
  return () => state
}

describe('useOrders', () => {
  beforeEach(() => { api.get.mockReset(); window.history.replaceState(null, '', '/admin/orders') })

  it('holds the props and does not fetch on mount', () => {
    const s = host()
    expect(s().rows.value).toHaveLength(40)
    expect(s().hasMore.value).toBe(true)
    expect(api.get).not.toHaveBeenCalled()
  })

  it('re-reads from offset 0 and replaces rows on a day change', async () => {
    const s = host()
    api.get.mockResolvedValue(payload({ date: '2026-10-30', rows: mk(3, 100), total: 3 }))
    await s().setDay('2026-10-30')
    await flushPromises()
    expect(api.get).toHaveBeenCalledWith('/admin/api/orders?date=2026-10-30')
    expect(s().rows.value.map((r) => r.id)).toEqual([100, 101, 102])
    expect(window.location.search).toBe('?date=2026-10-30')
    expect(s().isToday.value).toBe(false)

    // The menu tab and "show more" stay on the day on screen.
    api.get.mockResolvedValue(payload({ date: '2026-10-30', menu: 10, rows: mk(3, 100), total: 9 }))
    await s().setMenu('10')
    expect(api.get).toHaveBeenLastCalledWith('/admin/api/orders?date=2026-10-30&menu=10')
    await s().showMore()
    expect(api.get).toHaveBeenLastCalledWith('/admin/api/orders?date=2026-10-30&menu=10&offset=3')

    // Back to today: asked with no date, and the URL drops it.
    api.get.mockResolvedValue(payload({ menu: 10 }))
    await s().setDay('2026-10-31')
    expect(api.get).toHaveBeenLastCalledWith('/admin/api/orders?menu=10')
    expect(window.location.search).toBe('?menu=10')
  })

  it('adopts the day the server answers, ignores a garbled or unchanged day, and drops a slow answer', async () => {
    const s = host()
    await s().setDay('garbage')
    await s().setDay('2026-10-31')
    expect(api.get).not.toHaveBeenCalled()

    api.get.mockResolvedValue(payload({ date: '2026-01-01', rows: [], total: 0 }))
    await s().setDay('2020-05-05') // before the first order: the server clamps
    expect(s().data.value.date).toBe('2026-01-01')
    expect(window.location.search).toBe('?date=2026-01-01')

    let slow
    api.get.mockReturnValueOnce(new Promise((r) => { slow = r }))
    const first = s().setDay('2026-10-01')
    api.get.mockResolvedValue(payload({ date: '2026-10-02', rows: mk(1, 7), total: 1 }))
    await s().setDay('2026-10-02')
    slow(payload({ date: '2026-10-01', rows: mk(2, 50), total: 2 }))
    await first
    expect(s().data.value.date).toBe('2026-10-02')
    expect(s().rows.value.map((r) => r.id)).toEqual([7])
  })

  it('re-reads on a menu-tab change', async () => {
    const s = host()
    api.get.mockResolvedValue(payload({ menu: 10, rows: mk(2), total: 2 }))
    await s().setMenu('10')
    expect(api.get).toHaveBeenCalledWith('/admin/api/orders?menu=10')
    expect(window.location.search).toBe('?menu=10')
    expect(s().menu.value).toBe('10')

    // A menu the server no longer offers as a tab comes back as "all", and the URL follows.
    api.get.mockResolvedValue(payload({ menu: null }))
    await s().setMenu('77')
    expect(api.get).toHaveBeenLastCalledWith('/admin/api/orders?menu=77')
    expect(s().menu.value).toBe('all')
    expect(window.location.search).toBe('')
  })

  it('appends the next page on show more, by offset', async () => {
    const s = host()
    api.get.mockResolvedValue(payload({ rows: mk(40, 41), offset: 40 }))
    await s().showMore()
    expect(api.get).toHaveBeenCalledWith('/admin/api/orders?offset=40')
    expect(s().rows.value).toHaveLength(80)
    expect(s().rows.value[40].id).toBe(41)
  })

  it('opens the drawer by ?order= and a 404 clears it', async () => {
    const s = host()
    api.get.mockResolvedValueOnce({ no: '#7', lines: [] })
    await s().openOrder(7)
    expect(api.get).toHaveBeenCalledWith('/admin/api/orders/7')
    expect(s().drawer.value.no).toBe('#7')
    expect(window.location.search).toBe('?order=7')
    api.get.mockRejectedValueOnce({ status: 404, message: 'x' })
    await s().openOrder(8)
    await flushPromises()
    expect(s().drawer.value).toBe(null)
    expect(s().orderId.value).toBe(null)
    expect(window.location.search).toBe('')
  })

  it('sets the status line for a reprint', () => {
    const s = host()
    s().notifyReprint()
    expect(s().status.value).toMatch(/ουρά εκτύπωσης/)
  })
})
