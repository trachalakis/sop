import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { defineComponent, h } from 'vue'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

import { api } from '../../lib/api.js'
import { useDashboard } from './useDashboard.js'
import { POLL_MS } from './dashboard.js'
import { payload } from './fixtures.js'

const deferred = () => {
  let resolve
  let reject
  const promise = new Promise((res, rej) => { resolve = res; reject = rej })
  return { promise, resolve, reject }
}

function host(props = payload()) {
  let state
  const Host = defineComponent({ setup() { state = useDashboard(props); return () => h('div') } })
  const w = mount(Host)
  return { w, state: () => state }
}

describe('useDashboard', () => {
  beforeEach(() => { vi.useFakeTimers(); api.get.mockReset() })
  afterEach(() => vi.useRealTimers())

  it('holds the props as the payload and does not fetch on mount', () => {
    const { state } = host()
    expect(state().data.value.kpis.sales.value).toBe(1262)
    expect(api.get).not.toHaveBeenCalled()
  })

  it('re-reads /admin/api/dashboard every poll with no client date, and applies the answer', async () => {
    api.get.mockResolvedValue(payload({ dateLine: 'Σάββατο 7 Νοεμβρίου · 20:51' }))
    const { state } = host()
    await vi.advanceTimersByTimeAsync(POLL_MS)
    expect(api.get).toHaveBeenCalledTimes(1)
    expect(api.get).toHaveBeenCalledWith('/admin/api/dashboard')
    expect(state().data.value.dateLine).toBe('Σάββατο 7 Νοεμβρίου · 20:51')
    await vi.advanceTimersByTimeAsync(POLL_MS)
    expect(api.get).toHaveBeenCalledTimes(2)
  })

  it('drops a stale poll: an older answer arriving late never overwrites a newer one', async () => {
    const slow = deferred()
    api.get.mockReturnValueOnce(slow.promise).mockResolvedValueOnce(payload({ dateLine: 'νεότερο' }))
    const { state } = host()
    await vi.advanceTimersByTimeAsync(POLL_MS) // first poll, still out
    await vi.advanceTimersByTimeAsync(POLL_MS) // second poll answers
    expect(state().data.value.dateLine).toBe('νεότερο')
    slow.resolve(payload({ dateLine: 'παλιό' }))
    await flushPromises()
    expect(state().data.value.dateLine).toBe('νεότερο')
  })

  it('raises a quiet stale notice on a failed poll, keeps the figures, and clears it on the next answer', async () => {
    api.get.mockRejectedValueOnce(new Error('offline')).mockResolvedValueOnce(payload())
    const { state } = host()
    expect(state().stale.value).toBe(false)
    await vi.advanceTimersByTimeAsync(POLL_MS)
    expect(state().stale.value).toBe(true)
    expect(state().data.value.kpis.sales.value).toBe(1262)
    await vi.advanceTimersByTimeAsync(POLL_MS)
    expect(state().stale.value).toBe(false)
  })

  it('stops polling when the page goes away', async () => {
    api.get.mockResolvedValue(payload())
    const { w } = host()
    w.unmount()
    await vi.advanceTimersByTimeAsync(POLL_MS * 3)
    expect(api.get).not.toHaveBeenCalled()
  })
})
