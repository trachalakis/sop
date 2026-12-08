import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import MenuView from './MenuView.vue'
import { menuFixture, orderFixture, line } from './fixtures.js'
import { STORAGE_PREFIX } from './draftStore.js'

const nb = (s) => s.replace(/ /g, ' ')
const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const items = (w) => w.findAll('[data-testid="menu-item"]')
const itemNamed = (w, name) => items(w).find((x) => x.find('.ord-item__name').text() === name)
const cat = (w, name) => w.findAll('[data-testid="category"]').find((x) => x.text().startsWith(name))
const stored = (id = 7) => JSON.parse(window.sessionStorage.getItem(`${STORAGE_PREFIX}${id}`))

/** The answer of a sent round: the order payload with the new round, plus roundId and printLineIds. */
function answer(lines = [line(90, 'Ψωμί & ντιπ', { quantity: 2 })]) {
  const o = orderFixture({ nextRound: 4 })
  o.rounds = [...o.rounds, { id: 33, number: 3, sentAt: o.serverNow, by: 'Μαρία', note: '', lines }]
  return { ...o, roundId: 33, printLineIds: lines.filter((l) => !l.held).map((l) => l.id) }
}

let send
let mounted
const open = (props = {}) => (mounted = mount(MenuView, {
  props: { order: orderFixture(), menu: menuFixture(), send, ...props },
  attachTo: document.body,
}))

beforeEach(() => {
  window.sessionStorage.clear()
  send = vi.fn(async () => ({ ok: true, data: answer() }))
})
afterEach(() => { mounted?.unmount(); document.body.innerHTML = '' })

