import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import OptionsDialog from './OptionsDialog.vue'
import { menuFixture } from './fixtures.js'

const items = Object.fromEntries(menuFixture().flatMap((s) => s.items).map((i) => [i.id, i]))
const open = (item) => mount(OptionsDialog, { props: { item } })
const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const choice = (w, name) => w.findAll('[data-testid="options-choice"]').find((c) => c.text().includes(name))
const norm = (s) => s.replace(/\s/g, ' ')

describe('OptionsDialog', () => {
  it('disables Add until the required group has a choice, and says which', async () => {
    const w = open(items[10])
    expect(tid(w, 'options-add').attributes('disabled')).toBeDefined()
    expect(tid(w, 'options-missing').text()).toBe('Επιλέξτε: Ψωμί')
    await choice(w, 'Πίτα').trigger('click')
    expect(tid(w, 'options-add').attributes('disabled')).toBeUndefined()
    expect(tid(w, 'options-missing').exists()).toBe(false)
  })

  it('shows each group with its rule', () => {
    const w = open(items[10])
    const rules = w.findAll('[data-testid="options-rule"]').map((r) => r.text())
    expect(rules).toEqual(['Υποχρεωτικό · επιλέξτε 1', 'Προαιρετικό · έως 2'])
  })

  it('prices the line as base + chosen options, times the quantity', async () => {
    const w = open(items[10])
    await choice(w, 'Ψωμάκι').trigger('click') // +0,50
    await choice(w, 'Τζατζίκι').trigger('click') // +0,30
    expect(norm(tid(w, 'options-add').text())).toMatch(/^Προσθήκη · 7,80\s?€$/)
    await tid(w, 'options-more').trigger('click')
    expect(norm(tid(w, 'options-add').text())).toMatch(/^Προσθήκη · 15,60\s?€$/)
  })

  it('emits the flattened extras (name + price), the quantity and the note', async () => {
    const w = open(items[10])
    await choice(w, 'Ψωμάκι').trigger('click')
    await choice(w, 'Τζατζίκι').trigger('click')
    await tid(w, 'options-more').trigger('click')
    await tid(w, 'options-note').setValue('  κομμένο στη μέση ')
    await tid(w, 'options-add').trigger('click')
    expect(w.emitted('add')).toEqual([[{ quantity: 2, notes: 'κομμένο στη μέση', weight: null, extras: [{ name: 'Ψωμάκι', price: 0.5 }, { name: 'Τζατζίκι', price: 0.3 }] }]])
  })

  it('an item with only allExtras renders as one optional group and adds with no selection', async () => {
    const w = open(items[11])
    const groups = w.findAll('[data-testid="options-group"]')
    expect(groups).toHaveLength(1)
    expect(groups[0].text()).toContain('Έξτρα')
    expect(tid(w, 'options-rule').text()).toBe('Προαιρετικό · έως 2')
    expect(tid(w, 'options-add').attributes('disabled')).toBeUndefined()
    await tid(w, 'options-add').trigger('click')
    expect(w.emitted('add')[0][0]).toMatchObject({ quantity: 1, extras: [] })
  })

  it('a capped group stops taking choices at its cap', async () => {
    const w = open(items[10])
    await choice(w, 'Τζατζίκι').trigger('click')
    await choice(w, 'Μουστάρδα').trigger('click')
    await choice(w, 'Καυτερή').trigger('click')
    const on = w.findAll('[data-testid="options-choice"]').filter((c) => c.attributes('aria-pressed') === 'true').map((c) => c.text())
    expect(on).toHaveLength(2)
    expect(on.join(' ')).not.toContain('Καυτερή')
  })

  it('a per-kilo item needs a weight in grams, and prices by it', async () => {
    const w = open(items[12])
    expect(tid(w, 'options-add').attributes('disabled')).toBeDefined()
    expect(tid(w, 'options-missing').text()).toBe('Δώστε το βάρος σε γραμμάρια')
    await tid(w, 'options-weight').setValue('750')
    expect(norm(tid(w, 'options-add').text())).toMatch(/^Προσθήκη · 18,00\s?€$/)
    await tid(w, 'options-add').trigger('click')
    expect(w.emitted('add')[0][0]).toMatchObject({ weight: 750, extras: [] })
  })

  it('closes from the × and the scrim', async () => {
    const w = open(items[11])
    await tid(w, 'options-close').trigger('click')
    await tid(w, 'options-scrim').trigger('click')
    expect(w.emitted('close')).toHaveLength(2)
  })
})
