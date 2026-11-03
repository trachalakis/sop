import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import SuppliesTab from './SuppliesTab.vue'
import { catalogueFixture } from './fixtures.js'

const plain = (s) => s.replace(/ /g, ' ').replace(/\s+/g, ' ').trim()
const mountTab = (over = {}) => mount(SuppliesTab, { props: { catalogue: catalogueFixture(), ...over } })

describe('SuppliesTab (read only)', () => {
  it('lists the categories as chips and opens the first one', () => {
    const w = mountTab()
    expect(w.findAll('[data-testid="cat"]').map((n) => n.text())).toEqual(['Ψάρια', 'Λαχανικά', 'Ποτά'])
    expect(w.find('[data-testid="cat"]').attributes('aria-pressed')).toBe('true')
    expect(w.findAll('[data-testid="supply-name"]').map((n) => n.text())).toEqual(['Λαβράκι', 'Καλαμάρι'])
  })

  it('draws a supply card from the payload: unit, preferred supplier, last price, note and alternates', () => {
    const w = mountTab()
    const bass = w.find('[data-supply="1"]')
    expect(plain(bass.text())).toContain('Λαβράκι')
    expect(plain(bass.find('[data-testid="supply-supplier"]').text())).toBe('Ιχθυαγορά Χανίων')
    expect(plain(bass.find('[data-testid="supply-price"]').text())).toBe('Τελευταία τιμή 14,50 € / kg')
    expect(plain(bass.find('[data-testid="supply-note"]').text())).toBe('400–600 γρ. το ένα')
    expect(plain(bass.find('[data-testid="supply-alternates"]').text())).toBe('Χωρίς εναλλακτικούς')
    const squid = w.find('[data-supply="2"]')
    expect(plain(squid.find('[data-testid="supply-alternates"]').text())).toBe('Εναλλακτικοί: Ψαράδικο Αλέκος, Κελάρια Κρήτης')
    expect(squid.find('[data-testid="supply-note"]').exists()).toBe(false)
  })

  it('says "Χωρίς προμηθευτή" for a supply with no preferred supplier', async () => {
    const w = mountTab()
    await w.findAll('[data-testid="cat"]')[1].trigger('click')
    expect(w.findAll('[data-testid="supply-name"]').map((n) => n.text())).toEqual(['Ντομάτες', 'Κρεμμύδια'])
    expect(plain(w.find('[data-supply="4"] [data-testid="supply-supplier"]').text())).toBe('Χωρίς προμηθευτή')
  })

  it('searches every category by name, category or supplier, ignoring accents and case', async () => {
    const w = mountTab()
    await w.find('[data-testid="search"]').setValue('κελαρια')
    expect(w.findAll('[data-testid="supply-name"]').map((n) => n.text())).toEqual(['Μπίρα'])
    await w.find('[data-testid="search"]').setValue('λαχανικα')
    expect(w.findAll('[data-testid="supply-name"]').map((n) => n.text())).toEqual(['Ντομάτες', 'Κρεμμύδια'])
    await w.find('[data-testid="search"]').setValue('ξξξ')
    expect(w.findAll('[data-testid="supply-name"]')).toHaveLength(0)
    expect(w.find('[data-testid="empty"]').text()).toBe('Δεν βρέθηκε τίποτα.')
  })

  it('has no add, edit or delete control: one search box, the category chips, and nothing else', () => {
    const w = mountTab()
    expect(w.findAll('input')).toHaveLength(1)
    expect(w.find('input').attributes('type')).toBe('search')
    expect(w.findAll('button')).toHaveLength(3)
    expect(w.findAll('button').every((b) => b.attributes('data-testid') === 'cat')).toBe(true)
    expect(w.find('textarea, select, form, a').exists()).toBe(false)
    expect(plain(w.text())).toContain('Μόνο προβολή')
  })

  it('shows "Χωρίς τιμή" when the supply has no price yet', () => {
    const cat = catalogueFixture()
    cat[0].supplies[0].lastPrice = 0
    const w = mountTab({ catalogue: cat })
    expect(plain(w.find('[data-supply="1"] [data-testid="supply-price"]').text())).toBe('Χωρίς τιμή')
  })
})
