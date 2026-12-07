import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { defineComponent, h } from 'vue'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

import { api } from '../../lib/api.js'
import { useShoppingLists } from './useShoppingLists.js'

const mk = (n, start = 1) => Array.from({ length: n }, (_, i) => ({
  id: start + i, date: '2026-12-01', dateLabel: 'Τρι 1 Δεκ', itemCount: 3, totalCost: 10, hasUnknown: false,
}))
const payload = (o = {}) => ({ rows: mk(50), total: 90, limit: 50, offset: 0, ...o })

function host(props = payload()) {
  let state
  mount(defineComponent({ setup() { state = useShoppingLists(props); return () => h('div') } }))
  return () => state
}

describe('useShoppingLists', () => {
  beforeEach(() => { api.get.mockReset(); window.history.replaceState(null, '', '/admin/shopping-lists') })

  it('holds the props and does not fetch on mount', () => {
    const s = host()
    expect(s().rows.value).toHaveLength(50)
    expect(s().hasMore.value).toBe(true)
    expect(api.get).not.toHaveBeenCalled()
  })

  it('appends the next page on show more, by offset', async () => {
    const s = host()
    api.get.mockResolvedValue(payload({ rows: mk(40, 51), offset: 50 }))
    await s().showMore()
    expect(api.get).toHaveBeenCalledWith('/admin/api/shopping-lists?offset=50')
    expect(s().rows.value).toHaveLength(90)
    expect(s().rows.value[50].id).toBe(51)
    expect(s().hasMore.value).toBe(false)
  })

  it('opens the detail by ?list= and a 404 clears it', async () => {
    const s = host()
    api.get.mockResolvedValueOnce({ id: 7, dateLabel: 'Τρι 1 Δεκ', notes: null, groups: [], total: 0, hasUnknown: false })
    await s().openList(7)
    expect(api.get).toHaveBeenCalledWith('/admin/api/shopping-lists/7')
    expect(s().detail.value.id).toBe(7)
    expect(window.location.search).toBe('?list=7')
    api.get.mockRejectedValueOnce({ status: 404, message: 'x' })
    await s().openList(8)
    await flushPromises()
    expect(s().detail.value).toBe(null)
    expect(s().listId.value).toBe(null)
    expect(window.location.search).toBe('')
  })

  it('fetches the detail on mount when ?list= is already set', async () => {
    window.history.replaceState(null, '', '/admin/shopping-lists?list=4')
    api.get.mockResolvedValue({ id: 4, dateLabel: 'Τρι 1 Δεκ', notes: null, groups: [], total: 0, hasUnknown: false })
    const s = host()
    await flushPromises()
    expect(api.get).toHaveBeenCalledWith('/admin/api/shopping-lists/4')
    expect(s().detail.value.id).toBe(4)
  })
})
