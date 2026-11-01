import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { BoToast } from '../../components/index.js'
import RoutingMatrix from './RoutingMatrix.vue'
import PrintersApp from './PrintersApp.vue'
import el from '../../messages/el.js'

const copy = el.printers.routing

/**
 * The live grid's shapes, each population distinct so no two predicates can be told apart by accident:
 * one healthy column and the two unhealthy states, a row per cell state, a row that is partial on ONE column
 * (the apply-all source case) and a row that is partial beside an untouched column (the sweep case).
 *
 * Live that grid is 144 cells over 72 categories and two columns: 60 `all`, 63 `none`, **9 `some`** and 12
 * `empty`. The `some` and `empty` rows here are the ones that would destroy data if drawn as a checkbox.
 */
const printers = () => [
  { id: 1, name: 'Κουζίνα', health: 'seen' },
  { id: 2, name: 'Μπαρ', health: 'notSeen' },
  { id: 3, name: 'Pass', health: 'neverSeen' },
]

const cells = (a, b, c) => [
  { printerId: 1, state: a },
  { printerId: 2, state: b },
  { printerId: 3, state: c },
]

/**
 * `itemCount` is `RouteMatrix::row()`'s write set — the section's non-archived items — and it is the number the
 * confirmation for a destructive click names. Each row carries a DIFFERENT one, and the two `empty` rows carry 0,
 * so no assertion about the dialog's number can pass by reading another row's.
 */
const rows = () => [
  { sectionId: 10, name: 'Σαλάτες', itemCount: 7, cells: cells('all', 'none', 'none') },
  // `some` on exactly one column: clicking that cell sets it to `all` and nothing else is swept.
  { sectionId: 20, name: 'Επιδόρπια', itemCount: 11, cells: cells('all', 'some', 'none') },
  { sectionId: 30, name: 'Κρασιά', itemCount: 1, cells: cells('none', 'none', 'none') },
  { sectionId: 40, name: 'Ποτά', itemCount: 0, cells: cells('empty', 'empty', 'empty') },
  { sectionId: 50, name: 'Ψητά', itemCount: 55, cells: cells('all', 'all', 'all') },
  // Every item archived. The server reports `empty` for it exactly as it does for a category with no rows at all
  // (CategoryRouting counts the NON-ARCHIVED items), and the page has no other source for a cell's state.
  { sectionId: 60, name: 'Παλιά πιάτα', itemCount: 0, cells: cells('empty', 'empty', 'empty') },
]

const payload = (over = {}) => ({
  menuId: 7,
  menus: [{ id: 7, name: 'À la carte' }, { id: 8, name: 'Κρασιά' }],
  printers: printers(),
  rows: rows(),
  ...over,
})

/** What a PUT answers: the recomputed row, from the database, plus the counts. */
const written = (sectionId, name, state, over = {}) => ({ sectionId, name, itemCount: 4, cells: state, items: 4, archivedSkipped: 0, ...over })

const row = (w, sectionId) => w.findAll('[data-test="row"]').find((r) => r.attributes('data-section') === String(sectionId))
const cellsOf = (w, sectionId) => row(w, sectionId).findAll('[data-test="cell"]')

/**
 * A cell click, carried through the confirmation when the click raises one.
 *
 * Two kinds of click now ask first: one that REMOVES a category's route (ruling 36's own ordering — an extra ticket
 * is noise, a missing one is food nobody cooks) and one that would flatten a partial sibling. Everywhere else the
 * question is what the PUT carries, so this answers it.
 *
 * **Four tests below must never be rewritten to use this helper**, because they are the only thing standing
 * between the guard and its own absence. Removing `clearing` from `click()`'s condition reddens exactly these:
 *
 *   - *asks before a click stops a category printing, and names the category, the printer and the items*
 *   - *deletes nothing when that question is dismissed*
 *   - *counts one item in the singular, and says nothing about items a row has none of*
 *   - *still knows the row's item count after a write to that row* (its second click is a clearing one)
 *
 * The realistic way the guard dies is not someone deleting it past three red tests. It is someone editing
 * `click()` and then adjusting every test in this file together — which is exactly the move that produced this
 * helper. If a change makes one of those three awkward, the change is wrong, not the test. (*says both when a
 * click both clears a column and sweeps a partial one* is NOT on that list: its row has a partial sibling, so the
 * additive branch would raise the modal anyway and it survives the guard's removal.)
 */
async function press(w, sectionId, index) {
  await cellsOf(w, sectionId)[index].trigger('click')
  const confirm = w.find('[data-test="sweep-confirm"]')
  if (confirm.exists()) await confirm.trigger('click')
  await flushPromises()
}

