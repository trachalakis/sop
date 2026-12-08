import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import MoveTable from './MoveTable.vue'
import { boardFixture, orderFixture } from './fixtures.js'

const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const tiles = (w) => w.findAll('[data-testid="mt-table"]')

function open({ wide = false, answer, board = boardFixture(), o = orderFixture() } = {}) {
  const write = vi.fn(async () => answer || { ok: true, data: { ...o, table: { id: 4, name: '4' } } })
  const w = mount(MoveTable, { props: { order: o, board, wide, write } })
  return { w, write }
}

describe('MoveTable', () => {
  it('title, guests sub, and the FREE tables only', () => {
    const { w } = open()
    expect(w.find('h2').text()).toBe('Μεταφορά τραπεζιού 7 σε…')
    expect(tid(w, 'mt-sub').text()).toBe('4 ενήλικες · 2 παιδιά. Η παραγγελία, τα είδη σε αναμονή και οι πληρωμές μεταφέρονται μαζί.')
    expect(w.find('legend').text()).toBe('Ελεύθερα τραπέζια · 3')
    expect(tiles(w).map((x) => x.find('.ord-ci__tilename').text())).toEqual(['1', '4', '12'])
    expect(tiles(w).map((x) => x.find('.ord-ci__tilesub').text())).toEqual(['Ελεύθερο', 'Ελεύθερο', 'Ελεύθερο'])
    expect(tid(w, 'mt-close').attributes('aria-label')).toBe('Κλείσιμο χωρίς μεταφορά')
  })

  it('disabled "Pick a free table" until a pick; the tile then says Selected', async () => {
    const { w } = open()
    expect(tid(w, 'mt-go').attributes('disabled')).toBeDefined()
    expect(tid(w, 'mt-go').text()).toBe('Διαλέξτε ελεύθερο τραπέζι')
    await tiles(w)[1].trigger('click')
    expect(tiles(w)[1].attributes('aria-pressed')).toBe('true')
    expect(tiles(w)[1].find('.ord-ci__tilesub').text()).toBe('Επιλέχθηκε')
    expect(tid(w, 'mt-go').attributes('disabled')).toBeUndefined()
    expect(tid(w, 'mt-go').text()).toBe('Μεταφορά στο τραπέζι 4')
  })

  it('phone: posts {tableId}; the done state has ONE button, "Open Table N", which closes', async () => {
    const { w, write } = open()
    expect(tid(w, 'mt-cancel').exists()).toBe(false)
    await tiles(w)[1].trigger('click')
    await tid(w, 'mt-go').trigger('click')
    await flushPromises()
    expect(write).toHaveBeenCalledWith('post', '/orders/7/move', { tableId: 4 })
    expect(tid(w, 'mt-done-title').text()).toBe('Μεταφέρθηκε στο τραπέζι 4')
    expect(tid(w, 'mt-done-text').text()).toBe('Ό,τι ήταν στο τραπέζι 7 είναι τώρα στο τραπέζι 4. Το τραπέζι 7 είναι πάλι ελεύθερο.')
    expect(tid(w, 'mt-done').findAll('button')).toHaveLength(1)
    expect(tid(w, 'mt-done-button').text()).toBe('Άνοιγμα τραπεζιού 4')
    expect(w.text()).not.toMatch(/Αναίρεση/)
    await tid(w, 'mt-done-button').trigger('click')
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('tablet: a dialog with Cancel; the done button is "Back to tables"', async () => {
    const { w } = open({ wide: true })
    expect(w.find('.ord-ci--wide').exists()).toBe(true)
    await tid(w, 'mt-cancel').trigger('click')
    expect(w.emitted('close')).toHaveLength(1)
    await tiles(w)[0].trigger('click')
    await tid(w, 'mt-go').trigger('click')
    await flushPromises()
    expect(tid(w, 'mt-done-button').text()).toBe('Πίσω στα τραπέζια')
  })

  it('409 taken: the server sentence inline, the pick cleared, the board re-read', async () => {
    const { w } = open({ answer: { ok: false, status: 409, code: 'taken', message: 'Το τραπέζι έχει ήδη ανοιχτή παραγγελία', fields: {} } })
    await tiles(w)[2].trigger('click')
    await tid(w, 'mt-go').trigger('click')
    await flushPromises()
    expect(tid(w, 'mt-error').text()).toBe('Το τραπέζι έχει ήδη ανοιχτή παραγγελία')
    expect(tiles(w).every((x) => x.attributes('aria-pressed') === 'false')).toBe(true)
    expect(tid(w, 'mt-go').attributes('disabled')).toBeDefined()
    expect(w.emitted('refresh')).toHaveLength(1)
    expect(tid(w, 'mt-done').exists()).toBe(false)
    await tiles(w)[0].trigger('click')
    expect(tid(w, 'mt-error').exists()).toBe(false)
  })

  it('a picked table that leaves the free list (the board re-read) clears the pick', async () => {
    const { w } = open()
    await tiles(w)[1].trigger('click')
    await w.setProps({ board: boardFixture({ freeTables: [boardFixture().freeTables[0]] }) })
    expect(tid(w, 'mt-go').attributes('disabled')).toBeDefined()
  })

  it('any other refusal is a toast', async () => {
    const { w } = open({ answer: { ok: false, status: 0, code: 'error', message: 'Κάτι πήγε στραβά', fields: {} } })
    await tiles(w)[0].trigger('click')
    await tid(w, 'mt-go').trigger('click')
    await flushPromises()
    expect(w.emitted('toast')[0][0]).toEqual({ text: 'Κάτι πήγε στραβά', tone: 'error' })
  })

  it('an empty state when no table is free', () => {
    const { w } = open({ board: boardFixture({ freeTables: [] }) })
    expect(tid(w, 'mt-none').text()).toBe('Δεν υπάρχει ελεύθερο τραπέζι αυτή τη στιγμή.')
    expect(tid(w, 'mt-go').attributes('disabled')).toBeDefined()
  })
})
