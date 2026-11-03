import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import SuppliersTab from './SuppliersTab.vue'
import { suppliersFixture } from './fixtures.js'

const plain = (s) => s.replace(/ /g, ' ').replace(/\s+/g, ' ').trim()
const mountTab = (over = {}) => mount(SuppliersTab, { props: { suppliers: suppliersFixture(), ...over } })

describe('SuppliersTab (read only)', () => {
  it('draws one card per supplier, in the payload\'s order', () => {
    const w = mountTab()
    expect(w.findAll('[data-testid="supplier-name"]').map((n) => n.text())).toEqual(['Ιχθυαγορά Χανίων', 'Λαχαναγορά Χανίων', 'Κελάρια Κρήτης'])
  })

  it('shows contact, phone, email, delivery days, note and the preferred count', () => {
    const w = mountTab()
    const card = w.find('[data-supplier="10"]')
    expect(plain(card.find('[data-testid="supplier-contact"]').text())).toBe('Νίκος Παπαδάκης')
    expect(plain(card.find('[data-testid="supplier-phone"]').text())).toBe('28210 11111')
    expect(card.find('[data-testid="supplier-phone"]').attributes('href')).toBe('tel:2821011111')
    expect(plain(card.find('[data-testid="supplier-email"]').text())).toBe('psaria@example.gr')
    expect(plain(card.find('[data-testid="supplier-days"]').text())).toBe('Παραδίδει: Δευτέρα, Τετάρτη')
    expect(plain(card.find('[data-testid="supplier-note"]').text())).toBe('Παραγγελία πριν τις 10:00')
    expect(plain(card.find('[data-testid="supplier-preferred"]').text())).toBe('Προτιμώμενος για 2 προϊόντα')
  })

  it('says "we collect" when there are no delivery days, and omits what is empty or null', () => {
    const card = mountTab().find('[data-supplier="11"]')
    expect(plain(card.find('[data-testid="supplier-days"]').text())).toBe('Χωρίς παράδοση · παραλαβή από εμάς')
    expect(card.find('[data-testid="supplier-contact"]').exists()).toBe(false)
    expect(card.find('[data-testid="supplier-email"]').exists()).toBe(false)
    expect(card.find('[data-testid="supplier-note"]').exists()).toBe(false)
    expect(plain(card.find('[data-testid="supplier-preferred"]').text())).toBe('Προτιμώμενος για 1 προϊόν')
  })

  it('names a supplier that is preferred for nothing', () => {
    const card = mountTab().find('[data-supplier="12"]')
    expect(plain(card.find('[data-testid="supplier-preferred"]').text())).toBe('Δεν είναι προτιμώμενος για κανένα προϊόν')
    expect(card.find('[data-testid="supplier-phone"]').exists()).toBe(false)
    expect(plain(card.find('[data-testid="supplier-days"]').text())).toBe('Παραδίδει: Τρίτη, Πέμπτη, Παρασκευή')
  })

  it('has no add, edit or delete control at all', () => {
    const w = mountTab()
    expect(w.find('button, input, textarea, select, form').exists()).toBe(false)
    expect(plain(w.text())).toContain('Μόνο προβολή')
  })

  it('says so when there are no suppliers', () => {
    expect(mountTab({ suppliers: [] }).find('[data-testid="empty"]').text()).toBe('Δεν υπάρχουν προμηθευτές.')
  })
})
