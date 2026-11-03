import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import EditDialog from './EditDialog.vue'
import { SERVER_NOW, payload } from './fixtures.js'

const base = payload()
const person = base.person

/** `submit`/`remove` are what the page hands the dialog: the composable's own calls, which answer `{ok}` or `{ok:false,...}`. */
function mountDialog(dialog, over = {}) {
  const submit = vi.fn().mockResolvedValue({ ok: true, entryId: 1 })
  const remove = vi.fn().mockResolvedValue({ ok: true, entryId: null })
  const w = mount(EditDialog, {
    props: { dialog, person, days: base.days, serverNow: SERVER_NOW, submit, remove, ...over },
    attachTo: document.body,
  })
  return { w, submit, remove }
}
const $ = (w, k) => w.find(`[data-test="${k}"]`)
const type = async (w, k, value) => { await $(w, k).setValue(value); await $(w, k).trigger('change') }
const field = (w, k) => $(w, k).element.value

describe('EditDialog', () => {
  beforeEach(() => { document.body.innerHTML = '' })

  describe('opening', () => {
    it('opens an entry on the Athens clock, titled with its day and named for the person', () => {
      const { w } = mountDialog({ mode: 'edit', scanId: 11 })
      expect(field(w, 'in')).toBe('17:00')
      expect(field(w, 'out')).toBe('23:00')
      expect(field(w, 'date')).toBe('2026-11-02')
      expect(w.text()).toContain('Δευτέρα 2 Νοεμβρίου')
      expect(w.text()).toContain('Μαρία Παπαδάκη')
      expect(w.text()).toContain('Αποθήκευση αλλαγών')
    })

    it('opens an add on the chosen day with empty times, and offers no delete', () => {
      const { w } = mountDialog({ mode: 'add', date: '2026-11-01' })
      expect(field(w, 'date')).toBe('2026-11-01')
      expect(field(w, 'in')).toBe('')
      expect(field(w, 'out')).toBe('')
      expect(w.text()).toContain('Προσθήκη εγγραφής')
      expect($(w, 'delete').exists()).toBe(false)
    })

    it('opens an open entry with an empty check-out', () => {
      const { w } = mountDialog({ mode: 'edit', scanId: 10 })
      expect(field(w, 'in')).toBe('09:00')
      expect(field(w, 'out')).toBe('')
    })

    it('asks to be closed when the entry it was opened on is gone', async () => {
      const { w } = mountDialog({ mode: 'edit', scanId: 11 })
      await w.setProps({ days: base.days.map((d) => ({ ...d, shifts: d.shifts.filter((s) => s.id !== 11) })) })
      expect(w.emitted('close')).toBeTruthy()
    })
  })

  describe('the nudge', () => {
    it('moves the check-in and the check-out by 15 minutes, either way', async () => {
      const { w } = mountDialog({ mode: 'edit', scanId: 11 })
      await $(w, 'in-up').trigger('click')
      expect(field(w, 'in')).toBe('17:15')
      await $(w, 'in-down').trigger('click')
      await $(w, 'in-down').trigger('click')
      expect(field(w, 'in')).toBe('16:45')
      await $(w, 'out-up').trigger('click')
      expect(field(w, 'out')).toBe('23:15')
      await $(w, 'out-down').trigger('click')
      await $(w, 'out-down').trigger('click')
      expect(field(w, 'out')).toBe('22:45')
    })

    it('wraps round midnight, and starts from 17:00 and 23:00 when the field is empty', async () => {
      const { w } = mountDialog({ mode: 'add', date: '2026-11-01' })
      await $(w, 'in-up').trigger('click')
      expect(field(w, 'in')).toBe('17:15')
      await $(w, 'out-down').trigger('click')
      expect(field(w, 'out')).toBe('22:45')
      await type(w, 'out', '23:55')
      await $(w, 'out-up').trigger('click')
      expect(field(w, 'out')).toBe('00:10')
    })
  })

  describe('the typed time', () => {
    it('understands 1705, 17.05, 905 and 9, and writes them back as HH:MM', async () => {
      const { w } = mountDialog({ mode: 'add', date: '2026-11-01' })
      await type(w, 'in', '1705')
      expect(field(w, 'in')).toBe('17:05')
      await type(w, 'in', '17.05')
      expect(field(w, 'in')).toBe('17:05')
      await type(w, 'in', '905')
      expect(field(w, 'in')).toBe('09:05')
      await type(w, 'in', '9')
      expect(field(w, 'in')).toBe('09:00')
    })

    it('says so under the field when a time cannot be read, and will not save', async () => {
      const { w, submit } = mountDialog({ mode: 'add', date: '2026-11-01' })
      await type(w, 'in', '25:99')
      expect($(w, 'error-in').text()).toContain('17:05')
      expect($(w, 'save').attributes('disabled')).toBeDefined()
      await type(w, 'in', '17:00')
      await type(w, 'out', 'abc')
      expect($(w, 'error-out').text()).toContain('23:30')
      expect($(w, 'save').attributes('disabled')).toBeDefined()
      await $(w, 'save').trigger('click')
      expect(submit).not.toHaveBeenCalled()
    })
  })

  describe('the live preview', () => {
    it('shows hours and pay at the person\'s rate for a new entry', async () => {
      const { w } = mountDialog({ mode: 'add', date: '2026-11-01' })
      await type(w, 'in', '17:00')
      await type(w, 'out', '23:30')
      expect($(w, 'sum-hours').text()).toBe('6ω 30λ')
      expect($(w, 'sum-pay').text()).toBe('€42,25')
      expect($(w, 'sum-note').text()).toContain('€6,50')
    })

    it('rolls an out at or before the in to the next day, and says it counts on the first', async () => {
      const { w } = mountDialog({ mode: 'add', date: '2026-11-01' })
      await type(w, 'in', '22:00')
      await type(w, 'out', '02:00')
      expect($(w, 'sum-hours').text()).toBe('4ω 00λ')
      expect($(w, 'messages').text()).toContain('μεσάνυχτα')
    })

    it('shows no check-out and no pay for a blank out on another day', async () => {
      const { w } = mountDialog({ mode: 'add', date: '2026-11-01' })
      await type(w, 'in', '17:00')
      expect($(w, 'sum-hours').text()).toBe('Χωρίς αποχώρηση')
      expect($(w, 'sum-pay').text()).toBe('—')
      expect($(w, 'messages').text()).toContain('καμία αμοιβή')
      expect($(w, 'save').attributes('disabled')).toBeUndefined()
    })

    it('counts a blank out as on shift when the day is today on the SERVER clock, up to serverNow', async () => {
      // serverNow is 21:40 on 5 Nov; a browser clock on any other day would change nothing.
      const { w } = mountDialog({ mode: 'add', date: '2026-11-05' })
      await type(w, 'in', '17:00')
      expect($(w, 'sum-hours').text()).toBe('4ω 40λ')
      expect($(w, 'sum-pay').text()).toBe('€30,33')
      expect($(w, 'sum-note').text()).toContain('στη βάρδια')
      expect($(w, 'messages').text()).toContain('Ακόμη στη βάρδια')
    })

    it('flags 12 hours and under an hour as such, without refusing them', async () => {
      const { w } = mountDialog({ mode: 'add', date: '2026-11-01' })
      await type(w, 'in', '08:00')
      await type(w, 'out', '21:00')
      expect($(w, 'messages').text()).toContain('12 ώρες')
      expect($(w, 'save').attributes('disabled')).toBeUndefined()
      await type(w, 'out', '08:30')
      expect($(w, 'messages').text()).toContain('1 ώρα')
      expect($(w, 'save').attributes('disabled')).toBeUndefined()
    })

    it('prices an edit at the entry\'s own rate, not at the rate now', async () => {
      // 4 hours that paid 20 were worked at 5/h; the server keeps that rate on an edit, so the preview does too.
      const days = [{ date: '2026-11-03', weekday: 2, weekend: false, dayMinutes: 240, dayPay: 20, shifts: [{ id: 50, in: '2026-11-03T10:00:00+02:00', out: '2026-11-03T14:00:00+02:00', minutes: 240, pay: 20, open: false, onShift: false, flag: null }] }]
      const { w } = mountDialog({ mode: 'edit', scanId: 50 }, { days })
      expect($(w, 'sum-pay').text()).toBe('€20,00')
      await $(w, 'out-up').trigger('click')
      await $(w, 'out-up').trigger('click')
      expect($(w, 'sum-hours').text()).toBe('4ω 30λ')
      expect($(w, 'sum-pay').text()).toBe('€22,50')
    })

    it('prices an open entry being closed at the rate now', async () => {
      const { w } = mountDialog({ mode: 'edit', scanId: 10 })
      await type(w, 'out', '17:00')
      expect($(w, 'sum-hours').text()).toBe('8ω 00λ')
      expect($(w, 'sum-pay').text()).toBe('€52,00')
    })
  })

  describe('the 16 hour rule', () => {
    it('shows the error and disables Save beyond 16 hours, and allows exactly 16', async () => {
      const { w, submit } = mountDialog({ mode: 'add', date: '2026-11-01' })
      await type(w, 'in', '06:00')
      await type(w, 'out', '22:01')
      expect($(w, 'messages').text()).toContain('16 ώρες')
      expect($(w, 'save').attributes('disabled')).toBeDefined()
      await $(w, 'save').trigger('click')
      expect(submit).not.toHaveBeenCalled()
      await type(w, 'out', '22:00')
      expect($(w, 'save').attributes('disabled')).toBeUndefined()
    })

    it('treats an out equal to the in as a 24 hour roll, which is too long', async () => {
      const { w } = mountDialog({ mode: 'add', date: '2026-11-01' })
      await type(w, 'in', '10:00')
      await type(w, 'out', '10:00')
      expect($(w, 'save').attributes('disabled')).toBeDefined()
    })
  })

  describe('an out-of-bounds entry', () => {
    const typo = [{ date: '2026-11-04', weekday: 3, weekend: false, dayMinutes: 0, dayPay: 0, shifts: [
      { id: 60, in: '2023-10-02T10:00:00+03:00', out: '2026-10-04T12:30:00+03:00', minutes: 0, pay: 0, open: false, onShift: false, flag: 'wrong' },
    ] }]

    it('opens on a 26,000 hour typo and lets the manager set a valid check-out', async () => {
      const { w, submit } = mountDialog({ mode: 'edit', scanId: 60 }, { days: typo })
      expect(field(w, 'date')).toBe('2023-10-02')
      expect(field(w, 'in')).toBe('10:00')
      await type(w, 'out', '18:00')
      expect($(w, 'sum-hours').text()).toBe('8ω 00λ')
      expect($(w, 'sum-pay').text()).toBe('€52,00')
      await $(w, 'save').trigger('click')
      await flushPromises()
      expect(submit).toHaveBeenCalledWith({ checkIn: '2023-10-02T10:00:00', checkOut: '2023-10-02T18:00:00' })
    })

    it('opens an inverted row and a future-dated row the same way', () => {
      const days = [{ date: '2026-11-04', weekday: 3, weekend: false, dayMinutes: 0, dayPay: 0, shifts: [
        { id: 61, in: '2026-11-04T18:00:00+02:00', out: '2026-11-04T10:00:00+02:00', minutes: 0, pay: 0, open: false, onShift: false, flag: 'wrong' },
        { id: 62, in: '2030-01-01T10:00:00+02:00', out: '2030-01-01T18:00:00+02:00', minutes: 0, pay: 0, open: false, onShift: false, flag: 'wrong' },
      ] }]
      expect(field(mountDialog({ mode: 'edit', scanId: 61 }, { days }).w, 'out')).toBe('10:00')
      expect(field(mountDialog({ mode: 'edit', scanId: 62 }, { days }).w, 'date')).toBe('2030-01-01')
    })
  })

  describe('saving', () => {
    it('posts the typed Athens wall time with NO offset, never a browser-converted instant', async () => {
      const { w, submit } = mountDialog({ mode: 'add', date: '2026-11-01' })
      await type(w, 'in', '17:05')
      await type(w, 'out', '23:30')
      await $(w, 'save').trigger('click')
      await flushPromises()
      expect(submit).toHaveBeenCalledWith({ checkIn: '2026-11-01T17:05:00', checkOut: '2026-11-01T23:30:00' })
      expect(JSON.stringify(submit.mock.calls[0][0])).not.toMatch(/Z|[+]\d\d:\d\d/)
    })

    it('posts the SAME wall time under any browser zone', async () => {
      const spy = vi.spyOn(Date.prototype, 'getTimezoneOffset').mockReturnValue(-600)
      const { w, submit } = mountDialog({ mode: 'add', date: '2026-11-01' })
      await type(w, 'in', '17:05')
      await type(w, 'out', '23:30')
      await $(w, 'save').trigger('click')
      await flushPromises()
      spy.mockRestore()
      expect(submit).toHaveBeenCalledWith({ checkIn: '2026-11-01T17:05:00', checkOut: '2026-11-01T23:30:00' })
    })

    it('leaves the roll past midnight to the server: the out keeps the first day\'s date', async () => {
      const { w, submit } = mountDialog({ mode: 'add', date: '2026-11-01' })
      await type(w, 'in', '22:00')
      await type(w, 'out', '02:00')
      await $(w, 'save').trigger('click')
      await flushPromises()
      expect(submit).toHaveBeenCalledWith({ checkIn: '2026-11-01T22:00:00', checkOut: '2026-11-01T02:00:00' })
    })

    it('posts a null check-out for a blank one, and the chosen date from a day off', async () => {
      const { w, submit } = mountDialog({ mode: 'add', date: '2026-11-01' })
      await type(w, 'in', '17:00')
      await $(w, 'save').trigger('click')
      await flushPromises()
      expect(submit).toHaveBeenCalledWith({ checkIn: '2026-11-01T17:00:00', checkOut: null })
    })

    it('posts the date the manager changed it to', async () => {
      const { w, submit } = mountDialog({ mode: 'add', date: '2026-11-01' })
      await type(w, 'date', '2026-10-30')
      await type(w, 'in', '17:00')
      await type(w, 'out', '23:00')
      await $(w, 'save').trigger('click')
      await flushPromises()
      expect(submit).toHaveBeenCalledWith({ checkIn: '2026-10-30T17:00:00', checkOut: '2026-10-30T23:00:00' })
    })

    it('closes on success', async () => {
      const { w } = mountDialog({ mode: 'edit', scanId: 11 })
      await $(w, 'save').trigger('click')
      await flushPromises()
      expect(w.emitted('close')).toBeTruthy()
    })

    it('does not send twice while the first save is in flight', async () => {
      let release
      const submit = vi.fn(() => new Promise((r) => { release = r }))
      const { w } = mountDialog({ mode: 'edit', scanId: 11 }, { submit })
      await $(w, 'save').trigger('click')
      await $(w, 'save').trigger('click')
      expect(submit).toHaveBeenCalledTimes(1)
      release({ ok: true })
      await flushPromises()
    })
  })

  describe('a refusal from the server', () => {
    it('shows a 409 overlap under the times, stays open, and clears when the times change', async () => {
      const submit = vi.fn().mockResolvedValue({ ok: false, status: 409, fields: { overlap: '11' }, message: 'Η βάρδια συμπίπτει με άλλη καταχωρημένη βάρδια (02/11 17:00-23:00)' })
      const { w } = mountDialog({ mode: 'add', date: '2026-11-02' }, { submit })
      await type(w, 'in', '18:00')
      await type(w, 'out', '20:00')
      await $(w, 'save').trigger('click')
      await flushPromises()
      expect($(w, 'error-general').text()).toContain('συμπίπτει')
      expect(w.emitted('close')).toBeFalsy()
      await $(w, 'out-up').trigger('click')
      expect($(w, 'error-general').exists()).toBe(false)
    })

    it('shows a 422 under the field it names', async () => {
      const submit = vi.fn().mockResolvedValue({ ok: false, status: 422, fields: { checkOut: 'Μια βάρδια δεν μπορεί να διαρκεί πάνω από 16 ώρες' }, message: 'x' })
      const { w } = mountDialog({ mode: 'edit', scanId: 11 }, { submit })
      await $(w, 'save').trigger('click')
      await flushPromises()
      expect($(w, 'error-out').text()).toContain('16 ώρες')
      expect($(w, 'error-in').exists()).toBe(false)
      expect(w.emitted('close')).toBeFalsy()
    })

    it('closes when the entry is gone (404), and stays open on any other failure', async () => {
      const gone = mountDialog({ mode: 'edit', scanId: 11 }, { submit: vi.fn().mockResolvedValue({ ok: false, status: 404, fields: {}, message: 'x' }) })
      await $(gone.w, 'save').trigger('click')
      await flushPromises()
      expect(gone.w.emitted('close')).toBeTruthy()
      const boom = mountDialog({ mode: 'edit', scanId: 11 }, { submit: vi.fn().mockResolvedValue({ ok: false, status: 500, fields: {}, message: 'x' }) })
      await $(boom.w, 'save').trigger('click')
      await flushPromises()
      expect(boom.w.emitted('close')).toBeFalsy()
    })
  })

  describe('delete', () => {
    it('asks first, and deletes only on the confirm', async () => {
      const { w, remove } = mountDialog({ mode: 'edit', scanId: 11 })
      await $(w, 'delete').trigger('click')
      expect(remove).not.toHaveBeenCalled()
      expect(w.find('[role="alertdialog"]').exists()).toBe(true)
      await w.find('.bo-confirm .bo-btn--outline').trigger('click')
      expect(w.find('[role="alertdialog"]').exists()).toBe(false)
      await $(w, 'delete').trigger('click')
      await w.find('.bo-confirm .bo-btn--danger').trigger('click')
      await flushPromises()
      expect(remove).toHaveBeenCalledTimes(1)
      expect(remove).toHaveBeenCalledWith(11)
      expect(w.emitted('close')).toBeTruthy()
    })

    it('keeps the dialog open when the delete is refused', async () => {
      const { w } = mountDialog({ mode: 'edit', scanId: 11 }, { remove: vi.fn().mockResolvedValue({ ok: false, status: 409, fields: {}, message: 'Δεν επιτρέπεται' }) })
      await $(w, 'delete').trigger('click')
      await w.find('.bo-confirm .bo-btn--danger').trigger('click')
      await flushPromises()
      expect(w.emitted('close')).toBeFalsy()
      expect($(w, 'error-general').text()).toContain('Δεν επιτρέπεται')
    })
  })

  it('closes without saving, and never says payslip', async () => {
    const { w, submit } = mountDialog({ mode: 'edit', scanId: 11 })
    expect(w.text()).not.toMatch(/payslip/i)
    await $(w, 'cancel').trigger('click')
    expect(w.emitted('close')).toBeTruthy()
    expect(submit).not.toHaveBeenCalled()
  })
})
