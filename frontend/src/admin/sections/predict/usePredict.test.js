import { describe, it, expect, vi, beforeEach } from 'vitest'
import { defineComponent, h } from 'vue'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

import { api } from '../../lib/api.js'
import { usePredict } from './usePredict.js'
import { payload, pastPayload } from './fixtures.js'

function harness(props) {
  let state
  mount(defineComponent({ setup() { state = usePredict(props); return () => h('div') } }))
  return state
}
const search = () => window.location.search

describe('usePredict', () => {
  beforeEach(() => {
    api.get.mockReset(); api.put.mockReset(); api.delete.mockReset()
    window.history.replaceState(null, '', '/admin/predict')
  })

  it('today is the empty key; another day is ?date=', async () => {
    const s = harness(payload())
    expect(search()).toBe('')
    api.get.mockResolvedValue(pastPayload())
    await s.go('2026-12-07')
    expect(api.get).toHaveBeenCalledWith('/admin/api/predict?date=2026-12-07')
    expect(search()).toBe('?date=2026-12-07')
    api.get.mockResolvedValue(payload())
    await s.go('2026-12-08')
    expect(search()).toBe('')
  })

  it('reads back a garbled date the server replaced with today', () => {
    window.history.replaceState(null, '', '/admin/predict?date=garbage')
    harness(payload())
    expect(search()).toBe('')
  })

  it('a slow read cannot land over a newer one', async () => {
    let first
    api.get.mockImplementationOnce(() => new Promise((r) => { first = r }))
    api.get.mockResolvedValueOnce(pastPayload())
    const s = harness(payload())
    const a = s.go('2026-12-15')
    await s.go('2026-12-07')
    first(payload({ date: '2026-12-15' }))
    await a
    expect(s.data.value.date).toBe('2026-12-07')
  })

  it('exclude PUTs with the on-screen date and applies the answer', async () => {
    const s = harness(pastPayload())
    const after = pastPayload({ excluded: [{ day: '2026-12-07', label: 'x', note: 'Γάμος' }] })
    api.put.mockResolvedValue(after)
    expect(await s.exclude('  Γάμος ')).toEqual({ ok: true })
    expect(api.put).toHaveBeenCalledWith('/admin/api/predict/excluded/2026-12-07?date=2026-12-07', { note: 'Γάμος' })
    expect(s.isExcluded.value).toBe(true)
    expect(s.excludedRow.value.note).toBe('Γάμος')
  })

  it('re-include DELETEs; a refusal comes back as a value, not a throw', async () => {
    const s = harness(pastPayload({ excluded: [{ day: '2026-12-07', label: 'x', note: null }] }))
    api.delete.mockRejectedValue(Object.assign(new Error('Η ημέρα δεν είναι εξαιρεμένη'), { status: 404 }))
    const r = await s.include()
    expect(r).toEqual({ ok: false, status: 404, message: 'Η ημέρα δεν είναι εξαιρεμένη' })
    expect(api.delete).toHaveBeenCalledWith('/admin/api/predict/excluded/2026-12-07?date=2026-12-07')
  })
})
