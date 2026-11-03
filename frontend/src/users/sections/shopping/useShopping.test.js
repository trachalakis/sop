import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { readFileSync, readdirSync } from 'node:fs'
import { resolve } from 'node:path'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useShopping, SAVE_DELAY_MS } from './useShopping.js'
import { payloadFixture, emptyPayload, tomorrowPayload, withDeactivated } from './fixtures.js'

let shop
const open = (payload = payloadFixture()) => (shop = useShopping(payload))
const entriesOf = (s) => s.entries.value.map((e) => [e.supplyId, e.quantity])
const bodyOf = (call) => api.post.mock.calls[call][1]

beforeEach(() => {
  vi.useFakeTimers()
  api.get.mockReset()
  api.post.mockReset()
  window.history.replaceState(null, '', '/shopping-lists-app')
})
afterEach(() => {
  shop?.stop()
  shop = undefined
  vi.useRealTimers()
})

describe('useShopping: the draft', () => {
  it('starts from the payload and groups it by supplier, "No supplier" last', () => {
    const s = open()
    expect(entriesOf(s)).toEqual([[1, 6], [3, 8], [4, 2]])
    expect(s.note.value).toBe('Μεγάλο τραπέζι το Σάββατο')
    expect(s.groups.value.map((g) => g.supplierName)).toEqual(['Ιχθυαγορά Χανίων', 'Λαχαναγορά Χανίων', 'Χωρίς προμηθευτή'])
    expect(s.itemCount.value).toBe(3)
    expect(s.supplierCount.value).toBe(3)
    expect(s.estimateTotal.value).toBe(103.2)
  })

  it('draws exactly what the server grouped when nothing has been edited', () => {
    const p = payloadFixture()
    expect(JSON.parse(JSON.stringify(open(p).groups.value))).toEqual(p.groups)
  })

  it('adds a supply from the catalogue under its preferred supplier, with the server hint for a known supplier', () => {
    const s = open()
    s.setQuantity(2, 1) // Καλαμάρι -> Ιχθυαγορά, which the payload already has a delivery hint for
    const fish = s.groups.value.find((g) => g.supplierId === 10)
    expect(fish.items.map((i) => i.name)).toEqual(['Καλαμάρι', 'Λαβράκι'])
    expect(fish.delivery.text).toBe('Παραδίδει Πέμπτη 05/11')
    expect(fish.estimate).toBe(98) // 87 + 11
    expect(s.estimateTotal.value).toBe(114.2)
  })

  it('a supplier the payload has no hint for yet gets an empty one until the save answers', () => {
    const s = open()
    s.setQuantity(5, 2) // Μπίρα -> Κελάρια Κρήτης, not in the saved groups
    const cellars = s.groups.value.find((g) => g.supplierId === 12)
    expect(cellars.delivery).toEqual({ kind: 'unknown', text: '' })
  })

  it('+/- semantics: a quantity at or below zero removes the item, a fraction is kept', () => {
    const s = open()
    s.setQuantity(1, 1.5)
    expect(entriesOf(s)).toContainEqual([1, 1.5])
    s.setQuantity(1, 0)
    expect(entriesOf(s)).toEqual([[3, 8], [4, 2]])
    s.setQuantity(3, -2)
    expect(entriesOf(s)).toEqual([[4, 2]])
    s.removeSupply(4)
    expect(entriesOf(s)).toEqual([])
    expect(s.groups.value).toEqual([])
  })

  it('ignores a quantity that is not a number', () => {
    const s = open()
    s.setQuantity(1, NaN)
    s.setQuantity(1, 'abc')
    expect(entriesOf(s)).toContainEqual([1, 6])
  })

  it('keeps a supply deactivated after it was added, and echoes it back on save', async () => {
    const s = open(withDeactivated())
    expect(s.groups.value[1].items.map((i) => i.name)).toEqual(['Ντομάτες', 'Παλιό προϊόν'])
    api.post.mockResolvedValue(withDeactivated())
    s.setQuantity(1, 7)
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS)
    expect(bodyOf(0).entries).toContainEqual({ supplyId: 99, quantity: 4 })
  })
})

