import { describe, it, expect, vi, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import ActionSheet from './ActionSheet.vue'
import { payloadFixture } from './fixtures.js'

const p = payloadFixture()
const byId = (id) => p.reservations.find((r) => r.id === id)
let mounted
function open(id, extra = {}) {
  const handlers = {
    onStatus: vi.fn(() => Promise.resolve({ ok: true })),
    onTables: vi.fn(() => Promise.resolve({ ok: true })),
  }
  mounted = mount(ActionSheet, { props: { reservation: byId(id), tables: p.tables, ...handlers, ...extra }, attachTo: document.body })
  return { w: mounted, ...handlers }
}
const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const acts = (w) => w.findAll('[data-testid^="act-"]').map((b) => b.attributes('data-testid').slice(4))
afterEach(() => { mounted?.unmount(); mounted = undefined })

describe('ActionSheet: the booking and its actions', () => {
  it('titles the sheet with name and time, and sums the booking up', () => {
    const { w } = open(3)
    expect(tid(w, 'sheet-title').text()).toBe('Κατσαρός · 21:00')
    expect(tid(w, 'sheet-sub').text()).toBe('6 άτομα · 4 + 5 · 694 000 0000')
    expect(tid(w, 'sheet-status').text()).toBe('Εκκρεμεί')
    expect(tid(w, 'sheet').attributes('role')).toBe('dialog')
  })

  it('offers every status but the current one, Arrived first, no-show and cancel last, and never a delete', () => {
    const { w } = open(2)
    expect(acts(w)).toEqual(['arrived', 'call', 'edit', 'tables', 'no_show', 'cancelled'])
    expect(w.text()).not.toMatch(/Διαγραφή|Delete/i)
    const arrived = open(1).w
    expect(acts(arrived)).toEqual(['pending', 'call', 'edit', 'tables', 'no_show', 'cancelled'])
  })

  it('words the Arrived action by the table the booking holds, and puts a dead booking "back on the list"', () => {
    expect(tid(open(3).w, 'act-arrived').text()).toBe('Έφτασαν · τραπέζι 4 + 5')
    expect(tid(open(4).w, 'act-arrived').text()).toBe('Έφτασαν · χωρίς τραπέζι ακόμα')
    const dead = open(6).w
    expect(tid(dead, 'act-pending').text()).toBe('Επαναφορά στη λίστα')
    expect(tid(open(1).w, 'act-pending').text()).toBe('Σήμανση ως εκκρεμής')
  })
})

describe('ActionSheet: status', () => {
  it('sets each status through the composable write, and closes once the server accepted it', async () => {
    const { w, onStatus } = open(2)
    await tid(w, 'act-arrived').trigger('click')
    await flushPromises()
    expect(onStatus).toHaveBeenCalledWith('arrived')
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('maps no-show and cancel to their statuses', async () => {
    const a = open(2)
    await tid(a.w, 'act-no_show').trigger('click')
    expect(a.onStatus).toHaveBeenCalledWith('no_show')
    const b = open(2)
    await tid(b.w, 'act-cancelled').trigger('click')
    expect(b.onStatus).toHaveBeenCalledWith('cancelled')
    const c = open(6)
    await tid(c.w, 'act-pending').trigger('click')
    expect(c.onStatus).toHaveBeenCalledWith('pending')
  })

  it('stays open when the write is refused', async () => {
    const { w, onStatus } = open(2, { onStatus: vi.fn(() => Promise.resolve({ ok: false })) })
    await tid(w, 'act-arrived').trigger('click')
    await flushPromises()
    expect(w.emitted('close')).toBeUndefined()
  })
})

describe('ActionSheet: tables', () => {
  it('opens a table picker marking the held tables, and toggling one writes the whole new set', async () => {
    const { w, onTables } = open(3)
    expect(tid(w, 'act-tables').text()).toBe('Αλλαγή τραπεζιού')
    await tid(w, 'act-tables').trigger('click')
    expect(tid(w, 'sheet-chip-4').attributes('aria-pressed')).toBe('true')
    expect(tid(w, 'sheet-chip-5').attributes('aria-pressed')).toBe('true')
    expect(tid(w, 'sheet-chip-6').attributes('aria-pressed')).toBe('false')
    await tid(w, 'sheet-chip-6').trigger('click')
    expect(onTables).toHaveBeenLastCalledWith(['4', '5', '6'])
    await tid(w, 'sheet-chip-4').trigger('click')
    expect(onTables).toHaveBeenLastCalledWith(['5'])
  })

  it('assigns a first table to a booking that has none, and the sheet stays open for more', async () => {
    const { w, onTables } = open(4)
    expect(tid(w, 'act-tables').text()).toBe('Ανάθεση τραπεζιού')
    await tid(w, 'act-tables').trigger('click')
    await tid(w, 'sheet-chip-2').trigger('click')
    expect(onTables).toHaveBeenCalledWith(['2'])
    expect(w.emitted('close')).toBeUndefined()
  })

  it('goes back to the actions on Έτοιμο', async () => {
    const { w } = open(4)
    await tid(w, 'act-tables').trigger('click')
    expect(tid(w, 'act-arrived').exists()).toBe(false)
    await tid(w, 'sheet-back').trigger('click')
    expect(tid(w, 'act-arrived').exists()).toBe(true)
  })
})

describe('ActionSheet: edit, call, close', () => {
  it('opens the form: emits edit with the booking id', async () => {
    const { w } = open(2)
    await tid(w, 'act-edit').trigger('click')
    expect(w.emitted('edit')).toEqual([[2]])
  })

  it('calls the guest with a tel: link stripped of spaces', () => {
    const { w } = open(2)
    expect(tid(w, 'act-call').attributes('href')).toBe('tel:6940000000')
    expect(tid(w, 'act-call').text()).toBe('Κλήση 694 000 0000')
  })

  it('closes from the Close button and from the scrim', async () => {
    const { w } = open(2)
    await tid(w, 'sheet-close').trigger('click')
    await tid(w, 'sheet-scrim').trigger('click')
    expect(w.emitted('close')).toHaveLength(2)
  })
})
