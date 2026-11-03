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
import TimesheetsApp from './TimesheetsApp.vue'
import RosterList from './RosterList.vue'
import DayBar from './DayBar.vue'
import EditDialog from './EditDialog.vue'
import { leaverOctober, payload } from './fixtures.js'

const mountApp = (props = payload()) => mount(TimesheetsApp, { props })
const rows = (w) => w.findAll('[data-test="row"]')
const cell = (row, name) => row.find(`[data-test="${name}"]`).text()
const rowAt = (w, i) => rows(w)[i]

describe('TimesheetsApp', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    api.get.mockReset()
    window.history.replaceState(null, '', '/admin/timesheets')
    useToast().message.value = ''
  })
  afterEach(() => vi.useRealTimers())

  it('titles the page and names the person and the month in Greek, the current one as so far', () => {
    const w = mountApp()
    expect(w.find('.bo-header__title').text()).toBe('Ώρες εργασίας')
    expect(w.find('.bo-header__summary').text()).toBe('Μαρία · Νοέμβριος 2026 · 5 ημέρες μέχρι τώρα')
    expect(w.find('[data-test="month-label"]').text()).toBe('Νοέμβριος 2026 (μέχρι τώρα)')
  })

  it('never says payslip, in any language it was written in', () => {
    expect(mountApp().text()).not.toMatch(/payslip/i)
  })

  describe('the person and their KPIs', () => {
    it('shows who, at what rate, since when, and links to Staff', () => {
      const w = mountApp()
      expect(w.find('[data-test="who-name"]').text()).toBe('Μαρία Παπαδάκη')
      expect(w.find('[data-test="who-sub"]').text()).toBe('Σερβιτόρος · €6,50/ώρα · στην ομάδα από Μάιος 2024')
      expect(w.find('[data-test="staff-link"]').attributes('href')).toBe('/admin/staff?person=7')
    })

    it('reads the four tiles off the payload', () => {
      const w = mountApp()
      const tiles = w.findAll('[data-test="kpi"]')
      expect(tiles).toHaveLength(4)
      expect(tiles.map((t) => t.find('[data-test="label"]').text())).toEqual(['Ημέρες εργασίας', 'Ώρες', 'Αμοιβή', 'Θέλουν έλεγχο'])
      expect(tiles.map((t) => t.find('[data-test="value"]').text())).toEqual(['3', '29ω 10λ', '€189,58', '2'])
      expect(tiles[0].find('[data-test="sub"]').text()).toBe('από 5 ημέρες τον Νοε')
      // 1750 min over 3 days worked = 583 -> 9ω 43λ
      expect(tiles[1].find('[data-test="sub"]').text()).toBe('9ω 43λ σε μια μέση ημέρα')
      expect(tiles[2].find('[data-test="sub"]').text()).toBe('με €6,50/ώρα, μικτά')
      expect(tiles[3].find('[data-test="sub"]').text()).toBe('1 χωρίς αποχώρηση · 1 πάνω από 12ω')
    })

    it('says nothing odd when nothing is, and counts no days for a month with no entries', () => {
      const w = mountApp(payload({ kpis: { daysWorked: 0, minutes: 0, pay: 0, needsLook: 0 }, issues: [], days: payload().days.map((d) => ({ ...d, shifts: [], dayMinutes: 0, dayPay: 0 })) }))
      const tiles = w.findAll('[data-test="kpi"]')
      expect(tiles[1].find('[data-test="sub"]').text()).toBe('καμία καταγραφή')
      expect(tiles[3].find('[data-test="sub"]').text()).toBe('τίποτα ασυνήθιστο αυτόν τον μήνα')
    })
  })

  describe('the roster', () => {
    it('passes the roster down and sets ?person= and asks for that person when one is picked', async () => {
      const w = mountApp()
      api.get.mockResolvedValue(payload({ person: { id: 4, name: 'Ελένη Μαρινάκη', role: 'Κουζίνα', rateNow: 8.5, since: '2021-04' } }))
      expect(w.findComponent(RosterList).props('selectedId')).toBe(7)
      await w.findAll('[data-test="person"]')[0].trigger('click')
      await flushPromises()
      expect(new URLSearchParams(window.location.search).get('person')).toBe('4')
      expect(api.get).toHaveBeenCalledWith('/admin/api/timesheets?person=4')
      expect(w.find('[data-test="who-name"]').text()).toBe('Ελένη Μαρινάκη')
    })
  })

  describe('the day table', () => {
    it('lists a row per shift and one per day off, with times, hours and pay', () => {
      const w = mountApp()
      // day 1 off; day 2 two shifts; day 3 two; day 4 one; day 5 one
      expect(rows(w)).toHaveLength(7)
      const normal = rowAt(w, 2) // 02 Nov 17:00 -> 23:00
      expect(cell(normal, 'day')).toBe('')
      expect(cell(normal, 'in')).toBe('17:00')
      expect(cell(normal, 'out')).toBe('23:00')
      expect(cell(normal, 'hours')).toBe('6ω 00λ')
      expect(cell(normal, 'pay')).toBe('€39,00')
      // the day's name sits on the first row of its day
      expect(cell(rowAt(w, 1), 'day')).toBe('Δευ 2 Νοε')
      expect(cell(rowAt(w, 0), 'day')).toBe('Κυρ 1 Νοε')
    })

    it('flags what needs a look with a chip, and says so by colour on the figure', () => {
      const w = mountApp()
      const open = rowAt(w, 1)
      expect(cell(open, 'out')).toBe('—')
      expect(cell(open, 'hours')).toBe('—')
      expect(cell(open, 'pay')).toBe('—')
      expect(cell(open, 'chips')).toBe('Χωρίς αποχώρηση')
      const long = rowAt(w, 5)
      expect(cell(long, 'chips')).toBe('Πάνω από 12ω')
      expect(cell(long, 'hours')).toBe('13ω 30λ')
      expect(long.find('[data-test="hours"]').classes()).toContain('is-bad')
      expect(long.classes()).toContain('is-bad')
    })

    it.each([
      ['wrong', 'Λάθος καταγραφή'],
      ['under1', 'Κάτω από 1ω'],
      ['no_rate', 'Χωρίς ωρομίσθιο'],
    ])('names the %s flag', (flag, text) => {
      const p = payload()
      p.days[3].shifts[0].flag = flag
      expect(cell(rowAt(mountApp(p), 5), 'chips')).toBe(text)
    })

    it('tells lunch from dinner on a day with two shifts, and nothing on a day with one', () => {
      const w = mountApp()
      expect(cell(rowAt(w, 3), 'chips')).toBe('Μεσημέρι')
      expect(cell(rowAt(w, 4), 'chips')).toBe('Βράδυ')
      const single = payload()
      single.days[3].shifts[0].flag = null
      expect(cell(rowAt(mountApp(single), 5), 'chips')).toBe('')
    })

    it('counts a shift that is running from the payload clock, not the real one', () => {
      vi.useFakeTimers()
      vi.setSystemTime(new Date('2031-01-01T12:00:00Z'))
      const w = mountApp()
      const running = rowAt(w, 6)
      // check-in 11:20, serverNow 21:40 on the 5th: 10 h 20 min, whatever the browser says it is
      expect(cell(running, 'hours')).toBe('10ω 20λ')
      expect(cell(running, 'chips')).toBe('Στη βάρδια')
      expect(cell(running, 'out')).toBe('—')
      // not in the totals yet, and not pretending to be
      expect(cell(running, 'pay')).toBe('—')
      expect(w.find('[data-test="total-note"]').text()).toBe('1 βάρδια δεν μετρήθηκε')
    })

    it('says the running shift is not counted yet when nothing else is missing', () => {
      const p = payload()
      p.days[1].shifts = p.days[1].shifts.slice(1)
      p.days[1].shifts[0].flag = null
      expect(mountApp(p).find('[data-test="total-note"]').text()).toBe('η βάρδια που τρέχει δεν μετράται ακόμη')
    })

    it('a day off offers adding a shift that opens the dialog on that day', async () => {
      const w = mountApp()
      const off = rowAt(w, 0)
      expect(cell(off, 'chips')).toBe('Ρεπό')
      const add = off.find('[data-test="add"]')
      expect(add.attributes('aria-label')).toBe('Προσθήκη βάρδιας · Κυρ 1 Νοε')
      await add.trigger('click')
      expect(w.vm.dialog).toEqual({ mode: 'add', date: '2026-11-01' })
    })

    it('a shift row offers editing it', async () => {
      const w = mountApp()
      const edit = rowAt(w, 5).find('[data-test="edit"]')
      expect(edit.attributes('aria-label')).toBe('Επεξεργασία · Τετ 4 Νοε 10:00')
      await edit.trigger('click')
      expect(w.vm.dialog).toEqual({ mode: 'edit', scanId: 14 })
    })

    it('shows a check-out on the next day with +1', () => {
      const p = payload()
      p.days[3].shifts[0].out = '2026-11-05T01:15:00+02:00'
      expect(cell(rowAt(mountApp(p), 5), 'out')).toBe('01:15 +1')
    })

    it('totals the month, with the rounded sum from the payload', () => {
      const w = mountApp()
      expect(w.find('[data-test="total-label"]').text()).toBe('3 ημέρες εργασίας')
      expect(w.find('[data-test="total-hours"]').text()).toBe('29ω 10λ')
      expect(w.find('[data-test="total-pay"]').text()).toBe('€189,58')
      expect(w.find('[data-test="days-note"]').text()).toBe('3 από 5 ημέρες')
    })
  })

  describe('only the entries that need a look', () => {
    it('hides every clean row, the days off and the shift that is running', async () => {
      const w = mountApp()
      await w.find('[data-test="only-flagged"]').setValue(true)
      expect(rows(w)).toHaveLength(2)
      expect(rows(w).map((r) => cell(r, 'chips'))).toEqual(['Χωρίς αποχώρηση', 'Πάνω από 12ω'])
      expect(w.find('[data-test="table-title"]').text()).toBe('Οι εγγραφές που θέλουν έλεγχο')
      await w.find('[data-test="only-flagged"]').setValue(false)
      expect(rows(w)).toHaveLength(7)
      expect(w.find('[data-test="table-title"]').text()).toBe('Ο μήνας, ημέρα προς ημέρα')
    })

    it('says so when nothing needs a look, instead of an empty table', async () => {
      const p = payload({ issues: [], kpis: { daysWorked: 3, minutes: 1750, pay: 189.58, needsLook: 0 } })
      p.days.forEach((d) => d.shifts.forEach((s) => { s.flag = null }))
      const w = mountApp(p)
      await w.find('[data-test="only-flagged"]').setValue(true)
      expect(rows(w)).toHaveLength(0)
      expect(w.find('[data-test="none-flagged"]').text()).toBe('Καμία εγγραφή δεν θέλει έλεγχο αυτόν τον μήνα.')
    })
  })

  describe('the needs-a-look banner', () => {
    it('lists the issues, each opening the dialog on its entry', async () => {
      const w = mountApp()
      expect(w.find('[data-test="issues-title"]').text()).toBe('2 εγγραφές θέλουν έλεγχο')
      const issues = w.findAll('[data-test="issue"]')
      expect(issues).toHaveLength(2)
      expect(issues[0].text()).toContain('Δευ 2 Νοε')
      expect(issues[0].text()).toContain('09:00 → χωρίς αποχώρηση')
      expect(issues[0].text()).toContain('Δεν καταγράφηκε αποχώρηση')
      expect(issues[1].text()).toContain('10:00 → 23:30')
      expect(issues[1].text()).toContain('Βάρδια πάνω από 12 ώρες')
      await issues[1].trigger('click')
      expect(w.vm.dialog).toEqual({ mode: 'edit', scanId: 14 })
    })

    it('is a singular for one entry, and absent for none', () => {
      const one = payload()
      one.issues = [one.issues[1]]
      expect(mountApp(one).find('[data-test="issues-title"]').text()).toBe('1 εγγραφή θέλει έλεγχο')
      expect(mountApp(payload({ issues: [] })).find('[data-test="issues"]').exists()).toBe(false)
    })
  })

  describe('the months', () => {
    it('cannot go past the current month, and steps back one at a time', async () => {
      const w = mountApp()
      expect(w.find('[data-test="next"]').attributes('disabled')).toBeDefined()
      api.get.mockResolvedValue(leaverOctober())
      await w.find('[data-test="prev"]').trigger('click')
      await flushPromises()
      expect(api.get).toHaveBeenCalledWith('/admin/api/timesheets?person=7&month=2026-10')
      expect(w.find('[data-test="next"]').attributes('disabled')).toBeUndefined()
    })

    it('a leaver in a past month renders, with no running shift and no "so far"', () => {
      const w = mountApp(leaverOctober())
      expect(w.find('[data-test="month-label"]').text()).toBe('Οκτώβριος 2026')
      expect(w.find('.bo-header__summary').text()).toBe('Νίκος · Οκτώβριος 2026')
      expect(rows(w)).toHaveLength(1)
      expect(cell(rowAt(w, 0), 'day')).toBe('Παρ 30 Οκτ')
      expect(cell(rowAt(w, 0), 'in')).toBe('17:00')
      expect(w.find('[data-test="total-note"]').text()).toBe('όλες οι βάρδιες έκλεισαν')
      expect(w.find('[data-test="everyone"]').text()).toContain('Όλοι, Οκτ')
      expect(w.find('[data-test="who-sub"]').text()).toBe('Μπαρ · €7,00/ώρα · στην ομάδα από Ιούνιος 2023')
      expect(w.find('[data-test="issues"]').exists()).toBe(false)
      expect(w.text()).not.toContain('Στη βάρδια')
    })
  })

  it('passes the days to the day bar', () => {
    const w = mountApp()
    expect(w.findComponent(DayBar).props('days')).toHaveLength(5)
  })

  it('a failed read keeps the figures and offers a retry', async () => {
    const w = mountApp()
    api.get.mockRejectedValueOnce(new ApiError(0, 'network', 'Δεν ήταν δυνατή η επικοινωνία με τον διακομιστή'))
    await w.find('[data-test="prev"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="failed"]').exists()).toBe(true)
    expect(w.find('[data-test="who-name"]').text()).toBe('Μαρία Παπαδάκη')
    api.get.mockResolvedValueOnce(leaverOctober())
    await w.find('[data-test="retry"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="failed"]').exists()).toBe(false)
    expect(w.find('[data-test="month-label"]').text()).toBe('Οκτώβριος 2026')
  })

  it('with nobody on the roster says so instead of drawing a month of nothing', () => {
    const w = mountApp(payload({ person: null, roster: [], days: [], issues: [], kpis: { daysWorked: 0, minutes: 0, pay: 0, needsLook: 0 } }))
    expect(w.find('[data-test="nobody"]').text()).toBe('Κανείς δεν έχει καταγραφές αυτόν τον μήνα.')
    expect(w.find('[data-test="kpi"]').exists()).toBe(false)
  })
  describe('the edit dialog', () => {
    const mountOpen = () => mount(TimesheetsApp, { props: payload(), attachTo: document.body })
    const field = (w, k) => w.findComponent(EditDialog).find(`[data-test="${k}"]`)

    it('is not drawn until something opens it', () => {
      expect(mountOpen().findComponent(EditDialog).exists()).toBe(false)
    })

    it('opens on a day off with that day, and an add posts it and applies the refreshed month', async () => {
      const w = mountOpen()
      await rowAt(w, 0).find('[data-test="add"]').trigger('click')
      const dialog = w.findComponent(EditDialog)
      expect(dialog.exists()).toBe(true)
      expect(field(w, 'date').element.value).toBe('2026-11-01')
      const fresh = payload({ kpis: { daysWorked: 4, minutes: 2110, pay: 228.58, needsLook: 2 } })
      api.post.mockResolvedValue({ ...fresh, result: 'created', entryId: 99 })
      await field(w, 'in').setValue('17:00')
      await field(w, 'in').trigger('change')
      await field(w, 'out').setValue('23:00')
      await field(w, 'out').trigger('change')
      await field(w, 'save').trigger('click')
      await flushPromises()
      expect(api.post).toHaveBeenCalledWith('/admin/api/timesheets/7/entries', { checkIn: '2026-11-01T17:00:00', checkOut: '2026-11-01T23:00:00' })
      expect(w.findComponent(EditDialog).exists()).toBe(false)
      expect(w.findAll('[data-test="kpi"]')[0].find('[data-test="value"]').text()).toBe('4')
    })

    it('opens from a row\'s pencil on that entry, and an edit puts to its id', async () => {
      const w = mountOpen()
      await rowAt(w, 5).find('[data-test="edit"]').trigger('click')
      expect(field(w, 'in').element.value).toBe('10:00')
      api.put.mockResolvedValue({ ...payload(), result: 'saved', entryId: 14 })
      await field(w, 'out-down').trigger('click')
      await field(w, 'save').trigger('click')
      await flushPromises()
      expect(api.put).toHaveBeenCalledWith('/admin/api/timesheets/entries/14', { checkIn: '2026-11-04T10:00:00', checkOut: '2026-11-04T23:15:00' })
      expect(w.findComponent(EditDialog).exists()).toBe(false)
    })

    it('shows a 409 under the times without toasting it, and writes nothing locally', async () => {
      const w = mountOpen()
      await rowAt(w, 5).find('[data-test="edit"]').trigger('click')
      api.put.mockRejectedValue(new ApiError(409, 'conflict', 'Η βάρδια συμπίπτει με άλλη καταχωρημένη βάρδια', { overlap: '11' }))
      await field(w, 'save').trigger('click')
      await flushPromises()
      expect(field(w, 'error-general').text()).toContain('συμπίπτει')
      expect(w.findComponent(EditDialog).exists()).toBe(true)
      expect(useToast().message.value).toBe('')
      expect(w.findAll('[data-test="kpi"]')[0].find('[data-test="value"]').text()).toBe('3')
    })

    it('deletes after the confirm and closes', async () => {
      const w = mountOpen()
      await rowAt(w, 5).find('[data-test="edit"]').trigger('click')
      api.delete.mockResolvedValue({ ...payload(), result: 'deleted' })
      await field(w, 'delete').trigger('click')
      await w.find('.bo-confirm .bo-btn--danger').trigger('click')
      await flushPromises()
      expect(api.delete).toHaveBeenCalledWith('/admin/api/timesheets/entries/14')
      expect(w.findComponent(EditDialog).exists()).toBe(false)
    })

    it('is dropped when another person or month is picked', async () => {
      const w = mountOpen()
      await rowAt(w, 5).find('[data-test="edit"]').trigger('click')
      api.get.mockResolvedValue(leaverOctober())
      await w.find('[data-test="prev"]').trigger('click')
      await flushPromises()
      expect(w.findComponent(EditDialog).exists()).toBe(false)
    })
  })
})
