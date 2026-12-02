import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { defineComponent, h } from 'vue'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

import { api } from '../../lib/api.js'
import { useOrders } from './useOrders.js'

const mk = (n, start = 1) => Array.from({ length: n }, (_, i) => ({ id: start + i, no: `#${start + i}`, status: 'paid' }))
const payload = (o = {}) => ({
  serverNow: '2026-10-31T21:30:00+02:00',
  period: { preset: 'today', from: '2026-10-31', to: '2026-10-31', singleDay: true, toToday: true, days: 1 },
  kinds: [{ key: 'all', count: 90 }], kpis: {}, rows: mk(40), total: 90, limit: 40, offset: 0, ...o,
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

  it('re-reads from offset 0 and replaces rows on a period change', async () => {
    const s = host()
    api.get.mockResolvedValue(payload({
      period: { preset: 'yesterday', from: '2026-10-30', to: '2026-10-30', singleDay: true }, rows: mk(3, 100), total: 3,
    }))
    await s().setPreset('yesterday')
    await flushPromises()
    expect(api.get).toHaveBeenCalledWith('/admin/api/orders?period=yesterday')
    expect(s().rows.value.map((r) => r.id)).toEqual([100, 101, 102])
    expect(window.location.search).toBe('?period=yesterday')
  })

  it('re-reads on a kind change', async () => {
    const s = host()
    api.get.mockResolvedValue(payload({ rows: mk(2), total: 2 }))
    await s().setKind('table')
    expect(api.get).toHaveBeenCalledWith('/admin/api/orders?kind=table')
    expect(window.location.search).toBe('?kind=table')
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

  it('sets the status line for a moved range and a reprint', async () => {
    const s = host()
    api.get.mockResolvedValue(payload())
    await s().setFrom('2026-11-05')
    expect(s().status.value).toMatch(/μετακινήθηκε/)
    s().notifyReprint()
    expect(s().status.value).toMatch(/ουρά εκτύπωσης/)
  })
})
