import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import TablesApp from './TablesApp.vue'

const tables = () => [
  { id: 1, name: 'Τραπέζι 1', isActive: true, position: 1 },
  { id: 2, name: 'Τραπέζι 2', isActive: false, position: 2 },
  { id: 5, name: 'Μπαρ', isActive: true, position: 3 },
]

function mountApp(props = { tables: tables() }) {
  return mount(TablesApp, { props, attachTo: document.body })
}

describe('TablesApp', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    window.history.replaceState(null, '', '/admin/tables')
  })

  it('renders rows, summary and the empty card', () => {
    const w = mountApp()
    expect(w.findAll('.bo-table__row')).toHaveLength(3)
    expect(w.find('.bo-header__summary').text()).toBe('3 τραπέζια · 1 κρυφά')
    expect(w.findAll('.bo-table__row')[1].classes()).toContain('is-faded')
    expect(w.find('.bo-card--dashed').text()).toContain('Επιλέξτε ένα τραπέζι')
  })

  it('selects from the url, edits the name and saves', async () => {
    window.history.replaceState(null, '', '/admin/tables?table=5')
    api.put.mockResolvedValue({ table: { id: 5, name: 'Μπαρ 2', isActive: true, position: 3 } })
    const w = mountApp()
    expect(w.findAll('.bo-table__row')[2].classes()).toContain('is-selected')

    const input = w.find('[data-test="name"]')
    expect(input.element.value).toBe('Μπαρ')
    const save = w.find('[data-test="save"]')
    expect(save.attributes('disabled')).toBeDefined()

    await input.setValue('Μπαρ 2')
    expect(save.attributes('disabled')).toBeUndefined()
    await save.trigger('click')
    await flushPromises()

    expect(api.put).toHaveBeenCalledWith('/admin/api/tables/5', { name: 'Μπαρ 2' })
    expect(w.findAll('.bo-table__row')[2].text()).toContain('Μπαρ 2')
    expect(w.find('.bo-toast').text()).toBe('Αποθηκεύτηκε · Μπαρ 2')
  })

  it('shows the server field error on a duplicate name', async () => {
    api.put.mockRejectedValue(new ApiError(409, 'conflict', 'Υπάρχει ήδη', { name: 'Υπάρχει ήδη τραπέζι με αυτό το όνομα' }))
    const w = mountApp()
    await w.findAll('.bo-table__row')[0].trigger('click')
    await w.find('[data-test="name"]').setValue('Μπαρ')
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(w.find('.bo-field.is-error .bo-field__hint').text()).toBe('Υπάρχει ήδη τραπέζι με αυτό το όνομα')
  })

  it('toggles the switch in the list immediately', async () => {
    api.put.mockResolvedValue({ table: { id: 2, name: 'Τραπέζι 2', isActive: true, position: 2 } })
    const w = mountApp()
    await w.findAll('.bo-table__row')[1].find('.bo-switch').trigger('click')
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/admin/api/tables/2', { isActive: true })
    expect(w.findAll('.bo-table__row')[1].classes()).not.toContain('is-faded')
    expect(w.find('.bo-toast').text()).toBe('Ορατό · Τραπέζι 2')
  })

  it('reorders with the arrows and restores on failure', async () => {
    api.put.mockResolvedValueOnce(null)
    const w = mountApp()
    await w.findAll('.bo-table__row')[1].find('.bo-reorder__btn').trigger('click') // ▲ on row 2
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/admin/api/tables/order', { ids: [2, 1, 5] })
    expect(w.findAll('.bo-table__row')[0].text()).toContain('Τραπέζι 2')

    api.put.mockRejectedValueOnce(new ApiError(500, 'error', 'Σφάλμα'))
    await w.findAll('.bo-table__row')[0].findAll('.bo-reorder__btn')[1].trigger('click') // ▼ on first row
    await flushPromises()
    expect(w.findAll('.bo-table__row')[0].text()).toContain('Τραπέζι 2')
    expect(w.find('.bo-toast').text()).toBe('Σφάλμα')
    expect(api.put).toHaveBeenLastCalledWith('/admin/api/tables/order', { ids: [1, 2, 5] })
    expect(w.findAll('.bo-table__row')[1].text()).toContain('Τραπέζι 1')
  })

  it('adds a table named after the highest number, selects it and focuses the name', async () => {
    api.post.mockResolvedValue({ table: { id: 9, name: 'Τραπέζι 3', isActive: true, position: 4 } })
    const w = mountApp()
    await w.find('[data-test="add"]').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/admin/api/tables', { name: 'Τραπέζι 3', isActive: true })
    expect(w.findAll('.bo-table__row')).toHaveLength(4)
    expect(w.findAll('.bo-table__row')[3].classes()).toContain('is-selected')
    expect(window.location.search).toBe('?table=9')
    expect(document.activeElement).toBe(w.find('[data-test="name"]').element)
  })

  it('deletes after the inline confirm and clears the selection and url (Review Focus 4)', async () => {
    window.history.replaceState(null, '', '/admin/tables?table=1')
    api.delete.mockResolvedValue(null)
    const w = mountApp()
    await w.find('[data-test="delete"]').trigger('click')
    expect(w.find('.bo-confirm__title').text()).toBe('Διαγραφή «Τραπέζι 1»;')
    await w.find('.bo-confirm .bo-btn--danger').trigger('click')
    await flushPromises()
    expect(api.delete).toHaveBeenCalledWith('/admin/api/tables/1')
    expect(w.findAll('.bo-table__row')).toHaveLength(2)
    expect(w.find('.bo-card--dashed').exists()).toBe(true)
    expect(window.location.search).toBe('')
  })

  it('shows the 409 message in place of the confirm box', async () => {
    api.delete.mockRejectedValue(new ApiError(409, 'conflict', 'Το τραπέζι χρησιμοποιείται σε παραγγελίες'))
    const w = mountApp()
    await w.findAll('.bo-table__row')[0].trigger('click')
    await w.find('[data-test="delete"]').trigger('click')
    await w.find('.bo-confirm .bo-btn--danger').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="delete-blocked"]').text()).toContain('χρησιμοποιείται σε παραγγελίες')
    expect(w.findAll('.bo-table__row')).toHaveLength(3)
  })
})