/**
 * The matrix with the page's one toast beside it, which is where every count is reported: `PrintersApp` renders
 * `BoToast` for the whole section, so a matrix mounted on its own would have nowhere to say anything.
 */
const Host = { components: { RoutingMatrix, BoToast }, template: '<div><RoutingMatrix /><BoToast /></div>' }

async function mountMatrix(answer = payload()) {
  api.get.mockResolvedValue(answer)
  const w = mount(Host, { attachTo: document.body })
  await flushPromises()

  return w
}

describe('RoutingMatrix', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    api.get.mockReset()
    api.put.mockReset()
    api.post.mockReset()
    window.history.replaceState(null, '', '/admin/printers?tab=routing')
  })

  // P19 — the columns and the rows are the server's decision (active, non-`bill`, named in the default language).
  it('draws a column per printer and a row per category, from the payload', async () => {
    const w = await mountMatrix()

    expect(w.findAll('[data-test="column"]').map((c) => c.text())).toEqual(['Κουζίνα', 'Μπαρ', 'Pass'])
    expect(w.findAll('[data-test="row-name"]').map((r) => r.text()))
      .toEqual(['Σαλάτες', 'Επιδόρπια', 'Κρασιά', 'Ποτά', 'Ψητά', 'Παλιά πιάτα'])
    expect(cellsOf(w, 10)).toHaveLength(3)
  })

  // P1 — THE data-loss guard. 859 hand-made rows over 65 categories guarantee partial cells, and a checkbox
  // rendering one as on-or-off would rewrite the owner's routing on the first click.
  it('renders a partial cell as visibly partial, not as checked or unchecked', async () => {
    const w = await mountMatrix()
    const [kitchen, bar, pass] = cellsOf(w, 20)

    expect(bar.attributes('data-state')).toBe('some')
    expect(bar.attributes('aria-checked')).toBe('mixed')
    expect(kitchen.attributes('aria-checked')).toBe('true')
    expect(pass.attributes('aria-checked')).toBe('false')

    // Its own words, shared with neither of the two-state cells.
    expect(bar.text()).toBe(copy.cell.some)
    expect(bar.text()).not.toBe(kitchen.text())
    expect(bar.text()).not.toBe(pass.text())
    expect(bar.classes()).toContain('is-some')

    // And no checkbox input anywhere in the grid: an <input type="checkbox"> has two states and `some` is a third.
    expect(w.findAll('.bo-routes input[type="checkbox"]')).toHaveLength(0)
  })

  // P2 — decision 1.
  it('sets all when a partial cell is clicked', async () => {
    const w = await mountMatrix()
    api.put.mockResolvedValue(written(20, 'Επιδόρπια', cells('all', 'all', 'none')))

    await press(w, 20, 1)

    expect(api.put).toHaveBeenCalledWith('/admin/api/printer-routes/20', { printerIds: [1, 2], columnIds: [1, 2, 3] })
    expect(cellsOf(w, 20)[1].attributes('data-state')).toBe('all')
  })

  // P3/P4 — the body is the row's resulting selection, not the one cell that was pressed.
  it('takes one column off a category that prints everywhere, and leaves the others on', async () => {
    const w = await mountMatrix()
    api.put.mockResolvedValue(written(50, 'Ψητά', cells('all', 'none', 'all')))

    await press(w, 50, 1)

    expect(api.put).toHaveBeenCalledWith('/admin/api/printer-routes/50', { printerIds: [1, 3], columnIds: [1, 2, 3] })
  })

  it('turns a category that prints nowhere on, and sends an empty selection when the last column goes off', async () => {
    const w = await mountMatrix()
    api.put.mockResolvedValue(written(30, 'Κρασιά', cells('all', 'none', 'none')))
    await press(w, 30, 0)
    expect(api.put).toHaveBeenLastCalledWith('/admin/api/printer-routes/30', { printerIds: [1], columnIds: [1, 2, 3] })

    api.put.mockResolvedValue(written(10, 'Σαλάτες', cells('none', 'none', 'none')))
    await press(w, 10, 0)
    expect(api.put).toHaveBeenLastCalledWith('/admin/api/printer-routes/10', { printerIds: [], columnIds: [1, 2, 3] })
  })

  // P5 — Ruling 32. `columnIds` is the grid the page DREW: every column, not the ones it is setting. The server
  // recomputes the governed set at write time and answers 409 when the two disagree, so a grid drawn before a
  // parked printer was reactivated cannot delete routes it never showed.
  it('sends every column it drew as columnIds, whatever the selection is', async () => {
    const w = await mountMatrix(payload({ printers: [...printers(), { id: 9, name: 'Παραλαβές', health: 'seen' }], rows: [{ sectionId: 10, name: 'Σαλάτες', itemCount: 7, cells: [...cells('all', 'none', 'none'), { printerId: 9, state: 'none' }] }] }))
    api.put.mockResolvedValue(written(10, 'Σαλάτες', cells('none', 'none', 'none')))

    await press(w, 10, 0)

    const body = api.put.mock.calls[0][1]
    expect(body.columnIds).toEqual([1, 2, 3, 9])
    expect(body.printerIds).toEqual([])
    expect(Object.keys(body).sort()).toEqual(['columnIds', 'printerIds'])
  })

  // P6 — §1.5: a vacuous "all" is a lie and clicking it would write nothing, which the server refuses with 409.
  it('renders "no items" as text, not as a control', async () => {
    const w = await mountMatrix()
    const empty = cellsOf(w, 40)

    expect(empty.map((c) => c.text())).toEqual([copy.cell.empty, copy.cell.empty, copy.cell.empty])
    for (const cell of empty) {
      expect(cell.element.tagName).not.toBe('BUTTON')
      expect(cell.attributes('role')).toBeUndefined()
      expect(cell.attributes('aria-checked')).toBeUndefined()
      await cell.trigger('click')
    }
    await flushPromises()

    expect(api.put).not.toHaveBeenCalled()
  })

  // P7 — Review Focus 3. Read back off the fixture: section 60 is the all-archived one and its cells arrive
  // `empty`, because the server's state counts the non-archived items. Nothing else on this page could know.
  it('renders a section whose items are all archived as "no items" too', async () => {
    const w = await mountMatrix()
    const archived = row(w, 60)

    expect(archived.find('[data-test="row-name"]').text()).toBe('Παλιά πιάτα')
    expect(cellsOf(w, 60).map((c) => c.attributes('data-state'))).toEqual(['empty', 'empty', 'empty'])
    expect(archived.findAll('[role="checkbox"]')).toHaveLength(0)
    expect(cellsOf(w, 60).map((c) => c.text())).toEqual([copy.cell.empty, copy.cell.empty, copy.cell.empty])

    await cellsOf(w, 60)[0].trigger('click')
    await flushPromises()
    expect(api.put).not.toHaveBeenCalled()
  })

  // P8 — decision 7. `notSeen` and `neverSeen` are both unhealthy; `seen` is not.
  it('marks an unhealthy printer column with the design dot', async () => {
    const w = await mountMatrix()
    const headers = w.findAll('[data-test="column"]')

    expect(headers.map((h) => h.find('[data-test="dot"]').exists())).toEqual([false, true, true])
    expect(w.findAll('[data-test="dot"]')).toHaveLength(2)
  })

  // P9 — §1.5: every write returns the new counts, so the page cannot drift from the database. The row is redrawn
  // from the answer and never from what was asked for.
  it('redraws the row from the answer, not from what it asked for', async () => {
    const w = await mountMatrix()
    // Asked for `all` on Μπαρ; the database says `some`, because an item was archived under us.
    api.put.mockResolvedValue(written(20, 'Επιδόρπια (μετονομασμένα)', cells('none', 'some', 'all')))

    await press(w, 20, 1)

    expect(cellsOf(w, 20).map((c) => c.attributes('data-state'))).toEqual(['none', 'some', 'all'])
    expect(row(w, 20).find('[data-test="row-name"]').text()).toBe('Επιδόρπια (μετονομασμένα)')
    // And no other row moved.
    expect(cellsOf(w, 50).map((c) => c.attributes('data-state'))).toEqual(['all', 'all', 'all'])
  })

  // P10 — the counts land in the design's role="status" toast, and say what was WRITTEN.
  it('reports the counts from a write in the status line', async () => {
    const w = await mountMatrix()
    api.put.mockResolvedValue(written(20, 'Επιδόρπια', cells('all', 'all', 'none'), { items: 11, archivedSkipped: 3 }))

    await press(w, 20, 1)

    const toast = document.querySelector('.bo-toast')
    expect(toast.getAttribute('role')).toBe('status')
    expect(toast.textContent).toBe('«Επιδόρπια» · 11 προϊόντα ενημερώθηκαν · 3 αρχειοθετημένα προϊόντα έμειναν ως ήταν')
    expect(toast.textContent).not.toMatch(/άλλαξαν/)
  })

  it('says nothing about archived items when there were none, and counts one in the singular', async () => {
    const w = await mountMatrix()
    api.put.mockResolvedValue(written(30, 'Κρασιά', cells('all', 'none', 'none'), { items: 1, archivedSkipped: 0 }))

    await press(w, 30, 0)

    expect(document.querySelector('.bo-toast').textContent).toBe('«Κρασιά» · 1 προϊόν ενημερώθηκε')
  })

  // P11 — decision 2. The server's own sentence says to reload, and the grid is re-read.
  it('says the page has moved on and re-reads the grid when the columns are stale', async () => {
    const w = await mountMatrix()
    api.put.mockRejectedValue(new ApiError(409, 'conflict', 'Οι εκτυπωτές άλλαξαν. Ανανεώστε τη σελίδα και δοκιμάστε ξανά'))
    api.get.mockResolvedValue(payload({ rows: [{ sectionId: 10, name: 'Σαλάτες', itemCount: 7, cells: cells('all', 'none', 'none') }] }))

    await press(w, 10, 0)

    expect(document.querySelector('.bo-toast').textContent).toBe('Οι εκτυπωτές άλλαξαν. Ανανεώστε τη σελίδα και δοκιμάστε ξανά')
    expect(api.get).toHaveBeenCalledTimes(2)
    expect(api.get).toHaveBeenLastCalledWith('/admin/api/printer-routes?menu=7')
    expect(w.findAll('[data-test="row"]')).toHaveLength(1)
  })

  // P11 — decision 3: the UI cannot send this (that cell is text), but a stale grid can reach it.
  it('re-reads the grid when the server refuses a category that has no items', async () => {
    const w = await mountMatrix()
    api.put.mockRejectedValue(new ApiError(409, 'conflict', 'Η κατηγορία δεν έχει προϊόντα, οπότε δεν υπάρχει τίποτα να δρομολογηθεί'))
    api.get.mockResolvedValue(payload({ rows: [{ sectionId: 10, name: 'Σαλάτες', itemCount: 0, cells: cells('empty', 'empty', 'empty') }] }))

    await press(w, 10, 0)

    expect(document.querySelector('.bo-toast').textContent).toBe('Η κατηγορία δεν έχει προϊόντα, οπότε δεν υπάρχει τίποτα να δρομολογηθεί')
    expect(api.get).toHaveBeenCalledTimes(2)
    expect(cellsOf(w, 10)[0].element.tagName).not.toBe('BUTTON')
  })

  // P11 — the trap Task 8 found in `errorMessage()`: it prefers a FIELD over the message, so an error whose fields
  // carry data would show the owner a bare value instead of the sentence.
  it('shows the server\'s own sentence rather than a field value, and does not reload for a 422', async () => {
    const w = await mountMatrix()
    api.put.mockRejectedValue(new ApiError(422, 'validation', 'Μη έγκυρα στοιχεία', { printerIds: '3' }))

    await press(w, 10, 0)

    expect(document.querySelector('.bo-toast').textContent).toBe('Μη έγκυρα στοιχεία')
    expect(api.get).toHaveBeenCalledTimes(1)
  })

  // P21 — a PUT applies ONE set to the whole category, so touching any cell flattens every partial cell in that
  // row. That is the API's shape; saying so before it happens is the choice.
  it('asks before a click flattens another partial cell in the same row', async () => {
    const w = await mountMatrix()

    // Pass is `none` on Επιδόρπια and Μπαρ is `some`: switching Pass on would set Μπαρ to `all` as well.
    await cellsOf(w, 20)[2].trigger('click')
    expect(api.put).not.toHaveBeenCalled()
    expect(w.find('[data-test="sweep-warning"]').text()).toContain('Μπαρ')
    // The additive dialog's own words. Asserted here as well as on the destructive one, because a swap of the two
    // labels is only visible from both sides: each alone passes with whichever label it was given.
    expect(w.find('.bo-modal__title').text()).toBe(copy.sweep.title)
    expect(w.find('[data-test="sweep-confirm"]').text()).toBe(copy.sweep.yes)
    expect(w.find('[data-test="sweep-confirm"]').text()).not.toBe(copy.clear.yes)
    expect(w.find('[data-test="sweep-confirm"]').classes()).toContain('bo-btn--primary')
    // Nothing is being cleared: Pass is `none` on this row, so this click only adds.
    expect(w.find('[data-test="clear-warning"]').exists()).toBe(false)

    api.put.mockResolvedValue(written(20, 'Επιδόρπια', cells('all', 'all', 'all')))
    await w.find('[data-test="sweep-confirm"]').trigger('click')
    await flushPromises()

    expect(api.put).toHaveBeenCalledWith('/admin/api/printer-routes/20', { printerIds: [1, 2, 3], columnIds: [1, 2, 3] })
  })

  it('writes nothing when that question is dismissed', async () => {
    const w = await mountMatrix()

    await cellsOf(w, 20)[2].trigger('click')
    await w.find('[data-test="sweep-cancel"]').trigger('click')
    await flushPromises()

    expect(api.put).not.toHaveBeenCalled()
    expect(w.find('[data-test="sweep-warning"]').exists()).toBe(false)
    expect(cellsOf(w, 20).map((c) => c.attributes('data-state'))).toEqual(['all', 'some', 'none'])
  })

  it('asks nothing when the partial cell is the one being clicked', async () => {
    const w = await mountMatrix()
    api.put.mockResolvedValue(written(20, 'Επιδόρπια', cells('all', 'all', 'none')))

    await cellsOf(w, 20)[1].trigger('click')

    expect(w.find('[data-test="sweep-warning"]').exists()).toBe(false)
    expect(api.put).toHaveBeenCalledTimes(1)
  })

  /**
   * The inverse of the sweep modal, and the click ruling 36's own sentence puts first.
   *
   * The sweep modal guards an operation that can only ADD tickets ("an extra ticket is noise"); clicking an `all`
   * cell DELETES that category's route on every one of its non-archived items — up to 55 rows on the largest live
   * category — and went straight to the PUT with no dialog and no undo ("a missing one is food nobody cooks"). A
   * checkbox grid conventionally toggles on one click, which is why the asymmetry was invisible.
   *
   * The count is the server's `itemCount` for that row and never counted here: this page holds cell states, not
   * items, and a guessed number in a destructive dialog is worse than no number.
   */
  it('asks before a click stops a category printing, and names the category, the printer and the items', async () => {
    const w = await mountMatrix()

    await cellsOf(w, 50)[0].trigger('click')

    expect(api.put).not.toHaveBeenCalled()
    const warning = w.find('[data-test="clear-warning"]').text()
    expect(warning).toContain('Ψητά')
    expect(warning).toContain('Κουζίνα')
    // Row 50's own number, which no other row carries.
    expect(w.find('[data-test="clear-items"]').text()).toBe('55 προϊόντα χάνουν αυτή τη δρομολόγηση.')
    // Nothing is being swept: no sibling of this row is partial.
    expect(w.find('[data-test="sweep-warning"]').exists()).toBe(false)

    // **The words on the button, not only its colour.** On a destructive dialog the words ARE the control: the two
    // labels could be swapped and every other assertion in this file would still pass, and the owner would click
    // «Συνέχεια» believing they had agreed to the additive thing.
    expect(w.find('.bo-modal__title').text()).toBe(copy.clear.title)
    expect(w.find('[data-test="sweep-confirm"]').text()).toBe(copy.clear.yes)
    expect(w.find('[data-test="sweep-confirm"]').text()).not.toBe(copy.sweep.yes)
    expect(w.find('[data-test="sweep-confirm"]').classes()).toContain('bo-btn--danger')

    api.put.mockResolvedValue(written(50, 'Ψητά', cells('none', 'all', 'all')))
    await w.find('[data-test="sweep-confirm"]').trigger('click')
    await flushPromises()

    expect(api.put).toHaveBeenCalledWith('/admin/api/printer-routes/50', { printerIds: [2, 3], columnIds: [1, 2, 3] })
    expect(cellsOf(w, 50)[0].attributes('data-state')).toBe('none')
  })

  /**
   * The count survives a write to the same row.
   *
   * `replace()` rebuilds the row from the PUT's answer, and `itemCount` was not among the fields it copied: the
   * server published the number, the client dropped it, and the SECOND destructive click on a row showed the
   * confirmation with no number at all. Nothing else on this page would have shown it — the cells were right, the
   * toast was right, and only the dialog was quietly poorer.
   */
  it('still knows the row\'s item count after a write to that row', async () => {
    const w = await mountMatrix()

    // Write once: turn Μπαρ on for Σαλάτες, which is additive and asks nothing.
    api.put.mockResolvedValue(written(10, 'Σαλάτες', cells('all', 'all', 'none'), { itemCount: 9 }))
    await press(w, 10, 1)

    // Now clear a column on the row that was just rewritten. The number comes from the ANSWER, which is why it is
    // 9 here and 7 in the payload the grid was first drawn from.
    await cellsOf(w, 10)[0].trigger('click')
    expect(w.find('[data-test="clear-items"]').text()).toBe('9 προϊόντα χάνουν αυτή τη δρομολόγηση.')
  })

  it('deletes nothing when that question is dismissed', async () => {
    const w = await mountMatrix()

    await cellsOf(w, 50)[0].trigger('click')
    await w.find('[data-test="sweep-cancel"]').trigger('click')
    await flushPromises()

    expect(api.put).not.toHaveBeenCalled()
    expect(w.find('[data-test="clear-warning"]').exists()).toBe(false)
    expect(cellsOf(w, 50).map((c) => c.attributes('data-state'))).toEqual(['all', 'all', 'all'])
  })

  it('counts one item in the singular, and says nothing about items a row has none of', async () => {
    const one = await mountMatrix(payload({ rows: [{ sectionId: 10, name: 'Σαλάτες', itemCount: 1, cells: cells('all', 'none', 'none') }] }))
    await cellsOf(one, 10)[0].trigger('click')
    expect(one.find('[data-test="clear-items"]').text()).toBe('1 προϊόν χάνει αυτή τη δρομολόγηση.')

    // A grid drawn before the server published the count still asks; it just claims no number.
    const silent = await mountMatrix(payload({ rows: [{ sectionId: 10, name: 'Σαλάτες', cells: cells('all', 'none', 'none') }] }))
    await cellsOf(silent, 10)[0].trigger('click')
    expect(silent.find('[data-test="clear-warning"]').exists()).toBe(true)
    expect(silent.find('[data-test="clear-items"]').exists()).toBe(false)
  })

  /**
   * One click can cost both things, and then it says both. Clicking Κουζίνα on Επιδόρπια takes that route away AND
   * sweeps the partial Μπαρ column up to `all`; the title is the destructive one, because that is the loss the
   * owner has least chance of noticing afterwards.
   */
  it('says both when a click both clears a column and sweeps a partial one', async () => {
    const w = await mountMatrix()

    await cellsOf(w, 20)[0].trigger('click')

    expect(w.find('[data-test="clear-warning"]').text()).toContain('Επιδόρπια')
    expect(w.find('[data-test="clear-items"]').text()).toBe('11 προϊόντα χάνουν αυτή τη δρομολόγηση.')
    expect(w.find('[data-test="sweep-warning"]').text()).toContain('Μπαρ')
    // Both costs in one dialog, and the destructive words win: that is the loss the owner has least chance of
    // noticing afterwards.
    expect(w.find('.bo-modal__title').text()).toBe(copy.clear.title)
    expect(w.find('[data-test="sweep-confirm"]').text()).toBe(copy.clear.yes)
    expect(w.find('[data-test="sweep-confirm"]').classes()).toContain('bo-btn--danger')

    api.put.mockResolvedValue(written(20, 'Επιδόρπια', cells('none', 'all', 'none')))
    await w.find('[data-test="sweep-confirm"]').trigger('click')
    await flushPromises()

    // The sweep's direction is unchanged: the partial sibling goes to `all`, never dropped.
    expect(api.put).toHaveBeenCalledWith('/admin/api/printer-routes/20', { printerIds: [2], columnIds: [1, 2, 3] })
  })

  // P12 — decision 6. Copying a `none` cell CLEARS the target; this is not a merge, and the confirmation is the
  // only place that can say so.
  it('confirms apply-all, and the confirmation says it can clear a target', async () => {
    const w = await mountMatrix()

    await w.find('[data-test="apply-all"]').trigger('click')
    const warning = w.find('[data-test="apply-warning"]').text()

    expect(warning).toContain('σβήνει')
    expect(warning).toContain('θα πάψει να τυπώνεται')
    expect(warning).toContain('Δεν είναι συγχώνευση')
    expect(api.post).not.toHaveBeenCalled()

    await w.find('[data-test="apply-cancel"]').trigger('click')
    await flushPromises()
    expect(api.post).not.toHaveBeenCalled()
    expect(w.find('[data-test="apply-warning"]').exists()).toBe(false)
  })

  // P13 — decision 5: `sections` and `items` count what was WRITTEN, not what changed.
  it('applies the routing to the other menus and reports what was written', async () => {
    const w = await mountMatrix()
    api.post.mockResolvedValue({ sections: 5, items: 42, skipped: [] })

    await w.find('[data-test="apply-all"]').trigger('click')
    await w.find('[data-test="apply-confirm"]').trigger('click')
    await flushPromises()

    expect(api.post).toHaveBeenCalledWith('/admin/api/printer-routes/apply-all', { menuId: 7 })
    const toast = document.querySelector('.bo-toast').textContent
    expect(toast).toBe('5 κατηγορίες ενημερώθηκαν · 42 προϊόντα ενημερώθηκαν')
    expect(toast).not.toMatch(/άλλαξ/)
    expect(w.find('[data-test="skipped"]').exists()).toBe(false)
  })

  it('says so when apply-all wrote nothing at all', async () => {
    const w = await mountMatrix()
    api.post.mockResolvedValue({ sections: 0, items: 0, skipped: [] })

    await w.find('[data-test="apply-all"]').trigger('click')
    await w.find('[data-test="apply-confirm"]').trigger('click')
    await flushPromises()

    expect(document.querySelector('.bo-toast').textContent).toBe(copy.toast.nothing)
  })

  // P14/P15 — three machine keys, mapped here and nowhere else, each naming its own remedy. The keys are asserted
  // as the literals they travel as: a constant would have passed any rename of them.
  it('names the sections apply-all skipped, and what to do about each', async () => {
    const w = await mountMatrix()
    api.post.mockResolvedValue({
      sections: 2,
      items: 9,
      skipped: [
        { name: 'Επιδόρπια', reason: 'partial_source' },
        { name: 'Σαλάτες', reason: 'partial_target' },
        { name: 'Μπύρες', reason: 'disagreeing_namesakes' },
      ],
    })

    await w.find('[data-test="apply-all"]').trigger('click')
    await w.find('[data-test="apply-confirm"]').trigger('click')
    await flushPromises()

    const lines = w.findAll('[data-test="skipped-row"]').map((l) => l.text())
    expect(lines).toHaveLength(3)
    // The order the endpoint published, which is the source menu's category order.
    expect(lines[0]).toContain('Επιδόρπια')
    expect(lines[1]).toContain('Σαλάτες')
    expect(lines[2]).toContain('Μπύρες')

    // Three different remedies: route the items one by one, decide which pattern wins, rename one namesake.
    expect(lines[0]).toContain('ένα-ένα')
    expect(lines[1]).toContain('ποιο από τα δύο μοτίβα')
    expect(lines[2]).toContain('μετονομάστε')
    // Three distinct sentences: one flag worded three ways would have passed everything above.
    expect(new Set(lines).size).toBe(3)

    // The copy really is keyed by the wire's own strings.
    expect(lines[0]).toContain(copy.reason.partial_source)
    expect(lines[1]).toContain(copy.reason.partial_target)
    expect(lines[2]).toContain(copy.reason.disagreeing_namesakes)
    // And the counts are still reported, because 2 categories were written.
    expect(document.querySelector('.bo-toast').textContent).toBe('2 κατηγορίες ενημερώθηκαν · 9 προϊόντα ενημερώθηκαν')
  })

  it('still names a category when the reason is one this page does not know', async () => {
    const w = await mountMatrix()
    api.post.mockResolvedValue({ sections: 0, items: 0, skipped: [{ name: 'Ορεκτικά', reason: 'something_new' }] })

    await w.find('[data-test="apply-all"]').trigger('click')
    await w.find('[data-test="apply-confirm"]').trigger('click')
    await flushPromises()

    const line = w.find('[data-test="skipped-row"]').text()
    expect(line).toContain('Ορεκτικά')
    expect(line).toContain(copy.reason.unknown)
    expect(line).not.toContain('something_new')
  })

  // P20 — Task 8's `--bo-unrouted-bg`: the one row the owner most needs to notice.
  it('marks a category that prints nowhere, and does not confuse it with one that has no items', async () => {
    const w = await mountMatrix()

    expect(row(w, 30).classes()).toContain('is-unrouted')
    expect(row(w, 30).find('[data-test="row-nowhere"]').text()).toBe(copy.nowhere)
    expect(row(w, 10).classes()).not.toContain('is-unrouted')
    expect(row(w, 50).classes()).not.toContain('is-unrouted')
    // Nothing prints here either, but there is nothing to route: an item-less category is not an unrouted one.
    expect(row(w, 40).classes()).not.toContain('is-unrouted')
    expect(row(w, 40).find('[data-test="row-nowhere"]').exists()).toBe(false)
  })

  // P17 — an unusable `?menu=` is not an error: the endpoint opens on the first menu with 200 and says which, so
  // the address is corrected rather than left lying.
  it('writes back the menu the server opened on when the url asked for one it cannot use', async () => {
    window.history.replaceState(null, '', '/admin/printers?tab=routing&menu=999')
    const w = await mountMatrix()

    expect(api.get).toHaveBeenCalledWith('/admin/api/printer-routes?menu=999')
    expect(window.location.search).toBe('?tab=routing&menu=7')
    expect(w.findAll('[data-test="row"]')).toHaveLength(6)
  })

  // P22
  it('re-reads the grid for another menu and puts it in the url', async () => {
    const w = await mountMatrix()
    api.get.mockResolvedValue(payload({ menuId: 8, rows: [{ sectionId: 90, name: 'Λευκά', itemCount: 3, cells: cells('none', 'all', 'none') }] }))

    await w.findAll('.bo-segmented__btn')[1].trigger('click')
    await flushPromises()

    expect(api.get).toHaveBeenLastCalledWith('/admin/api/printer-routes?menu=8')
    expect(window.location.search).toBe('?tab=routing&menu=8')
    expect(w.findAll('[data-test="row-name"]').map((r) => r.text())).toEqual(['Λευκά'])
  })

  it('offers no grid and no apply-all when the install has no menus, or no column to route to', async () => {
    const noMenus = await mountMatrix({ menuId: null, menus: [], printers: printers(), rows: [] })
    expect(noMenus.find('.bo-card--dashed').text()).toBe(copy.noMenus)
    expect(noMenus.find('[data-test="apply-all"]').attributes('disabled')).toBeDefined()
    expect(noMenus.find('.bo-routes').exists()).toBe(false)

    const noColumns = await mountMatrix(payload({ printers: [] }))
    expect(noColumns.find('.bo-card--dashed').text()).toBe(copy.noColumns)
    expect(noColumns.find('.bo-routes').exists()).toBe(false)
  })

  it('offers no apply-all when there is only one menu to apply it to', async () => {
    const w = await mountMatrix(payload({ menus: [{ id: 7, name: 'À la carte' }] }))

    expect(w.find('[data-test="apply-all"]').attributes('disabled')).toBeDefined()
  })
})

