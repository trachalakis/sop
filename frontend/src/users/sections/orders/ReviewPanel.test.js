import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import ReviewPanel from './ReviewPanel.vue'
import { menuFixture, orderFixture } from './fixtures.js'
import { addConfigured, addPlain, emptyDraft, familiesOf, indexMenu, toggleHold } from './draft.js'

const idx = indexMenu(menuFixture())
const item = (id) => idx.get(id).item
const nb = (s) => s.replace(/ /g, ' ')
const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const order = orderFixture() // total 84,00 €, paid 30,00 €, due 54,00 €

function draftAB() {
  let d = addPlain(addPlain(emptyDraft(), item(501), 1), item(501), 1) // 2× bread, A, 9,00
  d = addConfigured(d, { item: item(602), family: 2, quantity: 1, hold: true, note: 'καθαρή', weight: 350, choiceIds: [72] }) // B, 12,00
  return d
}
const open = (draft, extra = {}) => mount(ReviewPanel, {
  props: { draft, menuIndex: idx, order, families: familiesOf(draft, [1]), ...extra },
})

describe('ReviewPanel', () => {
  it('lines grouped by family, empty families hidden; options, weight, note and the hold tag', () => {
    const w = open(draftAB(), { families: [1, 2, 3] })
    const groups = w.findAll('[data-testid="review-group"]')
    expect(groups).toHaveLength(2)
    expect(groups[0].attributes('aria-label')).toBe('Είδη στον λογαριασμό της οικογένειας A')
    expect(nb(groups[0].find('[data-testid="group-meta"]').text())).toBe('2 είδη · 9,00 €')
    expect(nb(groups[1].find('[data-testid="group-meta"]').text())).toBe('1 είδος · 12,00 €')
    const fish = groups[1].find('[data-testid="review-line"]')
    expect(fish.find('[data-testid="review-name"]').text()).toBe('1× Τσιπούρα')
    expect(fish.find('[data-testid="review-opts"]').text()).toBe('Σκορδαλιά · 350 γρ. · Σημείωση: καθαρή')
    expect(fish.find('[data-testid="review-held"]').exists()).toBe(true)
    expect(fish.find('[data-testid="review-hold"]').text()).toBe('Αποστολή τώρα')
    expect(fish.find('[data-testid="review-family"]').attributes('aria-label')).toBe('Χρεώνεται στην B, αλλαγή')
  })

  it('totals: this round, a row per family (only with more than one), already, new total, paid · still to pay', () => {
    const w = open(draftAB())
    expect(nb(tid(w, 'total-round').text())).toBe('21,00 €')
    expect(w.findAll('[data-testid="total-family"]').map((x) => nb(x.text()))).toEqual(['Οικογένεια A9,00 €', 'Οικογένεια B12,00 €'])
    expect(nb(tid(w, 'total-already').text())).toBe('84,00 €')
    expect(nb(tid(w, 'total-new').text())).toBe('105,00 €')
    expect(nb(tid(w, 'totals').text())).toContain('Πληρώθηκαν 30,00 € · μένουν')
    expect(nb(tid(w, 'total-due').text())).toBe('75,00 €')

    const one = open(addPlain(emptyDraft(), item(501), 1))
    expect(one.findAll('[data-testid="total-family"]')).toHaveLength(0)
  })

  it('send copy: send N (the non-held units) / save N on hold / nothing to send / sending', () => {
    expect(tid(open(draftAB()), 'send').text()).toBe('Αποστολή 2 ειδών στην κουζίνα')
    const held = toggleHold(addPlain(emptyDraft(), item(501), 1), 'l1')
    expect(tid(open(held), 'send').text()).toBe('Αποθήκευση 1 είδους σε αναμονή')
    const empty = open(emptyDraft())
    expect(tid(empty, 'send').text()).toBe('Τίποτα για αποστολή')
    expect(tid(empty, 'send').attributes('disabled')).toBeDefined()
    const busy = open(draftAB(), { sending: true })
    expect(tid(busy, 'send').text()).toBe('Αποστολή…')
    expect(tid(busy, 'send').attributes('disabled')).toBeDefined()
  })

  it('a server sentence shows under its own line', () => {
    const d = draftAB()
    const w = open(d, { errors: { [d.lines[1].key]: 'Το προϊόν δεν είναι διαθέσιμο' } })
    const lines = w.findAll('[data-testid="review-line"]')
    expect(lines[0].find('[data-testid="review-error"]').exists()).toBe(false)
    expect(lines[1].find('[data-testid="review-error"]').text()).toBe('Το προϊόν δεν είναι διαθέσιμο')
  })

  it('controls emit: − / + / edit / hold / remove / note / send', async () => {
    const d = draftAB()
    const w = open(d)
    const first = w.findAll('[data-testid="review-line"]')[0]
    await first.find('[data-testid="review-less"]').trigger('click')
    await first.find('[data-testid="review-more"]').trigger('click')
    await first.find('[data-testid="review-edit"]').trigger('click')
    await first.find('[data-testid="review-hold"]').trigger('click')
    await first.find('[data-testid="review-remove"]').trigger('click')
    await tid(w, 'round-note').setValue('μαζί')
    await tid(w, 'send').trigger('click')
    expect(w.emitted('quantity')).toEqual([[d.lines[0].key, 1], [d.lines[0].key, 3]])
    expect(w.emitted('edit')[0]).toEqual([d.lines[0].key])
    expect(w.emitted('hold')[0]).toEqual([d.lines[0].key])
    expect(w.emitted('remove')[0]).toEqual([d.lines[0].key])
    expect(w.emitted('note')[0]).toEqual(['μαζί'])
    expect(w.emitted('send')).toHaveLength(1)
  })

  it('the reassign panel: all of a line, n of q with the stepper, other families and a new one', async () => {
    const d = draftAB()
    const w = open(d)
    const first = () => w.findAll('[data-testid="review-line"]')[0]
    await first().find('[data-testid="review-family"]').trigger('click')
    expect(first().find('[data-testid="review-family"]').attributes('aria-expanded')).toBe('true')
    expect(tid(w, 'assign-text').text()).toBe('Χρέωσε και τα 2 σε…')
    expect(tid(w, 'assign-more').attributes('disabled')).toBeDefined()
    await tid(w, 'assign-less').trigger('click')
    expect(tid(w, 'assign-text').text()).toBe('Χρέωσε 1 από 2 σε…')
    expect(tid(w, 'assign-qty').text()).toBe('1 από 2')
    expect(tid(w, 'assign-less').attributes('disabled')).toBeDefined()
    expect(tid(w, 'assign-to-1').exists()).toBe(false)
    await tid(w, 'assign-to-2').trigger('click')
    expect(w.emitted('reassign')[0]).toEqual([d.lines[0].key, 1, 2])
    expect(tid(w, 'assign-panel').exists()).toBe(false)

    await w.findAll('[data-testid="review-line"]')[1].find('[data-testid="review-family"]').trigger('click')
    expect(tid(w, 'assign-text').text()).toBe('Χρέωσέ το σε…')
    expect(tid(w, 'assign-less').exists()).toBe(false)
    await tid(w, 'assign-new').trigger('click')
    expect(w.emitted('reassign-new')[0]).toEqual([d.lines[1].key, 1])
  })

  it('tablet: an empty panel says where items come from; no "add more" link', () => {
    const w = open(emptyDraft(), { wide: true })
    expect(tid(w, 'review-empty').exists()).toBe(true)
    expect(tid(w, 'add-more').exists()).toBe(false)
    expect(tid(open(draftAB()), 'add-more').exists()).toBe(true)
  })
})
