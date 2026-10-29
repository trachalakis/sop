import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import KpiRow from './KpiRow.vue'

// Every card differs from every other in label, value, delta text, tone and vs line, so a card that took another's
// line, or a tone from the wrong index, shows. The vs lines are the three populations of §1.3 in the words Task 15
// composes them from, and name their own denominators.
const kpis = [
  { label: 'Πωλήσεις', value: '€269.322,80', delta: { text: '+12%', tone: 'good' }, vs: 'όλες οι παραγγελίες' },
  { label: 'Τραπέζια', value: '108', delta: { text: '-7%', tone: 'bad' }, vs: 'παραγγελίες με τραπέζι' },
  { label: 'Μέσος όρος ανά τραπέζι', value: '€31,40', delta: null, vs: 'σε 108 τραπέζια με παραγγελία' },
  { label: 'Πωλήσεις ανά πελάτη', value: '€28,22', delta: { text: '0%', tone: 'neutral' }, vs: '93 πελάτες σε τραπέζια με φαγητό · 0,9 ανά τραπέζι' },
  { label: 'Ακυρώσεις μετά την αποστολή', value: '€412,00', delta: { text: '+3%', tone: 'bad' }, vs: '0,2% των πωλήσεων' },
]

const mountRow = (over = {}) => mount(KpiRow, { props: { kpis, ...over } })
const cards = (w) => w.findAll('[data-test="kpi"]')
const part = (card, name) => card.find(`[data-test="${name}"]`)

describe('KpiRow', () => {
  it('renders one card per KPI, in the order handed over, each carrying its label as text', () => {
    const w = mountRow()
    expect(cards(w)).toHaveLength(5)
    expect(cards(w).map((c) => part(c, 'label').text())).toEqual(kpis.map((k) => k.label))
  })

  it('is not five landmarks: a card is a figure with a label, and its name would repeat the panel of the same name', () => {
    // "Ακυρώσεις μετά την αποστολή" is both a card and a panel, and as two regions of one name they cannot be told apart.
    const w = mountRow()
    expect(w.findAll('section, [role="region"], [aria-label]')).toHaveLength(0)
  })

  it('tells the stylesheet how long each figure is, so that a long one shrinks to its card instead of breaking inside itself', () => {
    // "€269.322,80" broke as "€269.322," over "80" in a 158px box, and "€1.284,60" as "€1.284,6" over "0" on a phone.
    // jsdom has no layout, so what can be pinned is the input of the rule in components.css that sizes the figure.
    const w = mountRow()
    expect(cards(w).map((c) => part(c, 'value').attributes('style'))).toEqual(kpis.map((k) => `--kpi-chars: ${k.value.length};`))
    expect(part(cards(w)[0], 'value').attributes('style')).toBe('--kpi-chars: 11;')
  })

  it('prints each value exactly as given: the row formats nothing', () => {
    const w = mountRow()
    expect(cards(w).map((c) => part(c, 'value').text())).toEqual(['€269.322,80', '108', '€31,40', '€28,22', '€412,00'])
  })

  it('puts each card\'s own delta text and vs line on that card', () => {
    const w = mountRow()
    expect(cards(w).map((c) => part(c, 'delta').text())).toEqual(['+12%', '-7%', 'χωρίς σύγκριση', '0%', '+3%'])
    expect(cards(w).map((c) => part(c, 'vs').text())).toEqual(kpis.map((k) => k.vs))
  })

  it('names the denominator on the cards whose figure is over a different population', () => {
    const w = mountRow()
    // The guests card says guests, and per table; the per-table card says tables. The legacy page divides total sales
    // by covers and prints another number: this line is what lets the owner tell the two screens apart.
    expect(part(cards(w)[3], 'vs').text()).toContain('πελάτες')
    expect(part(cards(w)[3], 'vs').text()).toContain('ανά τραπέζι')
    expect(part(cards(w)[2], 'vs').text()).toContain('τραπέζια')
    expect(part(cards(w)[2], 'vs').text()).not.toContain('πελάτες')
  })

  it('colours the chip by the tone it is handed: good green, bad red, neutral plain', () => {
    const w = mountRow()
    const chip = (i) => part(cards(w)[i], 'delta')
    expect(chip(0).classes()).toContain('bo-chip--success')
    expect(chip(1).classes()).toContain('bo-chip--red')
    expect(chip(4).classes()).toContain('bo-chip--red')
    expect(chip(3).classes().filter((c) => c.startsWith('bo-chip--'))).toEqual([])
    expect(chip(0).classes()).not.toContain('bo-chip--red')
    expect(chip(1).classes()).not.toContain('bo-chip--success')
  })

  it('renders a null delta as the no-comparison text on a neutral chip, and still the vs line', () => {
    const w = mountRow({ kpis: [kpis[2]] })
    const delta = part(cards(w)[0], 'delta')
    expect(delta.text()).toBe('χωρίς σύγκριση')
    expect(delta.classes().filter((c) => c.startsWith('bo-chip--'))).toEqual([])
    expect(part(cards(w)[0], 'vs').text()).toBe('σε 108 τραπέζια με παραγγελία')
  })

  it('renders no card for no KPIs', () => {
    expect(cards(mountRow({ kpis: [] }))).toHaveLength(0)
  })

  describe('note', () => {
    const note = 'Πωλήσεις ανά πελάτη: οι πωλήσεις των τραπεζιών με φαγητό διά τους πελάτες τους.'

    it('renders the note verbatim as a visible line under the grid, not inside any card', () => {
      const w = mountRow({ note })
      const line = w.find('[data-test="note"]')
      expect(line.text()).toBe(note)
      expect(line.element.tagName).toBe('P')
      expect(line.attributes('title')).toBeUndefined()
      expect(cards(w).some((c) => c.find('[data-test="note"]').exists())).toBe(false)
      expect(w.find('.bo-kpis [data-test="note"]').exists()).toBe(false)
    })

    it('leaves the cards exactly as they were, with or without a note', () => {
      const texts = (w) => cards(w).map((c) => c.text())
      expect(texts(mountRow({ note }))).toEqual(texts(mountRow()))
      expect(cards(mountRow({ note }))).toHaveLength(5)
    })

    it.each([[undefined], ['']])('renders nothing for an absent note (%j)', (value) => {
      const w = mountRow(value === undefined ? {} : { note: value })
      expect(w.find('[data-test="note"]').exists()).toBe(false)
    })
  })
})
