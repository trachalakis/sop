import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { defineComponent, h } from 'vue'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import { useAttendance } from './useAttendance.js'
import { payload, pastPayload } from './fixtures.js'

const BASE = '/admin/api/attendance'

/** Mounts a trivial host so the composable runs inside a component (its onMounted poll and lifecycle fire). */
function host(p = payload()) {
  let m
  const Comp = defineComponent({
    props: { day: Object, serverNow: String, summary: Object, onShiftNow: Array, rows: Array, totals: Object, banner: Object },
    setup(props) { m = useAttendance(props); return () => h('div') },
  })
  const w = mount(Comp, { props: p })
  return { w, get m() { return m } }
}
const deferred = () => {
  let resolve
  const promise = new Promise((res) => { resolve = res })
  return { promise, resolve }
}

describe('useAttendance writes', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    api.get.mockReset(); api.put.mockReset(); api.delete.mockReset()
    window.history.replaceState(null, '', '/admin/attendance')
    useToast().message.value = ''
  })
  afterEach(() => { vi.useRealTimers() })

  it('editEntry carries the viewed day in the body and applies the refreshed answer', async () => {
    const { m } = host()
    const fresh = payload({ summary: { people: 1, shifts: 1, minutes: 60, pay: 8.5 } })
    api.put.mockResolvedValue({ ...fresh, result: 'edited' })
    const r = await m.editEntry(2, { checkIn: '2026-11-05T11:30:00', checkOut: '2026-11-05T15:40:00' })
    expect(api.put).toHaveBeenCalledWith(`${BASE}/entries/2`, { checkIn: '2026-11-05T11:30:00', checkOut: '2026-11-05T15:40:00', day: '2026-11-05' })
    expect(r).toEqual({ ok: true })
    expect(m.data.value.summary.people).toBe(1)
    // bookkeeping key is not part of the page's data
    expect(m.data.value.result).toBeUndefined()
  })

  it('deleteEntry carries the viewed day in the query and applies the answer', async () => {
    window.history.replaceState(null, '', '/admin/attendance?day=2026-11-04')
    const { m } = host(pastPayload())
    api.delete.mockResolvedValue({ ...pastPayload(), result: 'deleted' })
    const r = await m.deleteEntry(8)
    expect(api.delete).toHaveBeenCalledWith(`${BASE}/entries/8?day=2026-11-04`)
    expect(r.ok).toBe(true)
  })

  it('a write bumps seq so a poll already in flight can not put the old figures back', async () => {
    const { m } = host()
    const slow = deferred()
    api.get.mockReturnValueOnce(slow.promise)
    await vi.advanceTimersByTimeAsync(15_000) // the poll is out and has not answered
    expect(api.get).toHaveBeenCalledTimes(1)

    api.put.mockResolvedValue({ ...payload({ summary: { people: 9, shifts: 9, minutes: 9, pay: 9 } }), result: 'edited' })
    await m.editEntry(2, { checkIn: '2026-11-05T11:30:00', checkOut: '2026-11-05T15:40:00' })
    expect(m.data.value.summary.people).toBe(9)

    slow.resolve(payload()) // the stale poll answers last; it must be dropped
    await flushPromises()
    expect(m.data.value.summary.people).toBe(9)
  })

  it('a 404 closes the edit dialog, re-reads the viewed day, and reports the refusal', async () => {
    const { m } = host()
    m.openEdit(2)
    expect(m.editing.value).toBe(2)
    api.put.mockRejectedValueOnce(new ApiError(404, 'not_found', 'Η βάρδια δεν βρέθηκε'))
    api.get.mockResolvedValueOnce(payload())
    const r = await m.editEntry(2, { checkIn: '2026-11-05T11:30:00', checkOut: '2026-11-05T15:40:00' })
    await flushPromises()
    expect(r.ok).toBe(false)
    expect(r.status).toBe(404)
    expect(m.editing.value).toBeNull()
    expect(api.get).toHaveBeenCalledWith(BASE)
    expect(useToast().message.value).toBe('Η βάρδια δεν βρέθηκε')
  })

  it('hands a 409 or 422 back for inline display, toasting neither and changing nothing', async () => {
    const { m } = host()
    api.put.mockRejectedValueOnce(new ApiError(409, 'conflict', 'Η βάρδια συμπίπτει με άλλη καταχωρημένη βάρδια', { overlap: '7' }))
    const refused = await m.editEntry(2, { checkIn: '2026-11-05T11:30:00', checkOut: '2026-11-05T15:40:00' })
    expect(refused).toEqual({ ok: false, status: 409, fields: { overlap: '7' }, message: 'Η βάρδια συμπίπτει με άλλη καταχωρημένη βάρδια' })
    api.put.mockRejectedValueOnce(new ApiError(422, 'validation', 'Άκυρο', { checkOut: 'Πάνω από 16 ώρες' }))
    expect((await m.editEntry(2, {})).fields).toEqual({ checkOut: 'Πάνω από 16 ώρες' })
    expect(m.data.value.summary.people).toBe(4) // the live day is untouched
    expect(useToast().message.value).toBe('')
    expect(api.get).not.toHaveBeenCalled()
  })

  it('toasts any other failure', async () => {
    const { m } = host()
    api.delete.mockRejectedValueOnce(new ApiError(500, 'error', 'Κάτι πήγε στραβά'))
    expect((await m.deleteEntry(2)).ok).toBe(false)
    expect(useToast().message.value).toBe('Κάτι πήγε στραβά')
  })
})