describe('useShopping: the debounced whole-list save', () => {
  it('sends ONE save for a burst of edits, carrying the whole list, the note and the active date', async () => {
    api.post.mockResolvedValue(payloadFixture())
    const s = open()
    s.setQuantity(1, 7)
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS - 100)
    s.setQuantity(1, 8)
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS - 100)
    expect(api.post).not.toHaveBeenCalled()
    s.setNote('Και κρασί')
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS)
    expect(api.post).toHaveBeenCalledTimes(1)
    expect(api.post.mock.calls[0][0]).toBe('/shopping-lists-app/api/list')
    expect(bodyOf(0)).toEqual({
      entries: [{ supplyId: 1, quantity: 8 }, { supplyId: 3, quantity: 8 }, { supplyId: 4, quantity: 2 }],
      notes: 'Και κρασί',
      date: '2026-11-05',
    })
  })

  it('sends the payload\'s own activeDate, whichever day that is', async () => {
    api.post.mockResolvedValue(tomorrowPayload())
    const s = open(tomorrowPayload())
    s.setQuantity(2, 4)
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS)
    expect(bodyOf(0).date).toBe('2026-11-06')
  })

  it('re-applies the answer: the server\'s figures replace the local ones', async () => {
    const answer = payloadFixture({ estimateTotal: 999 })
    api.post.mockResolvedValue(answer)
    const s = open()
    s.setQuantity(1, 7)
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS)
    expect(s.saveState.value).toBe('saved')
    // the server's list is the truth now (its quantity for supply 1 is 6, not the 7 sent)
    expect(entriesOf(s)).toEqual([[1, 6], [3, 8], [4, 2]])
    expect(s.estimateTotal.value).toBe(103.2) // recomputed from the applied entries
    expect(s.payload.value.estimateTotal).toBe(999)
  })

  it('does not let an answer overwrite edits made while the save was in flight, and saves those too', async () => {
    let release
    api.post.mockImplementationOnce(() => new Promise((resolve) => { release = () => resolve(payloadFixture()) }))
    api.post.mockResolvedValueOnce(payloadFixture())
    const s = open()
    s.setQuantity(1, 7)
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS)
    expect(api.post).toHaveBeenCalledTimes(1)
    s.setQuantity(1, 9) // typed while the first save is out
    release()
    await vi.advanceTimersByTimeAsync(0)
    expect(entriesOf(s)).toContainEqual([1, 9])
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS)
    expect(api.post).toHaveBeenCalledTimes(2)
    expect(bodyOf(1).entries).toContainEqual({ supplyId: 1, quantity: 9 })
  })

  it('never has two saves in flight: a timer that fires mid-save waits for it', async () => {
    let release
    api.post.mockImplementationOnce(() => new Promise((resolve) => { release = () => resolve(payloadFixture()) }))
    api.post.mockResolvedValueOnce(payloadFixture())
    const s = open()
    s.setQuantity(1, 7)
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS)
    s.setQuantity(1, 9)
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS * 3)
    expect(api.post).toHaveBeenCalledTimes(1)
    release()
    await vi.advanceTimersByTimeAsync(0)
    await vi.advanceTimersByTimeAsync(0)
    expect(api.post).toHaveBeenCalledTimes(2)
  })

  it('keeps the draft and says so when a save fails, and does not touch the day', async () => {
    api.post.mockRejectedValue(new ApiError(422, 'validation', 'Η ποσότητα είναι υπερβολικά μεγάλη', { entries: 'x' }))
    const s = open()
    s.setQuantity(1, 99999)
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS)
    expect(s.saveState.value).toBe('error')
    expect(s.toast.value).toEqual({ text: 'Η ποσότητα είναι υπερβολικά μεγάλη', tone: 'error' })
    expect(entriesOf(s)).toContainEqual([1, 99999])
    expect(api.get).not.toHaveBeenCalled()
  })

  it('flushes at once when asked (the tab is hidden), and not at all when there is nothing to save', async () => {
    api.post.mockResolvedValue(payloadFixture())
    const s = open()
    await s.flush()
    expect(api.post).not.toHaveBeenCalled()
    s.setNote('x')
    await s.flush()
    expect(api.post).toHaveBeenCalledTimes(1)
  })
})

