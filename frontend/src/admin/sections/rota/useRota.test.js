import { describe, it, expect, vi, beforeEach } from 'vitest'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

import { api } from '../../lib/api.js'
import { useRota } from './useRota.js'

const payload = (over = {}) => ({
  date: { key: '2026-11-09', label: 'Δευτέρα 9 Νοεμβρίου', today: true, hasPrev: true, hasNext: true, min: null, max: null },
  serverNow: '2026-11-09T21:40:00+02:00',
  window: { startMinute: 720, endMinute: 1500 },
  roles: [{ id: 2, label: 'Σερβιτόρος' }, { id: 3, label: 'Μπαρ' }],
  people: [
    { id: 7, name: 'Ελένη Μαρινάκη', initials: 'ΕΜ', roleIds: [2], rate: 10, isActive: true },
    { id: 8, name: 'Νίκος Λάμπρου', initials: 'ΝΛ', roleIds: [], rate: null, isActive: true },
  ],
  shifts: [
    { id: 1, userId: 7, roleId: 2, startAt: '2026-11-09T17:00:00+02:00', endAt: '2026-11-09T23:00:00+02:00' },
    { id: 2, userId: null, roleId: 3, startAt: '2026-11-09T18:00:00+02:00', endAt: '2026-11-10T00:00:00+02:00' },
  ],
  totals: { scheduledMinutes: 720, wage: 60, openCount: 1, doubledMinutes: 0 },
  ...over,
})

beforeEach(() => {
  vi.clearAllMocks()
  window.history.replaceState(null, '', '/admin/rota')
})

describe('useRota', () => {
  it('derives minute shifts, today and the weekday label from the payload alone', () => {
    const r = useRota(payload())
    expect(r.shifts.value.map((s) => [s.in, s.out])).toEqual([[1020, 1380], [1080, 1440]])
    expect(r.today.value).toBe('2026-11-09')
    expect(r.prevKey.value).toBe('2026-11-08')
    expect(r.weekdayGen.value).toBe('Δευτέρας')
  })

  it('switches the range tab to its window', () => {
    const r = useRota(payload())
    r.setRange('dinner')
    expect(r.view.value).toEqual({ startMinute: 1080, endMinute: 1500 })
    r.setRange('bogus')
    expect(r.range.value).toBe('dinner')
  })

  it('seeds a new shift from a click and prices an edit from the person\'s other shifts', () => {
    const r = useRota(payload())
    r.openNew(2, 1020)
    expect(r.draft.value).toEqual({ id: null, userId: null, roleId: 2, in: 1020, out: 1320 })
    r.setDraft({ userId: 7 })
    // 17:00-22:00 on top of her own 17:00-23:00: nothing extra to pay.
    expect(r.editor.value.cost).toEqual({ paidMinutes: 0, cost: 0, noRate: false })
    expect(r.editor.value.warnings).toEqual(['double_booked'])
  })

  it('marks no-role people as having no unusual-role warning, and no-rate people as no-rate', () => {
    const r = useRota(payload())
    r.openNew(3, 1020)
    r.setDraft({ userId: 8 })
    expect(r.editor.value.warnings).toEqual([])
    expect(r.editor.value.cost.noRate).toBe(true)
  })

  it('posts the draft as Athens wall time, applies the refreshed payload and closes the editor', async () => {
    const next = payload({ totals: { scheduledMinutes: 1, wage: 0, openCount: 0, doubledMinutes: 0 } })
    api.post.mockResolvedValue(next)
    const r = useRota(payload())
    r.openNew(2, 1380)
    r.setDraft({ userId: 7 })
    const result = await r.save()
    expect(api.post).toHaveBeenCalledWith('/admin/api/rota/shifts', {
      date: '2026-11-09', userId: 7, roleId: 2, startAt: '2026-11-09T23:00', endAt: '2026-11-10T01:00',
    })
    expect(result).toEqual({ ok: true })
    expect(r.draft.value).toBeNull()
    expect(r.data.value.totals.scheduledMinutes).toBe(1)
  })

  it('edits through PUT and deletes through DELETE', async () => {
    api.put.mockResolvedValue(payload())
    api.delete.mockResolvedValue(payload())
    const r = useRota(payload())
    r.openEdit(1)
    await r.save()
    expect(api.put.mock.calls[0][0]).toBe('/admin/api/rota/shifts/1')
    r.openEdit(1)
    await r.remove()
    expect(api.delete).toHaveBeenCalledWith('/admin/api/rota/shifts/1')
    expect(r.draft.value).toBeNull()
  })

  it('returns a 422 inline and keeps the editor open', async () => {
    api.put.mockRejectedValue(Object.assign(new Error('Λάθος'), { status: 422, fields: { endAt: 'Λάθος' } }))
    const r = useRota(payload())
    r.openEdit(1)
    const result = await r.save()
    expect(result).toMatchObject({ ok: false, status: 422, fields: { endAt: 'Λάθος' }, message: 'Λάθος' })
    expect(r.draft.value).not.toBeNull()
  })

  it('resizes only the end, snapped, and skips the call when nothing moves', async () => {
    api.put.mockResolvedValue(payload())
    const r = useRota(payload())
    await r.resize(1, 1403)
    expect(api.put).toHaveBeenCalledWith('/admin/api/rota/shifts/1', {
      date: '2026-11-09', userId: 7, roleId: 2, startAt: '2026-11-09T17:00', endAt: '2026-11-09T23:30',
    })
    api.put.mockClear()
    await r.resize(1, 1380)
    expect(api.put).not.toHaveBeenCalled()
  })

  it('copies last week onto the day on screen', async () => {
    api.post.mockResolvedValue(payload())
    const r = useRota(payload())
    expect(await r.copyLastWeek()).toEqual({ ok: true })
    expect(api.post).toHaveBeenCalledWith('/admin/api/rota/copy-week', { date: '2026-11-09' })
  })

  it('refuses to patch with an answer it cannot read', async () => {
    api.post.mockResolvedValue({})
    const r = useRota(payload())
    const result = await r.copyLastWeek()
    expect(result.ok).toBe(false)
    expect(r.data.value.shifts).toHaveLength(2)
  })
})