describe('PrintersApp tabs', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    api.get.mockReset()
    window.history.replaceState(null, '', '/admin/printers')
  })

  const printer = () => ({
    id: 1, name: 'Κουζίνα', role: 'kitchen', health: 'neverSeen', lastSeenAt: null, lastStatus: null, lastError: null,
    isActive: true, printerType: 'server_direct_print', printerAddress: '10.0.0.21', routeNames: ['Σαλάτες'],
    queued: { pending: 0, failed: 0, retryable: 0 },
  })

  const mountApp = () => mount(PrintersApp, { props: { printers: [printer()], endpointKeyed: false }, attachTo: document.body })

  // P16 — the matrix is not read until its tab is opened: the page's props are the printers payload and carry no
  // grid, so a page that never leaves tab 1 costs no query.
  it('opens on the printers tab and reads no grid until the routing tab is picked', async () => {
    const w = mountApp()
    await flushPromises()

    expect(w.findAll('.bo-tab')).toHaveLength(2)
    expect(w.findAll('.bo-tab').map((t) => t.text())).toEqual([el.printers.tabs.printers, el.printers.tabs.routing])
    expect(w.findAll('.bo-printer')).toHaveLength(1)
    expect(w.find('.bo-routes').exists()).toBe(false)
    expect(api.get).not.toHaveBeenCalled()

    api.get.mockResolvedValue(payload())
    await w.findAll('.bo-tab')[1].trigger('click')
    await flushPromises()

    expect(window.location.search).toBe('?tab=routing&menu=7')
    expect(api.get).toHaveBeenCalledWith('/admin/api/printer-routes')
    expect(w.findAll('[data-test="row"]')).toHaveLength(6)
    expect(w.findAll('.bo-printer')).toHaveLength(0)
  })

  // P16/P18 — all three parameters are the page's state, and the drawer still opens from the url.
  it('keeps the tab, the menu and the open printer in the url', async () => {
    window.history.replaceState(null, '', '/admin/printers?tab=routing&printer=1')
    api.get.mockResolvedValue(payload())
    const w = mountApp()
    await flushPromises()

    expect(w.find('.bo-routes').exists()).toBe(true)
    expect(w.find('.bo-drawer [data-test="name"]').element.value).toBe('Κουζίνα')
    expect(window.location.search).toBe('?tab=routing&printer=1&menu=7')

    await w.findAll('.bo-tab')[0].trigger('click')
    expect(window.location.search).toBe('?printer=1&menu=7')
    expect(w.find('.bo-routes').exists()).toBe(false)
  })
})
