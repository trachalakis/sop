import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import TableTile from './TableTile.vue'
import { tile, NOW, iso } from './fixtures.js'

const open = (t) => mount(TableTile, { props: { tile: t, serverNow: NOW } })
const norm = (s) => s.replace(/\s+/g, ' ').trim()

describe('TableTile', () => {
  it('seated: amber, "how long ago", no money', () => {
    const w = open(tile(2, '2', { state: 'seated', total: 0, seatedAt: iso(21, 3) }))
    expect(w.classes()).toContain('ord-tile--seated')
    expect(w.find('[data-testid="tile-sub"]').text()).toBe('πριν 12 λεπτά')
    expect(w.attributes('aria-label')).toBe('Τραπέζι 2, Κάθισαν, 2 ενήλικες, 0 παιδιά')
  })

  it('seated this minute: "just now"', () => {
    const w = open(tile(9, '9', { state: 'seated', total: 0, seatedAt: iso(21, 14, 30), adults: 1, children: 1 }))
    expect(w.find('[data-testid="tile-sub"]').text()).toBe('μόλις τώρα')
    expect(w.attributes('aria-label')).toBe('Τραπέζι 9, Κάθισαν, 1 ενήλικας, 1 παιδί')
  })

  it('ordered: accent, the total', () => {
    const w = open(tile(3, '3'))
    expect(w.classes()).toContain('ord-tile--ordered')
    expect(norm(w.find('[data-testid="tile-sub"]').text())).toMatch(/^Σύνολο 38,50\s?€$/)
  })

  it('attention: red, wants the bill', () => {
    const w = open(tile(8, '8', { state: 'attention' }))
    expect(w.classes()).toContain('ord-tile--attention')
    expect(w.find('[data-testid="tile-sub"]').text()).toBe('Ζήτησαν τον λογαριασμό')
    expect(w.attributes('aria-label')).toMatch(/^Τραπέζι 8, Θέλει προσοχή,/)
  })

  it('part paid + held: total/paid rows, a bar, the held pill and both in the aria label', () => {
    const w = open(tile(7, '7', { held: 4, partPaid: true, adults: 4, children: 2, total: 8400, paid: 3000 }))
    expect(w.find('[data-testid="tile-sub"]').exists()).toBe(false)
    const money = norm(w.find('[data-testid="tile-money"]').text())
    expect(money).toMatch(/Σύνολο\s?84,00\s?€/)
    expect(money).toMatch(/Πληρώθηκαν\s?30,00\s?€/)
    expect(w.find('.ord-tile__bar > span').attributes('style')).toContain('width: 36%')
    expect(w.find('[data-testid="tile-held"]').text()).toBe('4 σε αναμονή')
    expect(w.attributes('aria-label')).toMatch(/^Τραπέζι 7, Παρήγγειλαν, 4 ενήλικες, 2 παιδιά, σύνολο 84,00\s?€, πληρώθηκαν 30,00\s?€, 4 είδη σε αναμονή$/)
  })

  it('paid up: the paid row in the same slot and a full bar', () => {
    const w = open(tile(5, '5', { paidUp: true, total: 4000, paid: 4000 }))
    expect(norm(w.find('[data-testid="tile-money"]').text())).toMatch(/Εξοφλήθηκε\s?40,00\s?€/)
    expect(w.find('.ord-tile__bar > span').attributes('style')).toContain('width: 100%')
    expect(w.attributes('aria-label')).toMatch(/, εξοφλήθηκε$/)
  })

  it('one held item reads singular', () => {
    const w = open(tile(5, '5', { held: 1 }))
    expect(w.attributes('aria-label')).toMatch(/, 1 είδος σε αναμονή$/)
  })

  it('emits open with the order id', async () => {
    const w = open(tile(3, '3'))
    await w.trigger('click')
    expect(w.emitted('open')[0]).toEqual([3])
  })
})