describe('MenuView: the menu', () => {
  it('header, categories, the first section listed', () => {
    const w = open()
    expect(tid(w, 'menu-kicker').text()).toBe('Τραπέζι 7 · 4 ενήλικες · 2 παιδιά')
    expect(tid(w, 'menu-title').text()).toBe('Προσθήκη ειδών · Γύρος 3')
    expect(w.findAll('[data-testid="category"]').map((c) => c.text())).toEqual(['Ορεκτικά', 'Σχάρα', 'Ποτά'])
    expect(items(w)).toHaveLength(3)
  })

  it('badges: out of stock, must choose (required group or kg), price per kg', async () => {
    const w = open()
    expect(itemNamed(w, 'Καλαμαράκια').find('[data-testid="badge-out"]').exists()).toBe(true)
    expect(itemNamed(w, 'Σαλάτα').find('[data-testid="badge-required"]').exists()).toBe(false)
    await cat(w, 'Σχάρα').trigger('click')
    expect(itemNamed(w, 'Μπιφτέκι').find('[data-testid="badge-required"]').exists()).toBe(true)
    expect(itemNamed(w, 'Τσιπούρα').find('[data-testid="badge-required"]').exists()).toBe(true)
    expect(nb(itemNamed(w, 'Τσιπούρα').find('[data-testid="item-price"]').text())).toBe('30,00 €/κιλό')
  })

  it('a tap adds and merges a plain line; "−" appears only for the current family; badges count', async () => {
    const w = open()
    const bread = () => itemNamed(w, 'Ψωμί & ντιπ')
    expect(bread().find('[data-testid="item-minus"]').exists()).toBe(false)
    await bread().find('[data-testid="item-tap"]').trigger('click')
    await bread().find('[data-testid="item-tap"]').trigger('click')
    expect(bread().find('[data-testid="badge-in-round"]').text()).toBe('2 στον γύρο')
    expect(cat(w, 'Ορεκτικά').find('[data-testid="category-badge"]').text()).toBe('2')
    expect(bread().find('[data-testid="item-minus"]').exists()).toBe(true)
    expect(stored().lines).toHaveLength(1)
    expect(stored().lines[0].quantity).toBe(2)

    await tid(w, 'family-add').trigger('click') // family B, selected
    expect(tid(w, 'family-2').attributes('aria-selected')).toBe('true')
    expect(bread().find('[data-testid="item-minus"]').exists()).toBe(false)
    await bread().find('[data-testid="item-tap"]').trigger('click')
    expect(stored().lines.map((l) => [l.family, l.quantity])).toEqual([[1, 2], [2, 1]])
    expect(tid(w, 'family-1').text()).toBe('A2')
    expect(tid(w, 'family-2').text()).toBe('B1')
    await bread().find('[data-testid="item-minus"]').trigger('click')
    expect(stored().lines.map((l) => [l.family, l.quantity])).toEqual([[1, 2]])
  })

  it('out of stock: a tap does nothing and the pencil is disabled', async () => {
    const w = open()
    const out = itemNamed(w, 'Καλαμαράκια')
    await out.find('[data-testid="item-tap"]').trigger('click')
    expect(out.find('[data-testid="item-pencil"]').attributes('disabled')).toBeDefined()
    expect(tid(w, 'options-sheet').exists()).toBe(false)
    expect(tid(w, 'to-review').exists()).toBe(false)
    expect(tid(w, 'footer-empty').exists()).toBe(true)
  })

  it('a required group or a kg item opens the sheet on a tap; the pencil always opens it to add', async () => {
    const w = open()
    await cat(w, 'Σχάρα').trigger('click')
    await itemNamed(w, 'Μπιφτέκι').find('[data-testid="item-tap"]').trigger('click')
    expect(tid(w, 'options-sheet').exists()).toBe(true)
    await tid(w, 'opt-close').trigger('click')
    await itemNamed(w, 'Τσιπούρα').find('[data-testid="item-tap"]').trigger('click')
    expect(tid(w, 'opt-weight').exists()).toBe(true)
    await tid(w, 'opt-close').trigger('click')
    await cat(w, 'Ορεκτικά').trigger('click')
    await itemNamed(w, 'Ψωμί & ντιπ').find('[data-testid="item-pencil"]').trigger('click')
    expect(tid(w, 'options-sheet').exists()).toBe(true)
  })

  it('each sheet save is its own line; editing from review updates that line', async () => {
    const w = open()
    await cat(w, 'Σχάρα').trigger('click')
    for (let i = 0; i < 2; i++) {
      await itemNamed(w, 'Τσιπούρα').find('[data-testid="item-tap"]').trigger('click')
      await tid(w, 'opt-weight').setValue('350')
      await tid(w, 'opt-save').trigger('click')
    }
    expect(stored().lines.map((l) => [l.itemId, l.weight, l.plain])).toEqual([[602, 350, false], [602, 350, false]])
    await tid(w, 'to-review').trigger('click')
    await w.findAll('[data-testid="review-edit"]')[1].trigger('click')
    expect(tid(w, 'opt-kicker').text()).toBe('Αλλαγή · Γύρος 3 · χρεώνεται στην A')
    await tid(w, 'opt-weight').setValue('500')
    await tid(w, 'opt-save').trigger('click')
    expect(stored().lines.map((l) => l.weight)).toEqual([350, 500])
  })

  it('a stored draft comes back; a line whose item left the menu is dropped; a garbled store is ignored', () => {
    window.sessionStorage.setItem(`${STORAGE_PREFIX}7`, JSON.stringify({
      lines: [
        { key: 'l1', itemId: 501, family: 1, quantity: 3, hold: false, note: '', weight: null, choiceIds: [], plain: true },
        { key: 'l2', itemId: 999, family: 1, quantity: 1, hold: false, note: '', weight: null, choiceIds: [], plain: true },
      ],
      families: [], note: 'x', clientKey: 'k-1', seq: 2,
    }))
    const w = open()
    expect(itemNamed(w, 'Ψωμί & ντιπ').find('[data-testid="badge-in-round"]').text()).toBe('3 στον γύρο')
    expect(stored().lines.map((l) => l.itemId)).toEqual([501])
    mounted.unmount()

    window.sessionStorage.setItem(`${STORAGE_PREFIX}7`, '{"lines":"nope"}')
    const w2 = open()
    expect(tid(w2, 'footer-empty').exists()).toBe(true)
  })

  it('sessionStorage throwing does not break the view', async () => {
    const get = vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => { throw new Error('denied') })
    const set = vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => { throw new Error('denied') })
    try {
      const w = open()
      await itemNamed(w, 'Ψωμί & ντιπ').find('[data-testid="item-tap"]').trigger('click')
      expect(itemNamed(w, 'Ψωμί & ντιπ').find('[data-testid="badge-in-round"]').text()).toBe('1 στον γύρο')
      await tid(w, 'to-review').trigger('click')
      await tid(w, 'send').trigger('click')
      await flushPromises()
      expect(tid(w, 'sent').exists()).toBe(true)
    } finally {
      get.mockRestore()
      set.mockRestore()
    }
  })

  it('menu loading and error states; retry asks for the menu again', async () => {
    expect(tid(open({ menu: null }), 'menu-loading').exists()).toBe(true)
    mounted.unmount()
    const w = open({ menu: null, menuError: true })
    await tid(w, 'menu-retry').trigger('click')
    expect(w.emitted('reload-menu')).toHaveLength(1)
  })

  it('back returns to the table and keeps the draft', async () => {
    const w = open()
    await itemNamed(w, 'Ψωμί & ντιπ').find('[data-testid="item-tap"]').trigger('click')
    await tid(w, 'menu-back').trigger('click')
    expect(w.emitted('back')).toHaveLength(1)
    expect(stored().lines).toHaveLength(1)
  })
})

