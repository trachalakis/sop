import { describe, it, expect, vi, beforeEach } from 'vitest'
import { nextTick } from 'vue'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import { useTimesheets } from './useTimesheets.js'
import { leaverOctober, payload } from './fixtures.js'

const params = () => Object.fromEntries(new URLSearchParams(window.location.search))
const lastGet = () => api.get.mock.calls[api.get.mock.calls.length - 1][0]
const settle = async () => { await nextTick(); await Promise.resolve(); await Promise.resolve(); await nextTick() }
function deferred() {
  let resolve, reject
  const promise = new Promise((res, rej) => { resolve = res; reject = rej })
  return { promise, resolve, reject }
}

describe('useTimesheets', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    api.get.mockReset()
    api.post.mockReset()
    api.put.mockReset()
    api.delete.mockReset()
    window.history.replaceState(null, '', '/admin/timesheets')
    useToast().message.value = ''
  })

  it('opens on the payload the page carried without fetching, and keeps a clean url on the current month', async () => {
    const m = useTimesheets(payload())
    await nextTick()
    expect(api.get).not.toHaveBeenCalled()
    expect(m.data.value.person.name).toBe('Μαρία Παπαδάκη')
    expect(m.onlyFlagged.value).toBe(false)
    expect(m.dialog.value).toBeNull()
    // the person the page opened on is what the url says; the current month needs no key
    expect(params()).toEqual({ person: '7' })
  })

  it('picking a person sets ?person= and fetches that person for the month on screen', async () => {
    const m = useTimesheets(payload())
    api.get.mockResolvedValue(payload({ person: { id: 9, name: 'Νίκος Τζανάκης', role: 'Μπαρ', rateNow: 7, since: '2023-06' } }))
    m.pick(9)
    await settle()
    expect(params().person).toBe('9')
    expect(lastGet()).toBe('/admin/api/timesheets?person=9')
    expect(m.data.value.person.id).toBe(9)
  })

  it('moving the month sets ?month=, asks for it, and a past month renders for a person who has left', async () => {
    const m = useTimesheets(payload())
    api.get.mockResolvedValue(leaverOctober())
    m.goToMonth('2026-10')
    await settle()
    expect(lastGet()).toBe('/admin/api/timesheets?person=7&month=2026-10')
    // the answer says who and which month it is for, and the url follows it
    expect(m.data.value.month.current).toBe(false)
    expect(params()).toEqual({ person: '9', month: '2026-10' })
    expect(m.canPrev.value).toBe(true)
    expect(m.canNext.value).toBe(true)
  })

  it('cannot step before the earliest month or after the current one', () => {
    const m = useTimesheets(payload({ month: { key: '2024-05', label: 'Μάιος 2024', current: false, range: ['2024-05', '2026-11'] } }))
    expect(m.canPrev.value).toBe(false)
    expect(m.canNext.value).toBe(true)
    const n = useTimesheets(payload())
    expect(n.canNext.value).toBe(false)
    expect(n.prevMonth.value).toBe('2026-10')
  })

  it('reads a person and a month from the url, and does not trust either', async () => {
    window.history.replaceState(null, '', '/admin/timesheets?person=abc&month=not-a-month')
    const m = useTimesheets(payload())
    await nextTick()
    // the payload is what is on screen; garbage is dropped from the question and replaced by what the server answered
    expect(params()).toEqual({ person: '7' })
    expect(m.personId.value).toBe(7)
  })

  it('a slow answer cannot land over a newer one', async () => {
    const m = useTimesheets(payload())
    const slow = deferred()
    const fast = deferred()
    api.get.mockReturnValueOnce(slow.promise).mockReturnValueOnce(fast.promise)
    m.pick(4)
    await settle()
    m.pick(9)
    await settle()
    fast.resolve(payload({ person: { id: 9, name: 'Νίκος Τζανάκης', role: 'Μπαρ', rateNow: 7, since: null } }))
    await settle()
    slow.resolve(payload({ person: { id: 4, name: 'Ελένη Μαρινάκη', role: 'Κουζίνα', rateNow: 8.5, since: null } }))
    await settle()
    expect(m.data.value.person.id).toBe(9)
    expect(params().person).toBe('9')
  })

  it('a failed read toasts, keeps the old figures, and offers a retry that asks again', async () => {
    const m = useTimesheets(payload())
    api.get.mockRejectedValueOnce(new ApiError(0, 'network', 'Δεν ήταν δυνατή η επικοινωνία με τον διακομιστή'))
    m.pick(4)
    await settle()
    expect(m.data.value.person.id).toBe(7)
    expect(m.failed.value).toBe(true)
    expect(useToast().message.value).toBe('Δεν ήταν δυνατή η επικοινωνία με τον διακομιστή')
    api.get.mockResolvedValueOnce(payload({ person: { id: 4, name: 'Ελένη Μαρινάκη', role: 'Κουζίνα', rateNow: 8.5, since: null } }))
    await m.reload()
    expect(m.data.value.person.id).toBe(4)
    expect(m.failed.value).toBe(false)
  })

  it('changing the person puts the only-flagged filter back to everything', async () => {
    const m = useTimesheets(payload())
    m.onlyFlagged.value = true
    api.get.mockResolvedValue(payload())
    m.pick(4)
    await settle()
    expect(m.onlyFlagged.value).toBe(false)
  })

  describe('the dialog the affordances open (Task 5 draws it)', () => {
    it('opens for an entry, for a day, and closes', () => {
      const m = useTimesheets(payload())
      m.openEdit(14)
      expect(m.dialog.value).toEqual({ mode: 'edit', scanId: 14 })
      m.openAdd('2026-11-01')
      expect(m.dialog.value).toEqual({ mode: 'add', date: '2026-11-01' })
      m.closeDialog()
      expect(m.dialog.value).toBeNull()
    })
  })

  describe('writes', () => {
    const answer = (over = {}) => ({ ...payload(), result: 'saved', entryId: 77, ...over })
    const body = { checkIn: '2026-11-01T17:00:00+02:00', checkOut: '2026-11-01T23:00:00+02:00' }

    it('adds an entry for the person on screen and applies the refreshed month wholesale', async () => {
      const m = useTimesheets(payload())
      const fresh = payload({ kpis: { daysWorked: 4, minutes: 2110, pay: 228.58, needsLook: 2 } })
      api.post.mockResolvedValue({ ...fresh, result: 'created', entryId: 77 })
      const r = await m.addEntry(body)
      expect(api.post).toHaveBeenCalledWith('/admin/api/timesheets/7/entries', body)
      expect(r).toEqual({ ok: true, entryId: 77 })
      expect(m.data.value.kpis.daysWorked).toBe(4)
      // the bookkeeping keys are not part of the page's data
      expect(m.data.value.entryId).toBeUndefined()
      expect(m.data.value.result).toBeUndefined()
      expect(api.get).not.toHaveBeenCalled()
    })

    it('edits and deletes by scan id', async () => {
      const m = useTimesheets(payload())
      api.put.mockResolvedValue(answer())
      expect(await m.editEntry(14, body)).toEqual({ ok: true, entryId: 77 })
      expect(api.put).toHaveBeenCalledWith('/admin/api/timesheets/entries/14', body)

      api.delete.mockResolvedValue(answer({ entryId: undefined, result: 'deleted' }))
      expect((await m.deleteEntry(14)).ok).toBe(true)
      expect(api.delete).toHaveBeenCalledWith('/admin/api/timesheets/entries/14')
    })

    it('an add that lands in another month moves the page to that month, without a second read', async () => {
      const m = useTimesheets(payload())
      api.post.mockResolvedValue({ ...leaverOctober(), person: payload().person, result: 'created', entryId: 5 })
      await m.addEntry({ checkIn: '2026-10-30T17:00:00+03:00', checkOut: null })
      await settle()
      expect(params().month).toBe('2026-10')
      expect(api.get).not.toHaveBeenCalled()
    })

    it('hands a 409 or a 422 back to the caller and changes nothing, toasting neither', async () => {
      const m = useTimesheets(payload())
      api.post.mockRejectedValueOnce(new ApiError(409, 'conflict', 'Η βάρδια συμπίπτει με άλλη καταχωρημένη βάρδια (02/11 17:00-23:00)', { overlap: '11' }))
      const refused = await m.addEntry(body)
      expect(refused.ok).toBe(false)
      expect(refused.status).toBe(409)
      // the 409 carries the clashing entry's id in `fields` (data, not text): the message is the server's sentence, never «11»
      expect(refused.message).toBe('Η βάρδια συμπίπτει με άλλη καταχωρημένη βάρδια (02/11 17:00-23:00)')
      expect(refused.fields).toEqual({ overlap: '11' })
      api.put.mockRejectedValueOnce(new ApiError(422, 'validation', 'Άκυρο', { checkOut: 'Πάνω από 16 ώρες' }))
      expect((await m.editEntry(14, body)).fields).toEqual({ checkOut: 'Πάνω από 16 ώρες' })
      expect(m.data.value.kpis.daysWorked).toBe(3)
      expect(useToast().message.value).toBe('')
    })

    it('a 404 says so, toasts it, and re-reads the month because the entry is gone', async () => {
      const m = useTimesheets(payload())
      api.delete.mockRejectedValueOnce(new ApiError(404, 'not_found', 'Η εγγραφή δεν υπάρχει'))
      api.get.mockResolvedValueOnce(payload())
      const r = await m.deleteEntry(14)
      await settle()
      expect(r.ok).toBe(false)
      expect(useToast().message.value).toBe('Η εγγραφή δεν υπάρχει')
      expect(api.get).toHaveBeenCalledTimes(1)
    })

    it('a network failure toasts, and a write supersedes a read still in flight', async () => {
      const m = useTimesheets(payload())
      api.post.mockRejectedValueOnce(new ApiError(0, 'network', 'Δεν ήταν δυνατή η επικοινωνία με τον διακομιστή'))
      expect((await m.addEntry(body)).ok).toBe(false)
      expect(useToast().message.value).toBe('Δεν ήταν δυνατή η επικοινωνία με τον διακομιστή')

      const slow = deferred()
      api.get.mockReturnValueOnce(slow.promise)
      m.pick(4)
      await settle()
      api.post.mockResolvedValue({ ...payload({ kpis: { daysWorked: 9, minutes: 1, pay: 1, needsLook: 0 } }), result: 'created', entryId: 1 })
      await m.addEntry(body)
      slow.resolve(payload({ person: { id: 4, name: 'Ελένη Μαρινάκη', role: 'Κουζίνα', rateNow: 8.5, since: null } }))
      await settle()
      expect(m.data.value.kpis.daysWorked).toBe(9)
      expect(m.data.value.person.id).toBe(7)
    })

    it('with no person on screen an add has nobody to write to', async () => {
      const m = useTimesheets(payload({ person: null, roster: [], days: [], issues: [] }))
      const r = await m.addEntry(body)
      expect(r.ok).toBe(false)
      expect(api.post).not.toHaveBeenCalled()
    })
  })
})