describe('useShopping: saveNow (what printing waits for)', () => {
  it('is true at once when nothing is unsaved, without a request', async () => {
    const s = open()
    expect(await s.saveNow()).toBe(true)
    expect(api.post).not.toHaveBeenCalled()
  })

  it('saves a pending edit without waiting out the debounce, and is true once it is stored', async () => {
    api.post.mockResolvedValue(payloadFixture())
    const s = open()
    s.setQuantity(1, 7)
    expect(api.post).not.toHaveBeenCalled()
    expect(await s.saveNow()).toBe(true)
    expect(api.post).toHaveBeenCalledTimes(1)
    expect(s.saveState.value).toBe('saved')
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS * 2)
    expect(api.post).toHaveBeenCalledTimes(1) // the debounce timer was spent by the save, not left to fire again
  })

  it('waits for a save that is already in flight, and for the edit typed during it', async () => {
    let release
    api.post.mockImplementationOnce(() => new Promise((resolve) => { release = () => resolve(payloadFixture()) }))
    api.post.mockResolvedValueOnce(payloadFixture())
    const s = open()
    s.setQuantity(1, 7)
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS)
    s.setQuantity(1, 9)
    let done = false
    const pending = s.saveNow().then((ok) => { done = ok })
    await vi.advanceTimersByTimeAsync(0)
    expect(done).toBe(false)
    release()
    await pending
    expect(done).toBe(true)
    expect(api.post).toHaveBeenCalledTimes(2)
    expect(bodyOf(1).entries).toContainEqual({ supplyId: 1, quantity: 9 })
  })

  it('is false when the save fails, and tries again on the next call', async () => {
    api.post.mockRejectedValueOnce(new ApiError(0, 'network', 'Δεν υπάρχει σύνδεση. Δοκιμάστε ξανά.'))
    api.post.mockResolvedValueOnce(payloadFixture())
    const s = open()
    s.setQuantity(1, 7)
    expect(await s.saveNow()).toBe(false)
    expect(s.saveState.value).toBe('error')
    expect(await s.saveNow()).toBe(true)
    expect(api.post).toHaveBeenCalledTimes(2)
    expect(bodyOf(1).entries).toContainEqual({ supplyId: 1, quantity: 7 })
  })

  it('is false when the save rolled the list onto another day: the person has not seen that list', async () => {
    api.post.mockRejectedValue(new ApiError(409, 'conflict', 'Η λίστα άλλαξε ημερομηνία.', { activeDate: '2026-11-06' }))
    api.get.mockResolvedValue(tomorrowPayload())
    const s = open()
    s.setQuantity(1, 7)
    expect(await s.saveNow()).toBe(false)
    expect(s.activeDate.value).toBe('2026-11-06')
    expect(s.toast.value.tone).toBe('warn')
  })
})

