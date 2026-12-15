import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import AttendanceApp from './AttendanceApp.vue'
import { emptyPayload, payload, pastPayload } from './fixtures.js'

const BASE = '/admin/api/attendance'
const mountApp = (p = payload()) => mount(AttendanceApp, { props: p, attachTo: document.body })
const advance = (ms) => vi.advanceTimersByTimeAsync(ms)
const names = (w) => w.findAll('[data-test="row"] [data-test="name"]').map((n) => n.text())
const deferred = () => {
  let resolve
  let reject
  const promise = new Promise((res, rej) => { resolve = res; reject = rej })
  return { promise, resolve, reject }
}

describe('AttendanceApp', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    api.get.mockReset()
    api.put.mockReset()
    api.delete.mockReset()
    window.history.replaceState(null, '', '/admin/attendance')
    useToast().message.value = ''
  })
  afterEach(() => {
    vi.useRealTimers()
    document.body.innerHTML = ''
  })

  describe('the page', () => {
    it('titles the page in Greek and summarises the live day', () => {
      const w = mountApp()
      expect(w.find('.bo-header__title').text()).toBe('Ποιος δουλεύει')
      expect(w.find('.bo-header__summary').text()).toBe('2 άτομα σε βάρδια τώρα · 5 βάρδιες · 31ω 03λ · €228,84')
      expect(w.find('[data-test="label"]').text()).toBe('Πέμπτη 5 Νοεμβρίου 2026')
    })

    it('puts the day controls at the top, beside the title, and nothing under it', () => {
      const w = mountApp()
      expect(w.find('.bo-header__actions [data-test="daybar"]').exists()).toBe(true)
      expect(w.find('.bo-header__row--tabs').exists()).toBe(false)
      expect(w.find('.bo-at-page [data-test="daybar"]').exists()).toBe(false)
    })

    it('says when the figures were read on today only, from the server clock on the Athens clock', () => {
      // 19:40 UTC is 21:40 in Athens in November
      const live = mountApp({ ...payload(), serverNow: '2026-11-05T19:40:00+00:00' })
      expect(live.find('.bo-at-page [data-test="clock"]').text()).toBe('Τώρα 21:40 · οι ανοιχτές βάρδιες συνεχίζουν να μετράνε')
      expect(mountApp(pastPayload()).find('[data-test="clock"]').exists()).toBe(false)
    })

    it('says so when nobody is on shift, and counts a single person and shift in the singular', () => {
      const one = payload({
        summary: { people: 1, shifts: 1, minutes: 60, pay: 8.5, onNow: 0 },
      })
      expect(mountApp(one).find('.bo-header__summary').text()).toBe('Κανείς δεν είναι σε βάρδια τώρα · 1 βάρδια · 1ω 00λ · €8,50')
    })

    it('summarises a past day by its people, not by who is on shift', () => {
      expect(mountApp(pastPayload()).find('.bo-header__summary').text()).toBe('2 άτομα · 2 βάρδιες · 10ω 12λ · €86,70')
    })

    it('draws the table and the footnote with its link to Staff', () => {
      const w = mountApp()
      expect(names(w)).toHaveLength(5)
      expect(w.find('[data-test="staff-link"]').attributes('href')).toBe('/admin/staff')
    })

    it('shows the day\'s flagged-count note only when something is flagged', () => {
      const w = mountApp()
      expect(w.find('[data-test="flag-note"]').exists()).toBe(true)
      expect(w.find('[data-test="flag-note"]').text()).toBe('2 βάρδιες θέλουν έλεγχο')
      expect(mountApp(payload({ flaggedCount: 1 })).find('[data-test="flag-note"]').text()).toBe('1 βάρδια θέλει έλεγχο')
      expect(mountApp(pastPayload()).find('[data-test="flag-note"]').exists()).toBe(false)
    })

    it('shows the empty state for a day nobody worked', () => {
      const w = mountApp(emptyPayload())
      expect(w.find('[data-test="empty"]').exists()).toBe(true)
    })

    it('never says payslip', () => {
      expect(mountApp().text()).not.toMatch(/payslip/i)
      expect(mountApp(pastPayload()).text()).not.toMatch(/payslip/i)
    })

    it('offers an edit and a delete control per row, and no add control', () => {
      const w = mountApp(pastPayload())
      expect(w.findAll('[data-test="row"] [data-test="edit"]')).toHaveLength(2)
      expect(w.findAll('[data-test="row"] [data-test="delete"]')).toHaveLength(2)
      expect(w.find('[data-test="add"]').exists()).toBe(false)
    })

    it('writes nothing until a control is used, not on first paint nor on a poll', async () => {
      mountApp()
      api.get.mockResolvedValue(payload())
      await advance(15_000)
      expect(api.put).not.toHaveBeenCalled()
      expect(api.delete).not.toHaveBeenCalled()
    })
  })

  describe('editing a shift', () => {
    const rowEl = (w, i) => w.findAll('[data-test="row"]')[i]

    // The dialog's fields share data-test names (`in`/`out`) with the table cells, so read them inside the drawer.
    const dlg = (w, k) => w.find(`.bo-drawer [data-test="${k}"]`)

    it('opens the edit dialog on a row\'s pencil, prefilled from the row\'s raw check-in/out', async () => {
      const w = mountApp()
      await rowEl(w, 3).find('[data-test="edit"]').trigger('click') // scanId 2, 11:30 → 15:40
      expect(dlg(w, 'date').element.value).toBe('2026-11-05')
      expect(dlg(w, 'in').element.value).toBe('11:30')
      expect(dlg(w, 'out').element.value).toBe('15:40')
    })

    it('saves an edit carrying the viewed day, applies the refreshed answer, and closes', async () => {
      const w = mountApp()
      const fresh = payload()
      fresh.rows = [fresh.rows[0]]
      api.put.mockResolvedValue({ ...fresh, result: 'edited' })
      await rowEl(w, 3).find('[data-test="edit"]').trigger('click')
      await dlg(w, 'out').setValue('16:00')
      await dlg(w, 'out').trigger('change')
      await dlg(w, 'save').trigger('click')
      await flushPromises()
      expect(api.put).toHaveBeenCalledWith('/admin/api/attendance/entries/2', { checkIn: '2026-11-05T11:30:00', checkOut: '2026-11-05T16:00:00', day: '2026-11-05' })
      expect(w.find('.bo-drawer').exists()).toBe(false) // the dialog closed
      expect(names(w)).toEqual(['Ελένη Μαρινάκη'])
    })

    it('asks before deleting, then hard-deletes carrying the viewed day', async () => {
      const w = mountApp(pastPayload())
      const fresh = pastPayload()
      fresh.rows = [fresh.rows[1]]
      api.delete.mockResolvedValue({ ...fresh, result: 'deleted' })
      await rowEl(w, 0).find('[data-test="delete"]').trigger('click') // scanId 8 on 2026-11-04
      expect(api.delete).not.toHaveBeenCalled()
      expect(w.find('[data-test="delete-confirm"]').exists()).toBe(true)
      await w.find('[data-test="confirm-delete"]').trigger('click')
      await flushPromises()
      expect(api.delete).toHaveBeenCalledWith('/admin/api/attendance/entries/8?day=2026-11-04')
      expect(w.find('[data-test="delete-confirm"]').exists()).toBe(false)
      expect(names(w)).toEqual(['Ελένη Μαρινάκη'])
    })

    it('a confirm that is kept writes nothing', async () => {
      const w = mountApp(pastPayload())
      await rowEl(w, 0).find('[data-test="delete"]').trigger('click')
      await w.find('[data-test="confirm-keep"]').trigger('click')
      expect(w.find('[data-test="delete-confirm"]').exists()).toBe(false)
      expect(api.delete).not.toHaveBeenCalled()
    })
  })

  describe('the forgotten-check-out banner', () => {
    it('names each person and their check-in, from banner.missing', () => {
      const w = mountApp(pastPayload())
      const banner = w.find('[data-test="banner"]')
      expect(banner.exists()).toBe(true)
      expect(banner.text()).toContain('1 βάρδια δεν έχει αποχώρηση')
      expect(banner.text()).toContain('Κώστας Αντωνίου (προσέλευση 17:02)')
    })

    it('lists several, and pluralises', () => {
      const p = pastPayload()
      p.banner = { missing: [{ scanId: 8, name: 'Κώστας Αντωνίου', inAt: '17:02' }, { scanId: 9, name: 'Νίκος Τζανάκης', inAt: '18:30' }] }
      const banner = mountApp(p).find('[data-test="banner"]')
      expect(banner.text()).toContain('2 βάρδιες δεν έχουν αποχώρηση')
      expect(banner.findAll('[data-test="missing"]').map((m) => m.text())).toEqual([
        'Κώστας Αντωνίου (προσέλευση 17:02)',
        'Νίκος Τζανάκης (προσέλευση 18:30)',
      ])
    })

    it('links to Timesheets, at the month of the day on screen, for the correction', () => {
      const link = mountApp(pastPayload()).find('[data-test="banner-link"]')
      expect(link.attributes('href')).toBe('/admin/timesheets?month=2026-11')
    })

    it('is absent when banner is null', () => {
      expect(mountApp().find('[data-test="banner"]').exists()).toBe(false)
    })
  })

  describe('the poll', () => {
    it('does nothing at first and then asks every 15 seconds while the day is today, applying the whole answer', async () => {
      const w = mountApp()
      expect(api.get).not.toHaveBeenCalled()
      await advance(14_000)
      expect(api.get).not.toHaveBeenCalled()

      const next = payload()
      next.rows = [next.rows[0]]
      next.rows[0] = { ...next.rows[0], minutes: 713, pay: 101.0 }
      next.summary = { people: 1, shifts: 1, minutes: 713, pay: 101, onNow: 1 }
      next.totals = { ...next.totals, people: 1, shifts: 1, minutes: 713, pay: 101, openCount: 1 }
      api.get.mockResolvedValue(next)
      await advance(1_000)
      expect(api.get).toHaveBeenCalledTimes(1)
      expect(api.get).toHaveBeenCalledWith(BASE)
      expect(names(w)).toEqual(['Ελένη Μαρινάκη'])
      expect(w.find('.bo-header__summary').text()).toBe('1 άτομο σε βάρδια τώρα · 1 βάρδια · 11ω 53λ · €101,00')

      await advance(15_000)
      expect(api.get).toHaveBeenCalledTimes(2)
    })

    it('never polls a past day: it is static', async () => {
      const w = mountApp(pastPayload())
      await advance(120_000)
      expect(api.get).not.toHaveBeenCalled()
      expect(names(w)).toHaveLength(2)
    })

    it('stops polling when the owner moves to a past day, and starts again when they return to today', async () => {
      const w = mountApp()
      api.get.mockResolvedValueOnce(pastPayload())
      await w.find('[data-test="prev"]').trigger('click')
      await flushPromises()
      expect(api.get).toHaveBeenCalledTimes(1)
      expect(api.get).toHaveBeenLastCalledWith(`${BASE}?day=2026-11-04`)

      await advance(60_000)
      expect(api.get).toHaveBeenCalledTimes(1)

      api.get.mockResolvedValue(payload())
      await w.find('[data-test="next"]').trigger('click')
      await flushPromises()
      expect(api.get).toHaveBeenCalledTimes(2)
      expect(api.get).toHaveBeenLastCalledWith(BASE)
      await advance(15_000)
      expect(api.get).toHaveBeenCalledTimes(3)
    })

    it('keeps the figures on screen when a poll fails, says so, and recovers on the next', async () => {
      const w = mountApp()
      api.get.mockRejectedValueOnce(new ApiError(0, 'network', 'Δεν υπάρχει σύνδεση'))
      await advance(15_000)
      expect(names(w)).toHaveLength(5)
      expect(w.find('[data-test="stale"]').exists()).toBe(true)
      expect(useToast().message.value).toBe('')

      api.get.mockResolvedValueOnce(payload())
      await advance(15_000)
      expect(w.find('[data-test="stale"]').exists()).toBe(false)
    })

    it('lets a slow poll lose to a newer read: the old figures never come back', async () => {
      const w = mountApp()
      const slow = deferred()
      api.get.mockReturnValueOnce(slow.promise)
      await advance(15_000) // the poll is out and has not answered
      expect(api.get).toHaveBeenCalledTimes(1)

      api.get.mockResolvedValueOnce(pastPayload())
      await w.find('[data-test="prev"]').trigger('click')
      await flushPromises()
      expect(w.find('[data-test="label"]').text()).toBe('Τετάρτη 4 Νοεμβρίου 2026')

      slow.resolve(payload())
      await flushPromises()
      expect(w.find('[data-test="label"]').text()).toBe('Τετάρτη 4 Νοεμβρίου 2026')
    })

    it('does not stack a second poll on one that has not answered', async () => {
      mountApp()
      const slow = deferred()
      api.get.mockReturnValue(slow.promise)
      await advance(15_000)
      await advance(15_000)
      await advance(15_000)
      expect(api.get).toHaveBeenCalledTimes(1)
      slow.resolve(payload())
      await flushPromises()
      await advance(15_000)
      expect(api.get).toHaveBeenCalledTimes(2)
    })

    it('stops the timer when the page is unmounted', async () => {
      const w = mountApp()
      w.unmount()
      await advance(60_000)
      expect(api.get).not.toHaveBeenCalled()
    })

    it('follows the server past midnight: a poll that answers tomorrow becomes the page, and the URL says today', async () => {
      const w = mountApp()
      const tomorrow = emptyPayload({
        day: { key: '2026-11-06', label: 'Παρασκευή 6 Νοεμβρίου 2026', today: true, hasPrev: true, hasNext: false, min: '2026-10-20', max: '2026-11-06' },
      })
      api.get.mockResolvedValue(tomorrow)
      await advance(15_000)
      expect(w.find('[data-test="label"]').text()).toBe('Παρασκευή 6 Νοεμβρίου 2026')
      expect(window.location.search).toBe('')
    })
  })

  describe('day navigation', () => {
    it('keeps the day in the URL as ?day=, and drops it for today', async () => {
      const w = mountApp()
      api.get.mockResolvedValueOnce(pastPayload())
      await w.find('[data-test="prev"]').trigger('click')
      await flushPromises()
      expect(window.location.search).toBe('?day=2026-11-04')

      api.get.mockResolvedValueOnce(payload())
      await w.find('[data-test="next"]').trigger('click')
      await flushPromises()
      expect(window.location.search).toBe('')
      expect(w.find('[data-test="label"]').text()).toBe('Πέμπτη 5 Νοεμβρίου 2026')
    })

    it('reads the day the date picker chose, and shows what the server answered', async () => {
      const w = mountApp()
      api.get.mockResolvedValueOnce(pastPayload({ day: { ...pastPayload().day, key: '2026-11-02', label: 'Δευτέρα 2 Νοεμβρίου 2026' } }))
      const picker = w.find('[data-test="picker"]')
      picker.element.value = '2026-11-02'
      await picker.trigger('change')
      await flushPromises()
      expect(api.get).toHaveBeenCalledWith(`${BASE}?day=2026-11-02`)
      expect(w.find('[data-test="label"]').text()).toBe('Δευτέρα 2 Νοεμβρίου 2026')
    })

    it('opens without a request on the day the page was rendered for', () => {
      window.history.replaceState(null, '', '/admin/attendance?day=2026-11-04')
      const w = mountApp(pastPayload())
      expect(api.get).not.toHaveBeenCalled()
      expect(w.find('[data-test="label"]').text()).toBe('Τετάρτη 4 Νοεμβρίου 2026')
      expect(window.location.search).toBe('?day=2026-11-04')
    })

    it('puts the URL right when the server opened another day than the one asked for', async () => {
      window.history.replaceState(null, '', '/admin/attendance?day=2099-01-01')
      mountApp()
      await flushPromises()
      expect(window.location.search).toBe('')
      expect(api.get).not.toHaveBeenCalled()
    })

    it('keeps the old day, toasts and offers a retry when a read fails', async () => {
      const w = mountApp()
      api.get.mockRejectedValueOnce(new ApiError(500, 'error', 'Κάτι πήγε στραβά'))
      await w.find('[data-test="prev"]').trigger('click')
      await flushPromises()
      expect(w.find('[data-test="label"]').text()).toBe('Πέμπτη 5 Νοεμβρίου 2026')
      expect(names(w)).toHaveLength(5)
      expect(useToast().message.value).toBe('Κάτι πήγε στραβά')
      expect(w.find('[data-test="failed"]').exists()).toBe(true)

      api.get.mockResolvedValueOnce(pastPayload())
      await w.find('[data-test="retry"]').trigger('click')
      await flushPromises()
      expect(w.find('[data-test="label"]').text()).toBe('Τετάρτη 4 Νοεμβρίου 2026')
      expect(w.find('[data-test="failed"]').exists()).toBe(false)
    })
  })
})
