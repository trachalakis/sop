import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import MenuPicker from './MenuPicker.vue'
import { menuFixture } from './fixtures.js'

const open = (props = {}) => mount(MenuPicker, { props: { sections: menuFixture(), ...props } })
const rows = (w) => w.findAll('[data-testid="menu-row"]')
const rowOf = (w, name) => rows(w).find((r) => r.text().includes(name))

describe('MenuPicker', () => {
  it('lists the first category and switches by pill', async () => {
    const w = open()
    expect(rows(w).map((r) => r.find('.to-row__name').text())).toEqual(['Γύρος χοιρινός', 'Σουβλάκι καλαμάκι', 'Τσιπούρα'])
    await w.findAll('[data-testid="category"]')[1].trigger('click')
    expect(rows(w).map((r) => r.find('.to-row__name').text())).toEqual(['Cola', 'Νερό'])
  })

  it('the + adds an item that can be added bare', async () => {
    const w = open()
    await rowOf(w, 'Σουβλάκι').find('[data-testid="row-add"]').trigger('click')
    expect(w.emitted('add')[0][0].id).toBe(11)
  })

  it('the + of an item with a required group, or a price per kilo, opens the options instead', async () => {
    const w = open()
    await rowOf(w, 'Γύρος').find('[data-testid="row-add"]').trigger('click')
    await rowOf(w, 'Τσιπούρα').find('[data-testid="row-add"]').trigger('click')
    expect(w.emitted('add')).toBeUndefined()
    expect(w.emitted('options').map((e) => e[0].id)).toEqual([10, 12])
  })

  it('the pencil appears only for an item with options and opens them', async () => {
    const w = open()
    expect(rowOf(w, 'Σουβλάκι').find('[data-testid="row-options"]').exists()).toBe(true)
    await w.findAll('[data-testid="category"]')[1].trigger('click')
    expect(rowOf(w, 'Cola').find('[data-testid="row-options"]').exists()).toBe(false)
  })

  it('shows a stepper with the quantity once an item is in the order', async () => {
    const w = open({ quantities: { 11: 3 } })
    const row = rowOf(w, 'Σουβλάκι')
    expect(row.find('[data-testid="row-qty"]').text()).toBe('3')
    expect(row.find('[data-testid="row-add"]').exists()).toBe(false)
    await row.find('[data-testid="row-more"]').trigger('click')
    await row.find('[data-testid="row-less"]').trigger('click')
    expect(w.emitted('more')[0][0].id).toBe(11)
    expect(w.emitted('less')[0][0].id).toBe(11)
  })

  it('a sold-out item cannot be added and says so', async () => {
    const w = open()
    await w.findAll('[data-testid="category"]')[1].trigger('click')
    const row = rowOf(w, 'Νερό')
    expect(row.text()).toContain('Εξαντλήθηκε')
    expect(row.find('[data-testid="row-add"]').attributes('disabled')).toBeDefined()
    expect(row.find('[data-testid="row-main"]').attributes('disabled')).toBeDefined()
  })
})
