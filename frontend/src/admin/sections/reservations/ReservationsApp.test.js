import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

import { api } from '../../lib/api.js'
import ReservationsApp from './ReservationsApp.vue'

const row = (o = {}) => ({
  id: 1, time: '20:30', nextDay: false, name: 'Μαρία', telephone: '6900000001', adults: 4, minors: 0,
  tables: ['12'], status: 'pending', notes: '', ...o,
})
const props = (reservations = [row(), row({ id: 2, time: '00:30', nextDay: true, name: 'Νίκος', adults: 2, minors: 1, tables: [], status: 'cancelled', notes: 'γενέθλια' })]) =>
  ({ date: '2026-12-13', serverNow: '2026-12-13T12:00:00+02:00', reservations })

describe('ReservationsApp', () => {
  beforeEach(() => { api.get.mockReset(); api.delete.mockReset() })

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
    expect(w.find('[data-test="lede"]').text()).toContain('13 Δεκεμβρίου 2026')
  })

  it('says so when the day has no reservations', () => {
    const w = mount(ReservationsApp, { props: props([]) })
    expect(w.find('[data-test="empty"]').exists()).toBe(true)
    expect(w.find('[data-test="row"]').exists()).toBe(false)
  })

  it('offers nothing but delete on a row', () => {
    const w = mount(ReservationsApp, { props: props() })
    const first = w.findAll('[data-test="row"]')[0]
    expect(first.findAll('button')).toHaveLength(1)
    expect(first.findAll('input, select, textarea')).toHaveLength(0)
  })

  it('deletes only after the confirmation and shows the answered list', async () => {
    api.delete.mockResolvedValue({ date: '2026-12-13', serverNow: 'x', reservations: [row({ id: 2, name: 'Νίκος' })] })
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
    api.get.mockResolvedValue({ date: '2026-12-13', serverNow: 'x', reservations: [] })
    const w = mount(ReservationsApp, { props: props() })
    await w.findAll('[data-test="delete"]')[0].trigger('click')
    await w.find('[data-test="confirm"]').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenCalledWith('/admin/api/reservations')
    expect(w.find('[data-test="empty"]').exists()).toBe(true)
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
})
