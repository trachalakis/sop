import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import StaffToday from './StaffToday.vue'
import { payload, emptyPayload } from './fixtures.js'

describe('StaffToday', () => {
  it('renders the three figures, the wage share from the payload, and who is on shift', () => {
    const w = mount(StaffToday, { props: { staff: payload().staff } })
    expect(w.find('[data-test="on-now"]').text()).toBe('3')
    expect(w.find('[data-test="hours"]').text()).toBe('34ω 10λ')
    expect(w.find('[data-test="wage"]').text()).toBe('€268')
    expect(w.find('[data-test="share"]').text()).toBe('21% των πωλήσεων σήμερα')
    expect(w.findAll('[data-test="person"]').map((p) => p.text())).toEqual(['Μαρία', 'Κώστας', 'Ελένη'])
  })

  it('links to who is working', () => {
    const w = mount(StaffToday, { props: { staff: payload().staff } })
    expect(w.find('[data-test="attendance"]').attributes('href')).toBe('/admin/attendance')
  })

  it('has an empty state when nobody is in', () => {
    const w = mount(StaffToday, { props: { staff: emptyPayload().staff } })
    expect(w.findAll('[data-test="person"]')).toHaveLength(0)
    expect(w.find('[data-test="empty"]').text()).toBe('Κανείς δεν είναι σε βάρδια τώρα.')
    expect(w.find('[data-test="hours"]').text()).toBe('0ω 00λ')
    expect(w.find('[data-test="share"]').text()).toBe('0% των πωλήσεων σήμερα')
  })
})