describe('useShopping: the 409 rollover', () => {
  const stale = () => new ApiError(409, 'conflict', 'Η λίστα άλλαξε ημερομηνία. Φορτώθηκε η νέα λίστα.', { activeDate: '2026-11-06' })

  it('re-reads the data, rolls onto the new day, drops the stale draft and shows a Greek notice', async () => {
    api.post.mockRejectedValue(stale())
    api.get.mockResolvedValue(tomorrowPayload())
    const s = open()
    s.setQuantity(1, 7)
    s.setNote('για χθες')
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS)
    expect(api.get).toHaveBeenCalledWith('/shopping-lists-app/api/data')
    expect(s.activeDate.value).toBe('2026-11-06')
    expect(s.relative.value).toBe('tomorrow')
    expect(entriesOf(s)).toEqual([[2, 3]])
    expect(s.note.value).toBe('')
    expect(s.toast.value.tone).toBe('warn')
    expect(s.toast.value.text).toBe('Η λίστα πέρασε στην επόμενη μέρα — Παρασκευή 6 Νοεμβρίου. Οι αλλαγές σας στην προηγούμενη δεν αποθηκεύτηκαν.')
    expect(s.saveState.value).toBe('idle')
  })

  it('does not retry the stale body: exactly one POST, and the next save carries the NEW date', async () => {
    api.post.mockRejectedValueOnce(stale())
    api.get.mockResolvedValue(tomorrowPayload())
    const s = open()
    s.setQuantity(1, 7)
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS * 3)
    expect(api.post).toHaveBeenCalledTimes(1)
    api.post.mockResolvedValue(tomorrowPayload())
    s.setQuantity(2, 5)
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS)
    expect(bodyOf(1).date).toBe('2026-11-06')
    expect(bodyOf(1).entries).toEqual([{ supplyId: 2, quantity: 5 }])
  })

  it('still toasts an error when even the re-read fails', async () => {
    api.post.mockRejectedValue(stale())
    api.get.mockRejectedValue(new ApiError(0, 'network', 'Δεν υπάρχει σύνδεση. Δοκιμάστε ξανά.'))
    const s = open()
    s.setQuantity(1, 7)
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS)
    expect(s.toast.value.tone).toBe('error')
    expect(s.saveState.value).toBe('error')
  })
})

describe('useShopping: re-reading when the tab comes back', () => {
  it('re-reads when nothing is unsaved, and says so when the day moved', async () => {
    api.get.mockResolvedValue(tomorrowPayload())
    const s = open()
    await s.refresh()
    expect(s.activeDate.value).toBe('2026-11-06')
    expect(s.toast.value.tone).toBe('warn')
  })

  it('stays quiet when the same day comes back, and takes another device\'s edits', async () => {
    api.get.mockResolvedValue(payloadFixture({ list: { note: '', entries: [{ supplyId: 2, quantity: 1 }] }, groups: [] }))
    const s = open()
    await s.refresh()
    expect(entriesOf(s)).toEqual([[2, 1]])
    expect(s.toast.value).toBeNull()
  })

  it('does not re-read over unsaved edits', async () => {
    const s = open()
    s.setQuantity(1, 7)
    await s.refresh()
    expect(api.get).not.toHaveBeenCalled()
    expect(entriesOf(s)).toContainEqual([1, 7])
  })
})

describe('useShopping: tabs and the clock', () => {
  it('opens on the list, and a garbled ?tab= opens it too', () => {
    expect(open().tab.value).toBe('list')
    shop.stop()
    window.history.replaceState(null, '', '/shopping-lists-app?tab=nope')
    expect(open().tab.value).toBe('list')
  })

  it('opens the tab named in the URL', () => {
    window.history.replaceState(null, '', '/shopping-lists-app?tab=suppliers')
    expect(open().tab.value).toBe('suppliers')
  })

  it('works from an empty list', () => {
    const s = open(emptyPayload())
    expect(s.groups.value).toEqual([])
    expect(s.itemCount.value).toBe(0)
  })

  it('reads no client clock: the day, "today"/"tomorrow" and every date come from the payload', () => {
    // (jsdom replaces the URL class, so import.meta.url cannot be parsed here; vitest runs from frontend/)
    const dir = (import.meta.dirname ?? resolve(process.cwd(), 'src/users/sections/shopping')) + '/'
    const sources = readdirSync(dir).filter((f) => /\.(js|vue)$/.test(f) && !/\.test\.js$/.test(f) && f !== 'fixtures.js')
    expect(sources.length).toBeGreaterThan(5)
    for (const file of sources) {
      const code = readFileSync(dir + file, 'utf8').replace(/\/\/.*$/gm, '').replace(/\/\*[\s\S]*?\*\//g, '')
      expect(code, file).not.toMatch(/new Date\(\s*\)/)
      expect(code, file).not.toMatch(/Date\.now\(/)
      expect(code, file).not.toMatch(/performance\.now\(/)
    }
  })
})
