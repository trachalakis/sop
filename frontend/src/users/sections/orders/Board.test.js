import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import Board from './Board.vue'
import { boardFixture } from './fixtures.js'

const open = (board, extra = {}) => mount(Board, { props: { board, ...extra } })

describe('Board', () => {
  it('header counts, the red "needs you" part, a tile per open order and the free-tables footer (plural)', () => {
    const w = open(boardFixture())
    expect(w.find('[data-testid="count"]').text()).toBe('5 ανοιχτά τραπέζια · 1 σας χρειάζεται')
    expect(w.find('[data-testid="count"]').classes()).toContain('ord-board__count--needs')
    expect(w.findAll('[data-testid="tile"]')).toHaveLength(5)
    expect(w.find('[data-testid="free"]').text()).toBe('3 ελεύθερα τραπέζια δεν εμφανίζονται')
  })

  it('singular, and no red when nobody needs attention', () => {
    const b = boardFixture()
    const w = open({ ...b, orders: b.orders.slice(0, 1), summary: { open: 1, attention: 0, free: 1 } })
    expect(w.find('[data-testid="count"]').text()).toBe('1 ανοιχτό τραπέζι')
    expect(w.find('[data-testid="count"]').classes()).not.toContain('ord-board__count--needs')
    expect(w.find('[data-testid="free"]').text()).toBe('1 ελεύθερο τραπέζι δεν εμφανίζεται')
  })

  it('draws the legend', () => {
    const text = open(boardFixture()).find('.ord-legend').text()
    for (const word of ['Κάθισαν', 'Παρήγγειλαν', 'Θέλει προσοχή', 'Σε αναμονή']) expect(text).toContain(word)
  })

  it('the + opens a table; a tile opens its order; the selected tile is marked on the tablet', async () => {
    const w = open(boardFixture(), { wide: true, selectedId: 7 })
    await w.find('[data-testid="new"]').trigger('click')
    expect(w.emitted('new')).toHaveLength(1)
    const tiles = w.findAll('[data-testid="tile"]')
    expect(tiles[2].classes()).toContain('ord-tile--selected')
    await tiles[1].trigger('click')
    expect(w.emitted('open')[0]).toEqual([3])
  })
})
