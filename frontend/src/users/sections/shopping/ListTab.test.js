import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import ListTab from './ListTab.vue'
import { groupsFixture } from './fixtures.js'

const plain = (s) => s.replace(/ /g, ' ').replace(/\s+/g, ' ').trim()
const base = () => ({
  dateLabel: 'Πέμπτη 5 Νοεμβρίου',
  relative: 'today',
  groups: groupsFixture(),
  itemCount: 3,
  supplierCount: 3,
  estimateTotal: 103.2,
  note: 'Μεγάλο τραπέζι το Σάββατο',
  layout: 'phone',
})
const mountTab = (over = {}) => mount(ListTab, { props: { ...base(), ...over } })

describe('ListTab', () => {
  it('heads the list with the date from the payload, the relative word, counts and the estimate', () => {
    const w = mountTab()
    expect(plain(w.find('h2').text())).toBe('Σήμερα · Πέμπτη 5 Νοεμβρίου')
    expect(plain(w.find('[data-testid="totals"]').text())).toBe('3 προϊόντα · 3 προμηθευτές · ~103 € με τις τελευταίες τιμές')
  })

  it('says "Αύριο" after the rollover', () => {
    expect(plain(mountTab({ relative: 'tomorrow', dateLabel: 'Παρασκευή 6 Νοεμβρίου' }).find('h2').text())).toBe('Αύριο · Παρασκευή 6 Νοεμβρίου')
  })

  it('uses the singular for one item and one supplier, and drops the estimate when it is nothing', () => {
    const w = mountTab({ itemCount: 1, supplierCount: 1, estimateTotal: 0 })
    expect(plain(w.find('[data-testid="totals"]').text())).toBe('1 προϊόν · 1 προμηθευτής')
  })

  it('renders one group per supplier, the "No supplier" group last', () => {
    const w = mountTab()
    expect(w.findAll('[data-testid="group-name"]').map((n) => n.text())).toEqual(['Ιχθυαγορά Χανίων', 'Λαχαναγορά Χανίων', 'Χωρίς προμηθευτή'])
  })

  it('passes a quantity change and a removal up with the supply id', async () => {
    const w = mountTab()
    await w.find('[data-supply="1"] [aria-label="Περισσότερα"]').trigger('click')
    await w.find('[data-supply="3"] [data-testid="remove"]').trigger('click')
    expect(w.emitted('set')).toEqual([[1, 7]])
    expect(w.emitted('remove')).toEqual([[3]])
  })

  it('shows the list note and reports typing', async () => {
    const w = mountTab()
    const input = w.find('[data-testid="note"]')
    expect(input.element.value).toBe('Μεγάλο τραπέζι το Σάββατο')
    expect(input.attributes('placeholder')).toBe('Σημείωση για τη λίστα')
    await input.setValue('Και κρασί')
    expect(w.emitted('note')).toEqual([['Και κρασί']])
  })

  it('shows an empty state with the phone wording, and the wide wording', () => {
    const phone = mountTab({ groups: [], itemCount: 0, supplierCount: 0, estimateTotal: 0 })
    expect(phone.find('[data-testid="empty"]').text()).toBe('Η λίστα είναι άδεια. Πατήστε «Προσθήκη προϊόντων».')
    const wide = mountTab({ groups: [], itemCount: 0, supplierCount: 0, estimateTotal: 0, layout: 'wide' })
    expect(wide.find('[data-testid="empty"]').text()).toBe('Διαλέξτε προϊόντα αριστερά — εμφανίζονται εδώ ομαδοποιημένα ανά προμηθευτή.')
  })

  it('offers the pick button on the phone only', async () => {
    const phone = mountTab()
    await phone.find('[data-testid="open-pick"]').trigger('click')
    expect(phone.emitted('pick')).toHaveLength(1)
    expect(mountTab({ layout: 'wide' }).find('[data-testid="open-pick"]').exists()).toBe(false)
  })
})
