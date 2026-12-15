import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

import { api } from '../../lib/api.js'
import ReservationsApp from './ReservationsApp.vue'

const row = (o = {}) => ({
  id: 1, time: '20:30', nextDay: false, name: 'Μαρία', telephone: '6900000001', adults: 4, minors: 0,
  tables: ['12'], status: 'pending', notes: '', day: '2026-12-13', endTime: '22:30', durationMinutes: 120,
  customerRequests: '', comments: '', email: '', createdAt: '2026-12-01 18:05', ...o,
})
const props = (reservations = [row(), row({ id: 2, time: '00:30', nextDay: true, name: 'Νίκος', adults: 2, minors: 1, tables: [], status: 'cancelled', notes: 'γενέθλια' })]) =>
  ({ date: '2026-12-13', today: '2026-12-13', serverNow: '2026-12-13T12:00:00+02:00', reservations })

describe('ReservationsApp', () => {
  beforeEach(() => { api.get.mockReset(); api.delete.mockReset(); api.put.mockReset(); window.history.replaceState(null, '', '/admin/reservations') })

  it('lists the day with time, name, people, tables and status', () => {
    const w = mount(ReservationsApp, { props: props() })
    const rows = w.findAll('[data-test="row"]')
    expect(rows).toHaveLength(2)
    expect(rows[0].find('[data-test="time"]').text()).toBe('20:30')
    expect(rows[0].find('[data-test="name"]').text()).toBe('Μαρία')
    expect(rows[0].find('[data-test="people"]').text()).toBe('4')
    expect(rows[0].find('[data-test="tables"]').text()).toBe('12')
    expect(rows[0].text()).toContain('Αναμένεται')
    expect(rows[1].find('[data-test="time"]').text()).toBe('00:30+1')
    expect(rows[1].find('[data-test="people"]').text()).toBe('2 + 1 παιδί')
    expect(rows[1].find('[data-test="tables"]').text()).toBe('Χωρίς τραπέζι')
    expect(rows[1].find('[data-test="notes"]').text()).toBe('γενέθλια')
    expect(rows[1].text()).toContain('Ακυρώθηκε')
    expect(w.find('[data-test="summary"]').text()).toBe('2 κρατήσεις · 7 άτομα')
    expect(w.find('[data-test="label"]').text()).toContain('13 Δεκεμβρίου 2026')
  })

  it('opens a read-only drawer with every detail when a reservation is clicked', async () => {
    const full = row({ id: 5, time: '00:30', nextDay: true, day: '2026-12-14', endTime: '02:00', durationMinutes: 90, minors: 2,
      tables: ['12', '13'], status: 'arrived', customerRequests: 'παράθυρο', comments: 'γενέθλια', email: 'maria@example.com' })
    const w = mount(ReservationsApp, { props: props([row(), full]) })
    expect(w.find('[data-test="detail"]').exists()).toBe(false)
    await w.findAll('[data-test="row"]')[1].trigger('click')
    const d = w.find('[data-test="detail"]')
    expect(d.find('[data-test="d-date"]').text()).toContain('14 Δεκεμβρίου 2026')
    expect(d.find('[data-test="d-time"]').text()).toBe('00:30 – 02:00 · 1 ώ. 30 λ.')
    expect(d.find('[data-test="d-people"]').text()).toBe('4 ενήλικες · 2 παιδιά')
    expect(d.find('[data-test="d-tables"]').text()).toBe('12, 13')
    expect(d.find('[data-test="d-telephone"]').text()).toBe('6900000001')
    expect(d.find('[data-test="d-email"]').text()).toBe('maria@example.com')
    expect(d.find('[data-test="d-requests"]').text()).toBe('παράθυρο')
    expect(d.find('[data-test="d-comments"]').text()).toBe('γενέθλια')
    expect(d.find('[data-test="d-created"]').text()).toBe('01/12/2026 18:05')
    expect(d.text()).toContain('Ήρθε')
    expect(d.findAll('input, select, textarea')).toHaveLength(0)
    expect(api.get).not.toHaveBeenCalled()
  })

  it('opens the drawer from the name too, shows dashes for what is missing, and the row delete does not open it', async () => {
    const w = mount(ReservationsApp, { props: props([row({ telephone: '' })]) })
    await w.find('[data-test="delete"]').trigger('click')
    expect(w.find('[data-test="detail"]').exists()).toBe(false)
    await w.find('[data-test="keep"]').trigger('click')
    await w.find('[data-test="name"]').trigger('click')
    expect(w.find('[data-test="d-email"]').text()).toBe('—')
    expect(w.find('[data-test="d-telephone"]').text()).toBe('—')
    expect(w.find('[data-test="d-requests"]').text()).toBe('—')
  })

  it('deletes from the drawer after the same confirmation and closes it', async () => {
    api.delete.mockResolvedValue({ date: '2026-12-13', today: '2026-12-13', serverNow: 'x', reservations: [] })
    const w = mount(ReservationsApp, { props: props([row()]) })
    await w.find('[data-test="row"]').trigger('click')
    await w.find('[data-test="detail-delete"]').trigger('click')
    expect(api.delete).not.toHaveBeenCalled()
    await w.find('[data-test="confirm"]').trigger('click')
    await flushPromises()
    expect(api.delete).toHaveBeenCalledWith('/admin/api/reservations/1')
    expect(w.find('[data-test="detail"]').exists()).toBe(false)
  })

  it('says so when the day has no reservations', () => {
    const w = mount(ReservationsApp, { props: props([]) })
    expect(w.find('[data-test="empty"]').exists()).toBe(true)
    expect(w.find('[data-test="row"]').exists()).toBe(false)
  })

  it('offers nothing but delete on a row', () => {
    const w = mount(ReservationsApp, { props: props() })
    const first = w.findAll('[data-test="row"]')[0]
    expect(first.findAll('button').map((b) => b.attributes('data-test'))).toEqual(['name', 'delete'])
    expect(first.find('[data-test="delete"] svg').exists()).toBe(true)
    expect(first.find('[data-test="delete"]').text()).toBe('Διαγραφή')
    expect(first.findAll('input, select, textarea')).toHaveLength(0)
  })

  it('deletes only after the confirmation and shows the answered list', async () => {
    api.delete.mockResolvedValue({ date: '2026-12-13', today: '2026-12-13', serverNow: 'x', reservations: [row({ id: 2, name: 'Νίκος' })] })
    const w = mount(ReservationsApp, { props: props() })
    await w.findAll('[data-test="delete"]')[0].trigger('click')
    expect(api.delete).not.toHaveBeenCalled()
    expect(w.find('[data-test="confirm-text"]').text()).toContain('Μαρία')
    await w.find('[data-test="confirm"]').trigger('click')
    await flushPromises()
    expect(api.delete).toHaveBeenCalledWith('/admin/api/reservations/1')
    expect(w.findAll('[data-test="row"]')).toHaveLength(1)
    expect(w.find('[data-test="name"]').text()).toBe('Νίκος')
    expect(w.find('[data-test="confirm"]').exists()).toBe(false)
  })

  it('keeps the booking when the question is dismissed', async () => {
    const w = mount(ReservationsApp, { props: props() })
    await w.findAll('[data-test="delete"]')[0].trigger('click')
    await w.find('[data-test="keep"]').trigger('click')
    expect(api.delete).not.toHaveBeenCalled()
    expect(w.findAll('[data-test="row"]')).toHaveLength(2)
    expect(w.find('[data-test="confirm"]').exists()).toBe(false)
  })

  it('re-reads the day when the booking was already gone', async () => {
    api.delete.mockRejectedValue({ status: 404 })
    api.get.mockResolvedValue({ date: '2026-12-13', today: '2026-12-13', serverNow: 'x', reservations: [] })
    const w = mount(ReservationsApp, { props: props() })
    await w.findAll('[data-test="delete"]')[0].trigger('click')
    await w.find('[data-test="confirm"]').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenCalledWith('/admin/api/reservations')
    expect(w.find('[data-test="empty"]').exists()).toBe(true)
  })

  const day = (date, reservations = []) => ({ date, today: '2026-12-13', serverNow: 'x', reservations })

  it('moves to the next and the previous day and keeps the day in the URL', async () => {
    api.get.mockResolvedValueOnce(day('2026-12-14', [row({ id: 9, name: 'Αύριο' })]))
    const w = mount(ReservationsApp, { props: props() })
    expect(w.find('[data-test="is-today"]').exists()).toBe(false) // no «Σήμερα» label: the day's name says it
    await w.find('[data-test="next"]').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenLastCalledWith('/admin/api/reservations?date=2026-12-14')
    expect(w.find('[data-test="name"]').text()).toBe('Αύριο')
    expect(w.find('[data-test="label"]').text()).toContain('14 Δεκεμβρίου 2026')
    expect(window.location.search).toBe('?date=2026-12-14')
    expect(w.find('[data-test="picker"]').element.value).toBe('2026-12-14')

    api.get.mockResolvedValueOnce(day('2026-12-13'))
    await w.find('[data-test="prev"]').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenLastCalledWith('/admin/api/reservations')
    expect(window.location.search).toBe('')
  })

  it('opens the date picker from the day between the arrows', async () => {
    const w = mount(ReservationsApp, { props: props() })
    expect(w.find('header [data-test="daybar"]').exists()).toBe(true)
    const nav = w.find('[data-test="daybar"] [role="group"]')
    expect(nav.findAll('[data-test="prev"], [data-test="label"], [data-test="next"]').map((e) => e.attributes('data-test')))
      .toEqual(['prev', 'label', 'next'])
    const input = w.find('[data-test="picker"]').element
    input.showPicker = vi.fn()
    await w.find('[data-test="label"]').trigger('click')
    expect(input.showPicker).toHaveBeenCalledTimes(1)
    expect(api.get).not.toHaveBeenCalled()
  })

  it('crosses a month and a year boundary by the calendar', async () => {
    api.get.mockResolvedValue(day('2027-01-01'))
    const w = mount(ReservationsApp, { props: { ...props([]), date: '2026-12-31' } })
    await w.find('[data-test="next"]').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenLastCalledWith('/admin/api/reservations?date=2027-01-01')
  })

  it('opens a picked date and ignores a cleared one; there is no today button', async () => {
    api.get.mockResolvedValueOnce(day('2026-08-15'))
    const w = mount(ReservationsApp, { props: props() })
    const picker = w.find('[data-test="picker"]')
    await picker.setValue('')
    expect(api.get).not.toHaveBeenCalled()
    expect(picker.element.value).toBe('2026-12-13')
    await picker.setValue('2026-08-15')
    await flushPromises()
    expect(api.get).toHaveBeenLastCalledWith('/admin/api/reservations?date=2026-08-15')
    expect(w.find('[data-test="empty"]').text()).toBe('Δεν υπάρχουν κρατήσεις για αυτή την ημέρα.')
    expect(w.find('[data-test="is-today"]').exists()).toBe(false)
    expect(w.find('[data-test="daybar"]').findAll('button')).toHaveLength(3)
  })

  it('deletes on another day and stays on that day', async () => {
    api.delete.mockResolvedValue(day('2026-12-20'))
    const w = mount(ReservationsApp, { props: { ...props([row()]), date: '2026-12-20' } })
    await w.find('[data-test="delete"]').trigger('click')
    await w.find('[data-test="confirm"]').trigger('click')
    await flushPromises()
    expect(api.delete).toHaveBeenCalledWith('/admin/api/reservations/1?date=2026-12-20')
    expect(w.find('[data-test="label"]').text()).toContain('20 Δεκεμβρίου 2026')
  })

  it('keeps the row and the question open when the delete fails', async () => {
    api.delete.mockRejectedValue({ status: 500, message: 'boom' })
    const w = mount(ReservationsApp, { props: props() })
    await w.findAll('[data-test="delete"]')[0].trigger('click')
    await w.find('[data-test="confirm"]').trigger('click')
    await flushPromises()
    expect(w.findAll('[data-test="row"]')).toHaveLength(2)
    expect(w.find('[data-test="confirm"]').exists()).toBe(true)
  })

  describe('search over the whole history', () => {
    const hit = (o = {}) => row({ id: 90, name: 'Μαρία Παλιά', day: '2024-07-04', time: '21:00', telephone: '6975550199', ...o })
    const answer = (results = [hit()], o = {}) => ({ q: 'μαρια', results, total: results.length, limit: 50, ...o })
    const type = async (w, text, key = true) => {
      const input = w.find('[data-test="search"]')
      await input.setValue(text)
      if (key) await input.trigger('keydown', { key: 'Enter' })
      await flushPromises()
    }

    it('lists matches from any day in place of the day list, with their date', async () => {
      api.get.mockResolvedValue(answer([hit(), hit({ id: 91, day: '2023-08-15', time: '20:00' })]))
      const w = mount(ReservationsApp, { props: props() })
      await type(w, ' μαρια ')
      expect(api.get).toHaveBeenLastCalledWith('/admin/api/reservations/search?q=%CE%BC%CE%B1%CF%81%CE%B9%CE%B1')
      expect(new URLSearchParams(window.location.search).get('q')).toBe('μαρια')
      const rows = w.findAll('[data-test="row"]')
      expect(rows).toHaveLength(2)
      expect(rows[0].find('[data-test="when"]').text()).toBe('04/07/202421:00')
      expect(rows[0].find('[data-test="time"]').exists()).toBe(false)
      expect(w.find('[data-test="found"]').text()).toContain('2 κρατήσεις για «μαρια»')
      expect(w.find('[data-test="summary"]').exists()).toBe(false)
    })

    it('waits for a pause in the typing before asking, and ignores a one-letter query', async () => {
      vi.useFakeTimers()
      try {
        api.get.mockResolvedValue(answer())
        const w = mount(ReservationsApp, { props: props() })
        const input = w.find('[data-test="search"]')
        await input.setValue('μ')
        await input.setValue('μα')
        await input.setValue('μαρ')
        expect(api.get).not.toHaveBeenCalled()
        await vi.advanceTimersByTimeAsync(300)
        expect(api.get).toHaveBeenCalledTimes(1)
        expect(api.get.mock.calls[0][0]).toContain(encodeURIComponent('μαρ'))

        api.get.mockClear()
        await input.setValue('μ')
        await vi.advanceTimersByTimeAsync(300)
        expect(api.get).not.toHaveBeenCalled()
        expect(w.findAll('[data-test="row"]')).toHaveLength(2) // the day again
      } finally { vi.useRealTimers() }
    })

    it('says when nothing matches and when only the latest are shown', async () => {
      api.get.mockResolvedValue(answer([], { q: 'κανείς' }))
      const w = mount(ReservationsApp, { props: props() })
      await type(w, 'κανείς')
      expect(w.find('[data-test="no-match"]').text()).toContain('«κανείς»')
      api.get.mockResolvedValue(answer([hit()], { total: 120 }))
      await type(w, 'μαρια')
      expect(w.find('[data-test="found"]').text()).toContain('120 κρατήσεις')
      expect(w.find('[data-test="found"]').text()).toContain('εμφανίζονται οι 1 πιο πρόσφατες')
    })

    it('clearing, or moving to a day, brings the day list back', async () => {
      api.get.mockResolvedValue(answer())
      const w = mount(ReservationsApp, { props: props() })
      await type(w, 'μαρια')
      expect(w.findAll('[data-test="row"]')).toHaveLength(1)
      await w.find('[data-test="search-clear"]').trigger('click')
      await flushPromises()
      expect(w.find('[data-test="search"]').element.value).toBe('')
      expect(w.findAll('[data-test="row"]')).toHaveLength(2)
      expect(window.location.search).toBe('')

      await type(w, 'μαρια')
      api.get.mockResolvedValue({ ...props([row({ id: 7 })]), date: '2026-12-14' })
      await w.find('[data-test="next"]').trigger('click')
      await flushPromises()
      expect(w.find('[data-test="search"]').element.value).toBe('')
      expect(w.findAll('[data-test="row"]')).toHaveLength(1)
      expect(w.find('[data-test="time"]').exists()).toBe(true)
    })

    it('opens a result in the details drawer and deletes it, then searches again', async () => {
      api.get.mockResolvedValue(answer())
      const w = mount(ReservationsApp, { props: props(), attachTo: document.body })
      await type(w, 'μαρια')
      await w.find('[data-test="row"]').trigger('click')
      expect(document.body.querySelector('[data-test="d-date"]').textContent).toContain('4 Ιουλίου 2024')
      document.body.querySelector('[data-test="detail-delete"]').click()
      await flushPromises()
      expect(document.body.querySelector('[data-test="confirm-text"]').textContent).toContain('04/07/2024 21:00')
      api.delete.mockResolvedValue(props())
      api.get.mockResolvedValue(answer([]))
      document.body.querySelector('[data-test="confirm"]').click()
      await flushPromises()
      expect(api.delete).toHaveBeenCalledWith('/admin/api/reservations/90')
      expect(api.get).toHaveBeenLastCalledWith(expect.stringContaining('/search?q='))
      expect(w.findAll('[data-test="row"]')).toHaveLength(0)
      expect(document.body.querySelector('[data-test="detail"]')).toBeNull()
      w.unmount()
    })

    it('a page opened with ?q= searches straight away', async () => {
      window.history.replaceState(null, '', '/admin/reservations?q=6975550199')
      api.get.mockResolvedValue(answer([hit()], { q: '6975550199' }))
      const w = mount(ReservationsApp, { props: props() })
      await flushPromises()
      expect(api.get).toHaveBeenCalledWith('/admin/api/reservations/search?q=6975550199')
      expect(w.find('[data-test="search"]').element.value).toBe('6975550199')
      expect(w.findAll('[data-test="row"]')).toHaveLength(1)
    })
  })

  describe('editing a booking', () => {
    const base = () => ({ ...props([row({ customerRequests: 'παράθυρο', comments: 'vip', minors: 1 })]), tables: ['11', '12', '13'] })
    const open = async (p = base()) => {
      const w = mount(ReservationsApp, { props: p, attachTo: document.body })
      await w.find('[data-test="row"]').trigger('click')
      document.body.querySelector('[data-test="detail-edit"]').click()
      await flushPromises()
      return w
    }
    const el = (name) => document.body.querySelector(`[data-test="${name}"]`)
    const set = async (name, value) => {
      const node = el(name)
      node.value = value
      node.dispatchEvent(new Event(node.tagName === 'SELECT' ? 'change' : 'input'))
      await flushPromises()
    }

    it('opens a form filled from the booking; Save waits for a change', async () => {
      const w = await open()
      expect(el('detail')).toBeNull()
      expect(el('detail-delete')).toBeNull()
      expect([el('e-name').value, el('e-telephone').value, el('e-day').value, el('e-time').value, el('e-adults').value, el('e-minors').value,
        el('e-duration').value, el('e-status').value, el('e-requests').value, el('e-comments').value])
        .toEqual(['Μαρία', '6900000001', '2026-12-13', '20:30', '4', '1', '120', 'pending', 'παράθυρο', 'vip'])
      const chips = [...document.body.querySelectorAll('[data-test="e-table"]')]
      expect(chips.map((c) => c.textContent.trim())).toEqual(['11', '12', '13'])
      expect(chips.map((c) => c.getAttribute('aria-pressed'))).toEqual(['false', 'true', 'false'])
      expect(el('e-save').disabled).toBe(true)
      el('e-cancel').click()
      await flushPromises()
      expect(el('edit-form')).toBeNull()
      expect(el('detail')).not.toBeNull()
      expect(api.put).not.toHaveBeenCalled()
      w.unmount()
    })

    it('sends only what changed, as Athens wall time, and shows the saved booking', async () => {
      const w = await open()
      await set('e-name', ' Μαρία Κ. ')
      await set('e-time', '21:15')
      await set('e-adults', '6')
      await set('e-status', 'arrived')
      document.body.querySelectorAll('[data-test="e-table"]')[2].click()
      await flushPromises()
      const saved = row({ name: 'Μαρία Κ.', time: '21:15', adults: 6, status: 'arrived', tables: ['12', '13'], minors: 1 })
      api.put.mockResolvedValue({ ...base(), reservations: [saved] })
      expect(el('e-save').disabled).toBe(false)
      el('edit-form').dispatchEvent(new Event('submit'))
      await flushPromises()
      expect(api.put).toHaveBeenCalledWith('/admin/api/reservations/1', {
        name: 'Μαρία Κ.', dateTime: '2026-12-13T21:15', adults: 6, status: 'arrived', tables: ['12', '13'],
      })
      expect(el('edit-form')).toBeNull()
      expect(el('d-time').textContent).toContain('21:15')
      expect(w.find('[data-test="name"]').text()).toBe('Μαρία Κ.')
      expect(document.body.textContent).toContain('Η κράτηση «Μαρία Κ.» αποθηκεύτηκε')
      w.unmount()
    })

    it('keeps the form open with the server\'s refusal under the field, and blocks an empty name itself', async () => {
      const w = await open()
      await set('e-name', '')
      expect(el('e-save').disabled).toBe(true)
      expect(el('edit-form').textContent).toContain('Το όνομα είναι υποχρεωτικό')
      await set('e-name', 'Μαρία')
      document.body.querySelectorAll('[data-test="e-table"]')[0].click()
      await flushPromises()
      api.put.mockRejectedValue({ status: 422, message: 'Άγνωστο τραπέζι', fields: { tables: 'Άγνωστο ή ανενεργό τραπέζι' } })
      el('edit-form').dispatchEvent(new Event('submit'))
      await flushPromises()
      expect(api.put).toHaveBeenCalledWith('/admin/api/reservations/1', { tables: ['11', '12'] })
      expect(el('edit-form').textContent).toContain('Άγνωστο ή ανενεργό τραπέζι')
      w.unmount()
    })

    it('a closing status switches the tables off and does not send them', async () => {
      const w = await open()
      await set('e-status', 'cancelled')
      expect([...document.body.querySelectorAll('[data-test="e-table"]')].every((c) => c.disabled)).toBe(true)
      api.put.mockResolvedValue({ ...base(), reservations: [row({ status: 'cancelled', tables: [] })] })
      el('edit-form').dispatchEvent(new Event('submit'))
      await flushPromises()
      expect(api.put).toHaveBeenCalledWith('/admin/api/reservations/1', { status: 'cancelled' })
      w.unmount()
    })

    it('a booking moved to another day leaves the list and the drawer closes', async () => {
      const w = await open()
      await set('e-day', '2026-12-20')
      api.put.mockResolvedValue({ ...base(), reservations: [] })
      el('edit-form').dispatchEvent(new Event('submit'))
      await flushPromises()
      expect(api.put).toHaveBeenCalledWith('/admin/api/reservations/1', { dateTime: '2026-12-20T20:30' })
      expect(el('edit-form')).toBeNull()
      expect(el('detail')).toBeNull()
      expect(w.findAll('[data-test="row"]')).toHaveLength(0)
      w.unmount()
    })

    it('edits a search result on the day of the page and searches again', async () => {
      const hit = row({ id: 90, name: 'Παλιά', day: '2024-07-04', time: '21:00' })
      api.get.mockResolvedValue({ q: 'παλια', results: [hit], total: 1, limit: 50 })
      const w = mount(ReservationsApp, { props: base(), attachTo: document.body })
      await w.find('[data-test="search"]').setValue('παλια')
      await w.find('[data-test="search"]').trigger('keydown', { key: 'Enter' })
      await flushPromises()
      await w.find('[data-test="row"]').trigger('click')
      el('detail-edit').click()
      await flushPromises()
      await set('e-telephone', '2821011111')
      api.put.mockResolvedValue(base())
      api.get.mockResolvedValue({ q: 'παλια', results: [{ ...hit, telephone: '2821011111' }], total: 1, limit: 50 })
      el('edit-form').dispatchEvent(new Event('submit'))
      await flushPromises()
      expect(api.put).toHaveBeenCalledWith('/admin/api/reservations/90', { telephone: '2821011111' })
      expect(api.get).toHaveBeenLastCalledWith(expect.stringContaining('/search?q='))
      expect(el('d-telephone').textContent).toBe('2821011111')
      w.unmount()
    })
  })
})
