import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import EditDialog from './EditDialog.vue'
import { SERVER_NOW, payload } from './fixtures.js'

const base = payload()

/** `submit` is what the page hands the dialog: the composable's `editEntry`, which answers `{ok}` or `{ok:false,...}`. */
function mountDialog(scanId, over = {}) {
  const submit = vi.fn().mockResolvedValue({ ok: true })
  const w = mount(EditDialog, {
    props: { rows: base.rows, scanId, serverNow: SERVER_NOW, submit, ...over },
    attachTo: document.body,
  })
  return { w, submit }
}
const $ = (w, k) => w.find(`[data-test="${k}"]`)
const type = async (w, k, value) => { await $(w, k).setValue(value); await $(w, k).trigger('change') }
const field = (w, k) => $(w, k).element.value

describe('attendance EditDialog', () => {
  beforeEach(() => { document.body.innerHTML = '' })

  describe('opening', () => {
    it('prefills a finished shift from the row\'s raw check-in/out, titled with the day and named for the person', () => {
      const { w } = mountDialog(2) // Κώστας Αντωνίου, 2026-11-05 11:30 → 15:40
      expect(field(w, 'date')).toBe('2026-11-05')
      expect(field(w, 'in')).toBe('11:30')
      expect(field(w, 'out')).toBe('15:40')
      expect(w.text()).toContain('Πέμπτη 5 Νοεμβρίου')
      expect(w.text()).toContain('Κώστας Αντωνίου')
      expect(w.text()).toContain('Αποθήκευση αλλαγών')
      expect($(w, 'delete').exists()).toBe(false) // delete is a control on the row, not in this drawer
    })

    it('opens an open shift with an empty check-out, counted as on shift to serverNow', () => {
      const { w } = mountDialog(1) // Ελένη, open, checked in 10:02 today
      expect(field(w, 'in')).toBe('10:02')
      expect(field(w, 'out')).toBe('')
      expect($(w, 'sum-hours').text()).toBe('11ω 38λ') // 21:40 − 10:02
      expect($(w, 'sum-note').text()).toContain('στη βάρδια')
    })

    it('reads the check-out by string, never through a Date, so a past-midnight out keeps its own clock', () => {
      const { w } = mountDialog(3) // 17:05 → next-day 00:35
      expect(field(w, 'in')).toBe('17:05')
      expect(field(w, 'out')).toBe('00:35')
    })

    it('asks to be closed when the row it opened on is gone', async () => {
      const { w } = mountDialog(2)
      await w.setProps({ rows: base.rows.filter((r) => r.scanId !== 2) })
      expect(w.emitted('close')).toBeTruthy()
    })
  })

  describe('saving', () => {
    it('posts the typed Athens wall time with NO offset, never a browser-converted instant', async () => {
      const { w, submit } = mountDialog(2)
      await type(w, 'out', '16:00')
      await $(w, 'save').trigger('click')
      await flushPromises()
      expect(submit).toHaveBeenCalledWith({ checkIn: '2026-11-05T11:30:00', checkOut: '2026-11-05T16:00:00' })
      expect(JSON.stringify(submit.mock.calls[0][0])).not.toMatch(/Z|[+]\d\d:\d\d/)
    })

    it('posts the SAME wall time under any browser zone', async () => {
      const spy = vi.spyOn(Date.prototype, 'getTimezoneOffset').mockReturnValue(-600)
      const { w, submit } = mountDialog(2)
      await type(w, 'out', '16:00')
      await $(w, 'save').trigger('click')
      await flushPromises()
      spy.mockRestore()
      expect(submit).toHaveBeenCalledWith({ checkIn: '2026-11-05T11:30:00', checkOut: '2026-11-05T16:00:00' })
    })

    it('posts a null check-out when the out is cleared', async () => {
      const { w, submit } = mountDialog(2)
      await type(w, 'out', '')
      await $(w, 'save').trigger('click')
      await flushPromises()
      expect(submit).toHaveBeenCalledWith({ checkIn: '2026-11-05T11:30:00', checkOut: null })
    })

    it('closes on success', async () => {
      const { w } = mountDialog(2)
      await $(w, 'save').trigger('click')
      await flushPromises()
      expect(w.emitted('close')).toBeTruthy()
    })
  })

  describe('the 16 hour rule (the server\'s 422, mirrored)', () => {
    it('shows the error and disables Save beyond 16 hours, and allows exactly 16', async () => {
      const { w, submit } = mountDialog(2)
      await type(w, 'in', '06:00')
      await type(w, 'out', '22:01')
      expect($(w, 'messages').text()).toContain('16 ώρες')
      expect($(w, 'save').attributes('disabled')).toBeDefined()
      await $(w, 'save').trigger('click')
      expect(submit).not.toHaveBeenCalled()
      await type(w, 'out', '22:00')
      expect($(w, 'save').attributes('disabled')).toBeUndefined()
    })
  })

  describe('a refusal from the server', () => {
    it('shows a 409 overlap as a general message and stays open', async () => {
      const submit = vi.fn().mockResolvedValue({ ok: false, status: 409, fields: { overlap: '7' }, message: 'Η βάρδια συμπίπτει με άλλη καταχωρημένη βάρδια' })
      const { w } = mountDialog(2, { submit })
      await $(w, 'save').trigger('click')
      await flushPromises()
      expect($(w, 'error-general').text()).toContain('συμπίπτει')
      expect(w.emitted('close')).toBeFalsy()
      await $(w, 'out-up').trigger('click')
      expect($(w, 'error-general').exists()).toBe(false)
    })

    it('shows a 422 under the field it names', async () => {
      const submit = vi.fn().mockResolvedValue({ ok: false, status: 422, fields: { checkOut: 'Μια βάρδια δεν μπορεί να διαρκεί πάνω από 16 ώρες' }, message: 'x' })
      const { w } = mountDialog(2, { submit })
      await $(w, 'save').trigger('click')
      await flushPromises()
      expect($(w, 'error-out').text()).toContain('16 ώρες')
      expect($(w, 'error-in').exists()).toBe(false)
      expect(w.emitted('close')).toBeFalsy()
    })

    it('closes when the row is gone (404), and stays open on any other failure', async () => {
      const gone = mountDialog(2, { submit: vi.fn().mockResolvedValue({ ok: false, status: 404, fields: {}, message: 'x' }) })
      await $(gone.w, 'save').trigger('click')
      await flushPromises()
      expect(gone.w.emitted('close')).toBeTruthy()
      const boom = mountDialog(2, { submit: vi.fn().mockResolvedValue({ ok: false, status: 500, fields: {}, message: 'x' }) })
      await $(boom.w, 'save').trigger('click')
      await flushPromises()
      expect(boom.w.emitted('close')).toBeFalsy()
    })
  })

  it('closes without saving, and never says payslip', async () => {
    const { w, submit } = mountDialog(2)
    expect(w.text()).not.toMatch(/payslip/i)
    await $(w, 'cancel').trigger('click')
    expect(w.emitted('close')).toBeTruthy()
    expect(submit).not.toHaveBeenCalled()
  })
})
