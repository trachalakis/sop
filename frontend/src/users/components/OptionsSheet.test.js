import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import OptionsSheet from './OptionsSheet.vue'
import { menuFixture } from '../sections/orders/fixtures.js'
import { indexMenu } from '../lib/orderLines.js'

const idx = indexMenu(menuFixture())
const item = (id) => idx.get(id).item
const open = (id, extra = {}) => mount(OptionsSheet, { props: { item: item(id), sectionName: 'Σχάρα', round: 3, family: 1, ...extra } })
const nb = (s) => s.replace(/\u00a0/g, ' ')
const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const groupsOf = (w) => w.findAll('[data-testid="opt-group"]')
const choicesIn = (g) => g.findAll('[data-testid="opt-choice"] input')

describe('OptionsSheet', () => {
  it('header: kicker, name, price · description', () => {
    const w = open(601, { family: 2 })
    expect(nb(tid(w, 'opt-kicker').text())).toBe('Σχάρα · Γύρος 3 · χρεώνεται στην B')
    expect(nb(w.find('h2').text())).toBe('Μπιφτέκι')
    expect(nb(tid(w, 'opt-sub').text())).toBe('12,50 € · Με πατάτες')
    expect(nb(open(601, { mode: 'edit' }).find('[data-testid="opt-kicker"]').text())).toBe('Αλλαγή · Γύρος 3 · χρεώνεται στην A')
  })

  it('tags: required pick 1 → done; optional; a single-pick required group is radios', async () => {
    const w = open(601)
    const tags = () => w.findAll('[data-testid="opt-tag"]').map((x) => x.text())
    expect(tags()).toEqual(['Υποχρεωτικό · διαλέξτε 1', 'Υποχρεωτικό · διαλέξτε 1', 'Προαιρετικό'])
    const [cook] = groupsOf(w)
    expect(choicesIn(cook).map((i) => i.attributes('type'))).toEqual(['radio', 'radio'])
    expect(choicesIn(groupsOf(w)[1]).map((i) => i.attributes('type'))).toEqual(['checkbox', 'checkbox', 'checkbox'])
    await choicesIn(cook)[0].trigger('change')
    await choicesIn(cook)[1].trigger('change')
    expect(choicesIn(cook).map((i) => i.element.checked)).toEqual([false, true])
    expect(tags()[0]).toBe('Έτοιμο')
  })

  it('"up to N": a group at its max disables its unchecked choices', async () => {
    const w = open(601)
    const side = groupsOf(w)[1] // required, max 2 of 3
    await choicesIn(side)[0].trigger('change')
    await choicesIn(side)[1].trigger('change')
    expect(choicesIn(side).map((i) => i.attributes('disabled') !== undefined)).toEqual([false, false, true])
    const extra = groupsOf(w)[2] // optional, max 1 of 2
    await choicesIn(extra)[0].trigger('change')
    expect(choicesIn(extra)[1].attributes('disabled')).toBeDefined()
  })

  it('"Optional · up to N" only when the limit is below the choice count; the loose group is «Έξτρα»', () => {
    const fish = open(602)
    expect(fish.findAll('[data-testid="opt-tag"]').map((x) => x.text())).toEqual(['Προαιρετικό'])
    const salad = open(502)
    expect(nb(salad.find('.ord-optgroup__title').text())).toBe('Έξτρα')
  })

  it('Save copy: each blocked state says why; then add N · total', async () => {
    const w = open(601)
    const save = () => tid(w, 'opt-save')
    expect(nb(save().text())).toBe('Διαλέξτε ψήσιμο για προσθήκη')
    expect(save().attributes('disabled')).toBeDefined()
    await choicesIn(groupsOf(w)[0])[0].trigger('change')
    expect(nb(save().text())).toBe('Διαλέξτε συνοδευτικό για προσθήκη')
    await choicesIn(groupsOf(w)[1])[2].trigger('change') // salad +1.00
    await tid(w, 'opt-more').trigger('click')
    expect(nb(save().text())).toBe('Προσθήκη 2 · 27,00 €')
    expect(save().attributes('disabled')).toBeUndefined()
  })

  it('edit mode: "to save" and "Save changes"', () => {
    const w = open(601, { mode: 'edit', initial: { quantity: 1, hold: false, note: '', weight: null, choiceIds: [41] } })
    expect(nb(tid(w, 'opt-save').text())).toBe('Διαλέξτε συνοδευτικό για αποθήκευση')
    const done = open(601, { mode: 'edit', initial: { quantity: 1, hold: true, note: 'x', weight: null, choiceIds: [41, 51] } })
    expect(nb(done.find('[data-testid="opt-save"]').text())).toBe('Αποθήκευση αλλαγών · 12,50 €')
    expect(done.find('[data-testid="opt-hold"]').attributes('aria-pressed')).toBe('true')
  })

  it('the grams field only for a kg item; it blocks Save until valid', async () => {
    expect(tid(open(601), 'opt-weight').exists()).toBe(false)
    const w = open(602)
    expect(nb(tid(w, 'opt-sub').text())).toBe('30,00 €/κιλό')
    expect(nb(tid(w, 'opt-save').text())).toBe('Συμπληρώστε το βάρος για προσθήκη')
    await tid(w, 'opt-weight').setValue('20')
    expect(tid(w, 'opt-save').attributes('disabled')).toBeDefined()
    await tid(w, 'opt-weight').setValue('350')
    expect(nb(tid(w, 'opt-save').text())).toBe('Προσθήκη 1 · 10,50 €')
  })

  it('saves what was chosen, ids as the menu had them', async () => {
    const w = open(602)
    await tid(w, 'opt-weight').setValue('350')
    await choicesIn(groupsOf(w)[0])[1].trigger('change')
    await tid(w, 'opt-hold').trigger('click')
    await tid(w, 'opt-note').setValue('  καθαρισμένη ')
    await tid(w, 'opt-save').trigger('click')
    expect(w.emitted('save')[0][0]).toEqual({ quantity: 1, hold: true, note: 'καθαρισμένη', weight: 350, choiceIds: [72] })
  })

  it('quantity 1..99; close emits close', async () => {
    const w = open(502)
    expect(tid(w, 'opt-less').attributes('disabled')).toBeDefined()
    await tid(w, 'opt-close').trigger('click')
    expect(w.emitted('close')).toHaveLength(1)
    const many = open(502, { mode: 'edit', initial: { quantity: 99, hold: false, note: '', weight: null, choiceIds: [] } })
    expect(many.find('[data-testid="opt-more"]').attributes('disabled')).toBeDefined()
  })

  it('My orders: its own kicker, no kitchen timing, and hold is always emitted false', async () => {
    const w = mount(OptionsSheet, { props: { item: item(602), sectionName: 'Φαγητό', kicker: 'Φαγητό', timing: false } })
    expect(tid(w, 'opt-kicker').text()).toBe('Φαγητό')
    expect(tid(w, 'opt-timing').exists()).toBe(false)
    expect(tid(w, 'opt-hold').exists()).toBe(false)
    await tid(w, 'opt-weight').setValue('350')
    await tid(w, 'opt-save').trigger('click')
    expect(w.emitted('save')[0][0]).toEqual({ quantity: 1, hold: false, note: '', weight: 350, choiceIds: [] })
    const edit = mount(OptionsSheet, { props: { item: item(602), kicker: 'Φαγητό', timing: false, mode: 'edit', initial: { quantity: 2, hold: true, note: '', weight: 400, choiceIds: [] } } })
    expect(edit.find('[data-testid="opt-kicker"]').text()).toBe('Φαγητό')
    await edit.find('[data-testid="opt-save"]').trigger('click')
    expect(edit.emitted('save')[0][0].hold).toBe(false)
  })

  it('the waiter app still sees the timing control by default', () => {
    expect(tid(open(601), 'opt-timing').exists()).toBe(true)
  })
})
