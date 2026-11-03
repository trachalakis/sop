import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import PickPanel from './PickPanel.vue'
import { catalogueFixture } from './fixtures.js'

const mountPanel = (over = {}) =>
  mount(PickPanel, { props: { catalogue: catalogueFixture(), quantities: {}, count: 0, layout: 'phone', ...over } })
const names = (w) => w.findAll('[data-testid="pick-name"]').map((n) => n.text())

describe('PickPanel', () => {
  it('opens on the first category and lists only its supplies', () => {
    const w = mountPanel()
    expect(w.findAll('[data-testid="cat"]').map((c) => c.text())).toEqual(['Ψάρια', 'Λαχανικά', 'Ποτά'])
    expect(w.find('[data-testid="cat"][aria-pressed="true"]').text()).toBe('Ψάρια')
    expect(names(w)).toEqual(['Λαβράκι', 'Καλαμάρι'])
  })

  it('switches category', async () => {
    const w = mountPanel()
    await w.findAll('[data-testid="cat"]')[1].trigger('click')
    expect(names(w)).toEqual(['Ντομάτες', 'Κρεμμύδια'])
    expect(w.find('[data-testid="cat"][aria-pressed="true"]').text()).toBe('Λαχανικά')
  })

  it('shows the preferred supplier under each name, or says there is none', async () => {
    const w = mountPanel()
    expect(w.find('[data-supply="1"] .sh-row__sub').text()).toBe('Ιχθυαγορά Χανίων')
    await w.findAll('[data-testid="cat"]')[1].trigger('click')
    expect(w.find('[data-supply="4"] .sh-row__sub').text()).toBe('Χωρίς προμηθευτή')
  })

  it('searches every category at once, ignoring accents, case and the final sigma', async () => {
    const w = mountPanel()
    await w.find('[data-testid="search"]').setValue('ΝΤΟΜΑΤΕΣ')
    expect(names(w)).toEqual(['Ντομάτες'])
    await w.find('[data-testid="search"]').setValue('λαβρακι')
    expect(names(w)).toEqual(['Λαβράκι'])
    // category name and supplier name are searched too; the row then names its category
    await w.find('[data-testid="search"]').setValue('κελαρια')
    expect(names(w)).toEqual(['Μπίρα'])
    expect(w.find('[data-supply="5"] .sh-row__sub').text()).toBe('Κελάρια Κρήτης · Ποτά')
    expect(w.find('[data-testid="cat"][aria-pressed="true"]').exists()).toBe(false)
  })

  it('says so when nothing matches', async () => {
    const w = mountPanel()
    await w.find('[data-testid="search"]').setValue('ξζψ')
    expect(w.find('[data-testid="pick-empty"]').text()).toBe('Δεν βρέθηκε τίποτα.')
  })

  it('adds a supply at quantity 1 with the plus button', async () => {
    const w = mountPanel()
    await w.find('[data-supply="1"] [data-testid="add"]').trigger('click')
    expect(w.emitted('set')).toEqual([[1, 1]])
  })

  it('also adds one when the name is tapped', async () => {
    const w = mountPanel()
    await w.find('[data-supply="2"] [data-testid="pick-name-button"]').trigger('click')
    expect(w.emitted('set')).toEqual([[2, 1]])
  })

  it('shows the quantity in the list with its unit, and steps it by one', async () => {
    const w = mountPanel({ quantities: { 1: 6, 2: 1.5 } })
    expect(w.find('[data-supply="1"] [data-testid="qty"]').text()).toBe('6 kg')
    expect(w.find('[data-supply="2"] [data-testid="qty"]').text()).toBe('1,5 kg')
    await w.find('[data-supply="1"] [aria-label="Περισσότερα"]').trigger('click')
    await w.find('[data-supply="1"] [aria-label="Λιγότερα"]').trigger('click')
    expect(w.emitted('set')).toEqual([[1, 7], [1, 5]])
  })

  it('emits 0 when "less" is pressed at quantity 1, which removes the item', async () => {
    const w = mountPanel({ quantities: { 1: 1 } })
    await w.find('[data-supply="1"] [aria-label="Λιγότερα"]').trigger('click')
    expect(w.emitted('set')).toEqual([[1, 0]])
  })

  it('emits a value at or below 0 for a fraction taken below one (the list removes it)', async () => {
    const w = mountPanel({ quantities: { 1: 0.5 } })
    await w.find('[data-supply="1"] [aria-label="Λιγότερα"]').trigger('click')
    expect(w.emitted('set')[0][1]).toBeLessThanOrEqual(0)
  })

  it('does not show the add controls as a stepper for a supply that is not in the list', () => {
    const w = mountPanel({ quantities: { 1: 3 } })
    expect(w.find('[data-supply="1"] [data-testid="qty"]').exists()).toBe(true)
    expect(w.find('[data-supply="2"] [data-testid="qty"]').exists()).toBe(false)
    expect(w.find('[data-supply="2"] [data-testid="add"]').exists()).toBe(true)
  })

  it('phone layout has a header with a back button and a Done footer; wide layout has neither', async () => {
    const phone = mountPanel({ count: 3 })
    expect(phone.find('h1').text()).toBe('Προσθήκη προϊόντων')
    expect(phone.find('[data-testid="pick-count"]').text()).toBe('3 προϊόντα στη λίστα')
    expect(phone.find('[data-testid="done"]').text()).toBe('Τέλος · 3 προϊόντα στη λίστα')
    await phone.find('[data-testid="done"]').trigger('click')
    await phone.find('[data-testid="back"]').trigger('click')
    expect(phone.emitted('done')).toHaveLength(2)

    const wide = mountPanel({ layout: 'wide' })
    expect(wide.find('h1').exists()).toBe(false)
    expect(wide.find('[data-testid="done"]').exists()).toBe(false)
    expect(wide.find('[data-testid="back"]').exists()).toBe(false)
  })

  it('says "1 προϊόν" for a single item', () => {
    expect(mountPanel({ count: 1 }).find('[data-testid="pick-count"]').text()).toBe('1 προϊόν στη λίστα')
  })
})
