import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import SupplierGroup from './SupplierGroup.vue'
import { groupsFixture } from './fixtures.js'

const plain = (s) => s.replace(/ /g, ' ').replace(/\s+/g, ' ').trim()
const mountGroup = (group) => mount(SupplierGroup, { props: { group } })
const [fish, produce, nobody] = groupsFixture()

describe('SupplierGroup', () => {
  it('shows the supplier, the delivery hint, the item count and the estimate', () => {
    const w = mountGroup(fish)
    expect(w.find('[data-testid="group-name"]').text()).toBe('Ιχθυαγορά Χανίων')
    expect(w.find('[data-testid="group-delivery"]').text()).toBe('Παραδίδει Πέμπτη 05/11')
    expect(plain(w.find('[data-testid="group-sub"]').text())).toBe('1 προϊόν · ~87 €')
    expect(w.find('[data-testid="group-delivery"]').classes()).toContain('sh-delivery--delivers')
  })

  it('says so when the supplier does not deliver that day', () => {
    const w = mountGroup(produce)
    expect(w.find('[data-testid="group-delivery"]').text()).toBe('Δεν παραδίδει Πέμπτη · παραδίδει: Δευτέρα, Τετάρτη')
    expect(w.find('[data-testid="group-delivery"]').classes()).toContain('sh-delivery--closed')
  })

  it('shows the "No supplier" group with its own copy, and no empty delivery line', () => {
    const w = mountGroup(nobody)
    expect(w.find('[data-testid="group-name"]').text()).toBe('Χωρίς προμηθευτή')
    expect(w.find('[data-testid="group-delivery"]').text()).toBe('Δεν έχει οριστεί προμηθευτής — ορίστε έναν στα Προϊόντα')
    expect(w.find('[data-testid="group-delivery"]').classes()).toContain('sh-delivery--none')
  })

  it('lists each item with its unit, quantity and note (or last price)', () => {
    const w = mountGroup(fish)
    const row = w.find('[data-supply="1"]')
    expect(row.text()).toContain('Λαβράκι')
    expect(row.text()).toContain('400–600 γρ. το ένα')
    expect(row.find('input').element.value).toBe('6')
    expect(row.find('.sh-stepper__unit').text()).toBe('kg')
    const second = mountGroup(produce).find('[data-supply="3"]')
    expect(plain(second.find('.sh-row__sub').text())).toBe('1,80 € / kg')
  })

  it('sets a quantity from the stepper, one step at a time', async () => {
    const w = mountGroup(fish)
    await w.find('[data-supply="1"] [aria-label="Περισσότερα"]').trigger('click')
    await w.find('[data-supply="1"] [aria-label="Λιγότερα"]').trigger('click')
    expect(w.emitted('set')).toEqual([[1, 7], [1, 5]])
  })

  it('removes an item at quantity 1 by emitting 0 from "less"', async () => {
    const w = mountGroup(nobody)
    // 2 -> 1, then 1 -> 0
    const one = mountGroup({ ...nobody, items: [{ ...nobody.items[0], quantity: 1 }] })
    await one.find('[aria-label="Λιγότερα"]').trigger('click')
    expect(one.emitted('set')).toEqual([[4, 0]])
    expect(w.emitted('set')).toBeUndefined()
  })

  it('accepts a typed fraction with a comma, and ignores a typed word', async () => {
    const w = mountGroup(fish)
    const input = w.find('[data-supply="1"] input')
    await input.setValue('1,5')
    expect(w.emitted('set')).toEqual([[1, 1.5]])
    await input.setValue('πολλά')
    expect(w.emitted('set')).toHaveLength(1)
    expect(input.element.value).toBe('6')
  })

  it('removes an item with the × button', async () => {
    const w = mountGroup(fish)
    await w.find('[data-supply="1"] [data-testid="remove"]').trigger('click')
    expect(w.emitted('remove')).toEqual([[1]])
  })

  it('shows a fraction with a decimal comma', () => {
    const w = mountGroup({ ...fish, items: [{ ...fish.items[0], quantity: 2.5 }] })
    expect(w.find('[data-supply="1"] input').element.value).toBe('2,5')
  })
})
