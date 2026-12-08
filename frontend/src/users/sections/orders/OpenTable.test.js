import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import OpenTable from './OpenTable.vue'
import { freeTable, candidate } from './fixtures.js'

const tables = () => [
  freeTable(1, '1'),
  freeTable(4, '4', { candidates: [candidate(50, 'Παππάς', { time: '21:00', adults: 3, children: 2 })] }),
  freeTable(6, '6', { candidates: [candidate(51, 'Λάμπρου', { time: '20:45', adults: 2, children: 0 }), candidate(52, 'Ζαχαρίου', { time: '21:20', adults: 5, children: 0, hasTable: false })] }),
  freeTable(12, '12', { nextBooking: { time: '21:30', name: 'Νικολάου', people: 8 } }),
]
const open = (extra = {}) => mount(OpenTable, { props: { freeTables: tables(), waiter: 'Μαρία', submit: vi.fn().mockResolvedValue({ ok: true }), ...extra } })
const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const pick = (w, name) => w.findAll('[data-testid="free-table"]').find((b) => b.find('.ord-free__name').text() === name).trigger('click')
const counter = (w, key, which) => w.find(`[data-testid="counter-${key}"] [data-testid="${which}"]`)
const value = (w, key) => w.find(`[data-testid="counter-${key}"] [data-testid="value"]`).text()

describe('OpenTable', () => {
  it('lists free tables with the free count and a booked time; defaults to 2 adults, 0 children', () => {
    const w = open()
    expect(w.text()).toContain('4 ελεύθερα · τα υπόλοιπα είναι πιασμένα')
    expect(w.findAll('[data-testid="free-table"]')).toHaveLength(4)
    expect(tid(w, 'booked').text()).toBe('21:30')
    expect(value(w, 'adults')).toBe('2')
    expect(value(w, 'children')).toBe('0')
  })

  it('no table: the info banner and both buttons disabled, the primary saying why', () => {
    const w = open()
    expect(tid(w, 'note').classes()).toContain('ord-note--info')
    expect(tid(w, 'note').text()).toMatch(/^Διαλέξτε ένα ελεύθερο τραπέζι/)
    expect(tid(w, 'go').attributes('disabled')).toBeDefined()
    expect(tid(w, 'go').text()).toBe('Διαλέξτε τραπέζι')
    expect(tid(w, 'seat').attributes('disabled')).toBeDefined()
  })

  it('zero guests: a warning, and the button asks for a guest', async () => {
    const w = open()
    await pick(w, '1')
    await counter(w, 'adults', 'less').trigger('click')
    await counter(w, 'adults', 'less').trigger('click')
    expect(tid(w, 'note').classes()).toContain('ord-note--warn')
    expect(tid(w, 'note').text()).toMatch(/^Πείτε πόσοι κάθονται/)
    expect(tid(w, 'go').text()).toBe('Προσθέστε τουλάχιστον ένα άτομο')
    expect(tid(w, 'go').attributes('disabled')).toBeDefined()
  })

  it('a table booked later: the booking banner; both buttons work', async () => {
    const w = open()
    await pick(w, '12')
    expect(tid(w, 'note').text()).toBe('Κράτηση 21:30 · Νικολάου, 8. Το τραπέζι είναι ελεύθερο μέχρι τότε.')
    expect(tid(w, 'go').text()).toBe('Άνοιγμα τραπεζιού 12 και προσθήκη ειδών')
    expect(tid(w, 'go').attributes('disabled')).toBeUndefined()
    expect(tid(w, 'seat').attributes('disabled')).toBeUndefined()
  })

  it('ready: names the table, guests and waiter', async () => {
    const w = open()
    await pick(w, '1')
    expect(tid(w, 'note').text()).toBe('Τραπέζι 1 · 2 άτομα · το ανοίγει Μαρία τώρα.')
  })

  it('one candidate: yes/no; buttons blocked until answered; yes pre-fills and sends reservationId', async () => {
    const submit = vi.fn().mockResolvedValue({ ok: true })
    const w = open({ submit })
    await pick(w, '4')
    expect(tid(w, 'question').text()).toContain('Είναι η κράτηση «Παππάς», 21:00, για 5 άτομα;')
    expect(tid(w, 'note').exists()).toBe(false)
    expect(tid(w, 'go').attributes('disabled')).toBeDefined()
    expect(tid(w, 'go').text()).toBe('Απαντήστε πρώτα για την κράτηση')
    expect(tid(w, 'seat').attributes('disabled')).toBeDefined()
    await tid(w, 'yes').trigger('click')
    expect(value(w, 'adults')).toBe('3')
    expect(value(w, 'children')).toBe('2')
    await counter(w, 'adults', 'more').trigger('click') // the waiter can still change it
    await tid(w, 'go').trigger('click')
    expect(submit).toHaveBeenCalledWith({ tableId: 4, adults: 4, children: 2, reservationId: 50 }, 'menu')
  })

  it('one candidate answered No: sends no reservation', async () => {
    const submit = vi.fn().mockResolvedValue({ ok: true })
    const w = open({ submit })
    await pick(w, '4')
    await tid(w, 'no').trigger('click')
    expect(value(w, 'adults')).toBe('2')
    await tid(w, 'seat').trigger('click')
    expect(submit).toHaveBeenCalledWith({ tableId: 4, adults: 2, children: 0, reservationId: null }, 'seat')
  })

  it('several candidates: a single-select list plus "none of these"', async () => {
    const submit = vi.fn().mockResolvedValue({ ok: true })
    const w = open({ submit })
    await pick(w, '6')
    const options = w.findAll('[data-testid="candidate"]')
    expect(options).toHaveLength(2)
    expect(options[1].text()).toContain('Ζαχαρίου · 21:20 · 5 άτομα')
    expect(options[1].text()).toContain('χωρίς τραπέζι')
    expect(tid(w, 'go').attributes('disabled')).toBeDefined()
    await options[1].trigger('click')
    expect(options[1].attributes('aria-checked')).toBe('true')
    expect(value(w, 'adults')).toBe('5')
    await tid(w, 'none').trigger('click')
    expect(options[1].attributes('aria-checked')).toBe('false')
    await tid(w, 'go').trigger('click')
    expect(submit.mock.calls[0][0].reservationId).toBeNull()
  })

  it('no candidates: no question', async () => {
    const w = open()
    await pick(w, '1')
    expect(tid(w, 'question').exists()).toBe(false)
  })

  it('picking another table re-asks the question', async () => {
    const w = open()
    await pick(w, '4')
    await tid(w, 'yes').trigger('click')
    await pick(w, '1')
    await pick(w, '4')
    expect(tid(w, 'yes').attributes('aria-pressed')).toBe('false')
    expect(tid(w, 'go').attributes('disabled')).toBeDefined()
  })

  it('409 taken: the server sentence inline and the selection cleared', async () => {
    const submit = vi.fn().mockResolvedValue({ ok: false, status: 409, code: 'taken', message: 'Το τραπέζι έχει ήδη ανοιχτή παραγγελία' })
    const w = open({ submit })
    await pick(w, '1')
    await tid(w, 'go').trigger('click')
    await flushPromises()
    expect(tid(w, 'error').text()).toBe('Το τραπέζι έχει ήδη ανοιχτή παραγγελία')
    expect(w.findAll('[aria-pressed="true"]')).toHaveLength(0)
    expect(tid(w, 'go').text()).toBe('Διαλέξτε τραπέζι')
  })

  it('back emits back', async () => {
    const w = open()
    await tid(w, 'back').trigger('click')
    expect(w.emitted('back')).toHaveLength(1)
  })
})