describe('MenuView: send', () => {
  async function withBread(w, times = 2) {
    for (let i = 0; i < times; i++) await itemNamed(w, 'Ψωμί & ντιπ').find('[data-testid="item-tap"]').trigger('click')
    await tid(w, 'to-review').trigger('click')
  }

  it('the review button shows count and total; send posts the body with a clientKey', async () => {
    const w = open()
    await itemNamed(w, 'Ψωμί & ντιπ').find('[data-testid="item-tap"]').trigger('click')
    expect(nb(tid(w, 'to-review').text())).toBe('Έλεγχος γύρου 3 · 1 είδος4,50 €')
    const key = stored().clientKey
    expect(key).toMatch(/^[0-9a-f-]{36}$/)
    await tid(w, 'to-review').trigger('click')
    await tid(w, 'round-note').setValue('μαζί')
    await tid(w, 'send').trigger('click')
    await flushPromises()
    expect(send).toHaveBeenCalledWith({ clientKey: key, note: 'μαζί', lines: [{ itemId: 501, family: 1, quantity: 1, hold: false, note: '', choiceIds: [] }] })
  })

  it('success: the sent view from the ANSWER, the draft and its storage cleared', async () => {
    send = vi.fn(async () => ({ ok: true, data: answer([line(90, 'Ψωμί', { quantity: 2 }), line(91, 'Γλυκό', { quantity: 1, held: true })]) }))
    const w = open({ printState: { pending: false, queued: 2, failed: 0 } })
    await withBread(w)
    await tid(w, 'send').trigger('click')
    await flushPromises()
    expect(tid(w, 'sent-title').text()).toBe('Ο γύρος 3 στάλθηκε')
    expect(tid(w, 'sent-text').text()).toBe('2 είδη πήγαν στην κουζίνα, 1 είδος σε αναμονή μέχρι να το στείλετε.')
    expect(tid(w, 'sent-print').text()).toBe('2 δελτία μπήκαν στην ουρά εκτύπωσης')
    expect(window.sessionStorage.getItem(`${STORAGE_PREFIX}7`)).toBeNull()
    await tid(w, 'sent-tables').trigger('click')
    expect(w.emitted('tables')).toHaveLength(1)
    await tid(w, 'sent-table').trigger('click')
    expect(w.emitted('back')).toHaveLength(1)
  })

  it('while sending the button is disabled — no double submit', async () => {
    let release
    send = vi.fn(() => new Promise((r) => { release = r }))
    const w = open()
    await withBread(w)
    await tid(w, 'send').trigger('click')
    expect(tid(w, 'send').attributes('disabled')).toBeDefined()
    await tid(w, 'send').trigger('click')
    expect(send).toHaveBeenCalledTimes(1)
    release({ ok: true, data: answer() })
    await flushPromises()
  })

  it('no answer: the draft AND its clientKey are kept, edits wait, and the retry sends the SAME key', async () => {
    send = vi.fn().mockResolvedValueOnce({ ok: false, status: 0, code: 'network', message: 'Δίκτυο', fields: {} })
    const w = open()
    await withBread(w)
    const key = stored().clientKey
    await tid(w, 'send').trigger('click')
    await flushPromises()
    expect(stored().lines).toHaveLength(1)
    expect(stored().clientKey).toBe(key)
    expect(tid(w, 'review-message').text()).toContain('δεν επιβεβαιώθηκε')
    await w.find('[data-testid="review-more"]').trigger('click')
    expect(stored().lines[0].quantity).toBe(2) // unchanged: an unconfirmed round cannot be edited
    expect(tid(w, 'menu-toast').exists()).toBe(true)

    send.mockResolvedValueOnce({ ok: true, data: answer() }) // the server answers the same round (a replay)
    await tid(w, 'send').trigger('click')
    await flushPromises()
    expect(send.mock.calls[1][0].clientKey).toBe(key)
    expect(send.mock.calls[1][0]).toEqual(send.mock.calls[0][0])
    expect(tid(w, 'sent').exists()).toBe(true)
  })

  it('a 422: each sentence lands under its own line, the draft stays and is editable', async () => {
    send = vi.fn(async () => ({ ok: false, status: 422, code: 'validation', message: 'Μη έγκυρες γραμμές παραγγελίας', fields: { 'lines.1': 'Το προϊόν δεν είναι διαθέσιμο' } }))
    const w = open()
    await itemNamed(w, 'Ψωμί & ντιπ').find('[data-testid="item-tap"]').trigger('click')
    await itemNamed(w, 'Σαλάτα').find('[data-testid="item-tap"]').trigger('click')
    await tid(w, 'to-review').trigger('click')
    await tid(w, 'send').trigger('click')
    await flushPromises()
    const lines = w.findAll('[data-testid="review-line"]')
    expect(lines[0].find('[data-testid="review-error"]').exists()).toBe(false)
    expect(lines[1].find('[data-testid="review-error"]').text()).toBe('Το προϊόν δεν είναι διαθέσιμο')
    expect(tid(w, 'review-message').text()).toBe('Μη έγκυρες γραμμές παραγγελίας')
    expect(stored().lines).toHaveLength(2)
    await lines[1].find('[data-testid="review-remove"]').trigger('click')
    expect(stored().lines).toHaveLength(1)
  })

  it('a reassign from review: partial split, toast with OK', async () => {
    const w = open()
    await withBread(w)
    await w.find('[data-testid="review-family"]').trigger('click')
    await tid(w, 'assign-less').trigger('click')
    await tid(w, 'assign-new').trigger('click')
    expect(stored().lines.map((l) => [l.family, l.quantity])).toEqual([[1, 1], [2, 1]])
    expect(tid(w, 'menu-toast').text()).toContain('1× Ψωμί & ντιπ χρεώνεται τώρα στην B')
    await tid(w, 'menu-toast-ok').trigger('click')
    expect(tid(w, 'menu-toast').exists()).toBe(false)
  })
})

describe('MenuView: tablet', () => {
  it('the menu with the review panel beside it, no review button; the sent state covers the panel', async () => {
    const w = open({ wide: true })
    expect(tid(w, 'review-aside').exists()).toBe(true)
    expect(tid(w, 'to-review').exists()).toBe(false)
    expect(tid(w, 'review-empty').exists()).toBe(true)
    await itemNamed(w, 'Ψωμί & ντιπ').find('[data-testid="item-tap"]').trigger('click')
    expect(w.findAll('[data-testid="review-line"]')).toHaveLength(1)
    await tid(w, 'send').trigger('click')
    await flushPromises()
    expect(tid(w, 'sent').exists()).toBe(true)
    expect(tid(w, 'sent-table').text()).toBe('Πίσω στα τραπέζια')
    expect(tid(w, 'menu').exists()).toBe(true)
    await itemNamed(w, 'Ψωμί & ντιπ').find('[data-testid="item-tap"]').trigger('click')
    expect(tid(w, 'sent').exists()).toBe(false)
  })
})
