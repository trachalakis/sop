import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { nextTick } from 'vue'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

import { api } from '../../lib/api.js'
import { PRINT_JOBS_URL } from '../../lib/ticketPrint.js'
import { useStaffOrders, DATA_URL } from './useStaffOrders.js'
import { STORAGE_KEY } from './cartStore.js'
import { payload, sentAnswer } from './fixtures.js'

let draw
function installGlobals() {
  // the composer's own routing: a receipt printer takes every priced entry, a kitchen printer the entries routed to it
  draw = vi.fn((ctx, printer, entries) => ({
    orderEntriesCount: printer.isReceiptPrinter ? entries.filter((e) => e.menuItemPrice > 0).length : entries.filter((e) => e.menuItem.printers.some((p) => p.id === printer.id)).length,
    canvasHeight: 300,
  }))
  window.drawReceiptOnCanvas = draw
  window.epson = {
    ePOSBuilder: class {
      COLOR_1 = 1; MODE_MONO = 2; CUT_FEED = 3
      addImage = vi.fn(); addFeedLine = vi.fn(); addCut = vi.fn()
      toString() { return '<epos/>' }
    },
  }
  HTMLCanvasElement.prototype.getContext = vi.fn(() => ({}))
}

const apiError = (status, code, fields = {}, message = 'Σφάλμα') => Object.assign(new Error(message), { status, code, fields })
const orderPosts = () => api.post.mock.calls.filter(([url]) => url === DATA_URL).map(([, body]) => body)
const jobs = () => api.post.mock.calls.filter(([url]) => url === PRINT_JOBS_URL).map(([, body]) => body)
const flush = () => new Promise((r) => setTimeout(r, 0))
const menuItem = (s, id) => s.index.value.get(id).item

function routePost(orderAnswer) {
  api.post.mockImplementation((url) => (url === PRINT_JOBS_URL ? Promise.resolve({ id: 1 }) : orderAnswer()))
}

beforeEach(() => {
  window.sessionStorage.clear()
  api.get.mockReset()
  api.post.mockReset()
  installGlobals()
})
afterEach(() => { delete window.drawReceiptOnCanvas; delete window.epson })

function twoPlatesAndWater(s) {
  s.add(menuItem(s, 901))
  s.add(menuItem(s, 901))
  s.add(menuItem(s, 911))
  s.setNote('χωρίς αλάτι')
}

describe('useStaffOrders: the cart', () => {
  it('a first line gives the cart its clientKey; cart, note and key survive a reload', async () => {
    const s = useStaffOrders(payload())
    expect(s.cart.value.clientKey).toBeNull()
    twoPlatesAndWater(s)
    const key = s.cart.value.clientKey
    expect(key).toMatch(/^[0-9a-f-]{36}$/)
    await nextTick()
    const again = useStaffOrders(payload())
    expect(again.cart.value.clientKey).toBe(key)
    expect(again.cart.value.note).toBe('χωρίς αλάτι')
    expect(again.count.value).toBe(3)
    expect(again.total.value).toBe(630)
  })

  it('a stored line whose item left the menu is dropped on load', async () => {
    const s = useStaffOrders(payload())
    s.add(menuItem(s, 901))
    s.add(menuItem(s, 911))
    await nextTick()
    const menu = payload().menu
    menu.sections[1].items = menu.sections[1].items.filter((i) => i.id !== 911)
    const again = useStaffOrders(payload({ menu }))
    expect(again.cart.value.lines.map((l) => l.itemId)).toEqual([901])
  })

  it('out of stock cannot be added', () => {
    const s = useStaffOrders(payload())
    s.add(menuItem(s, 905))
    expect(s.count.value).toBe(0)
  })
})

describe('useStaffOrders.send', () => {
  it('success: applies the answer, clears cart and storage, shows the sent view, queues the ΑΥΤΟΠΑΡΑΔΟΣΗ ticket', async () => {
    routePost(() => Promise.resolve(sentAnswer()))
    const s = useStaffOrders(payload())
    twoPlatesAndWater(s)
    const key = s.cart.value.clientKey
    await s.send()
    await nextTick()

    expect(orderPosts()).toEqual([{ clientKey: key, note: 'χωρίς αλάτι', lines: [{ itemId: 901, quantity: 2, note: '', choiceIds: [] }, { itemId: 911, quantity: 1, note: '', choiceIds: [] }] }])
    expect(s.cart.value.lines).toEqual([])
    expect(s.cart.value.clientKey).toBeNull()
    expect(window.sessionStorage.getItem(STORAGE_KEY)).toBeNull()
    expect(s.view.value).toBe('sent')
    expect(s.sent.value.total).toBe(630)
    expect(s.data.value.thisMonth.orders).toBe(3)
    expect('order' in s.data.value).toBe(false)

    const [, printer, entries, header, helpers] = draw.mock.calls[0]
    expect(printer).toEqual({ id: 3, name: 'Μπαρ', isReceiptPrinter: false })
    expect(header).toEqual({ label: 'ΑΥΤΟΠΑΡΑΔΟΣΗ', employeeName: 'Μαρία Κ.', notes: 'χωρίς αλάτι' })
    expect(helpers.hasManyFamilies).toBe(false)
    expect(helpers.total).toBe(6.3)
    expect(helpers.getTranslation(entries[0].menuItem, 'el')).toEqual({ name: 'Πιάτο ημέρας' })
    expect(helpers.calculateOrderEntryPrice(entries[0])).toBe(6)
    expect(entries.map((e) => [e.timing, e.family, e.quantity, e.menuItemPrice])).toEqual([[1, 1, 2, 3], [6, 1, 1, 0.3]])
    expect(draw).toHaveBeenCalledTimes(3)
    expect(jobs()).toEqual([
      { printer: 'Μπαρ', xml: '<epos/>', title: 'Αυτοπαράδοση · Μαρία Κ.' },
      { printer: 'Κουζίνα', xml: '<epos/>', title: 'Αυτοπαράδοση · Μαρία Κ.' },
      { printer: 'Receipts', xml: '<epos/>', title: 'Αυτοπαράδοση · Μαρία Κ.' },
    ])
    expect(s.printState.value).toEqual({ pending: false, queued: 3, failed: 0 })
  })

  it('a printer the composer gives no lines to gets no job', async () => {
    routePost(() => Promise.resolve(sentAnswer({ printers: [{ id: 9, name: 'Άλλος', isReceiptPrinter: false }, { id: 3, name: 'Μπαρ', isReceiptPrinter: false }] })))
    const s = useStaffOrders(payload())
    twoPlatesAndWater(s)
    await s.send()
    expect(jobs().map((j) => j.printer)).toEqual(['Μπαρ'])
  })

  it('a failed print is listed and its retry queues just that ticket', async () => {
    let failKitchen = true
    api.post.mockImplementation((url, body) => {
      if (url !== PRINT_JOBS_URL) return Promise.resolve(sentAnswer())
      if (body.printer === 'Κουζίνα' && failKitchen) return Promise.reject(apiError(500, 'error'))
      return Promise.resolve({ id: 1 })
    })
    const s = useStaffOrders(payload())
    twoPlatesAndWater(s)
    await s.send()
    expect(s.printState.value).toEqual({ pending: false, queued: 2, failed: 1 })
    expect(s.failures.value.map((f) => f.printerName)).toEqual(['Κουζίνα'])
    failKitchen = false
    expect(await s.failures.value[0].retry()).toBe(true)
    expect(s.failures.value).toEqual([])
    expect(jobs().filter((j) => j.printer === 'Κουζίνα')).toHaveLength(2)
  })

  it('422: keeps cart and key, puts each lines.<i> sentence on its line', async () => {
    routePost(() => Promise.reject(apiError(422, 'validation', { 'lines.1': 'Το είδος εξαντλήθηκε' })))
    const s = useStaffOrders(payload())
    twoPlatesAndWater(s)
    const key = s.cart.value.clientKey
    const waterKey = s.cart.value.lines[1].key
    await s.send()
    expect(s.cart.value.clientKey).toBe(key)
    expect(s.count.value).toBe(3)
    expect(s.lineErrors.value).toEqual({ [waterKey]: 'Το είδος εξαντλήθηκε' })
    expect(s.inDoubt.value).toBe(false)
    expect(s.view.value).toBe('menu')
    expect(s.toast.value.text).toBe('Κάποια είδη χρειάζονται αλλαγή πριν σταλούν.')
    s.less(menuItem(s, 911))
    expect(s.lineErrors.value).toEqual({})
  })

  it('422 on another field is toasted', async () => {
    routePost(() => Promise.reject(apiError(422, 'validation', { note: 'Η σημείωση πρέπει να έχει έως 255 χαρακτήρες' })))
    const s = useStaffOrders(payload())
    twoPlatesAndWater(s)
    await s.send()
    expect(s.toast.value.text).toBe('Η σημείωση πρέπει να έχει έως 255 χαρακτήρες')
  })

  it('409 conflict: a new key, the cart kept', async () => {
    routePost(() => Promise.reject(apiError(409, 'conflict')))
    const s = useStaffOrders(payload())
    twoPlatesAndWater(s)
    const key = s.cart.value.clientKey
    await s.send()
    expect(s.cart.value.clientKey).not.toBe(key)
    expect(s.cart.value.clientKey).toMatch(/^[0-9a-f-]{36}$/)
    expect(s.count.value).toBe(3)
    expect(s.toast.value.text).toBe('Η αποστολή δεν έγινε δεκτή. Πατήστε ξανά «Αποστολή».')
  })

  for (const [what, err] of [['no answer', apiError(0, 'network')], ['a 5xx', apiError(502, 'error')]]) {
    it(`${what}: keeps cart and key, locks editing, and the retry replays the same key`, async () => {
      let answer = () => Promise.reject(err)
      routePost(() => answer())
      const s = useStaffOrders(payload())
      twoPlatesAndWater(s)
      const key = s.cart.value.clientKey
      await s.send()
      expect(s.inDoubt.value).toBe(true)
      expect(s.locked.value).toBe(true)
      expect(s.cart.value.clientKey).toBe(key)
      s.add(menuItem(s, 912))
      s.clearCart()
      s.setNote('άλλο')
      expect(s.count.value).toBe(3)
      expect(s.cart.value.note).toBe('χωρίς αλάτι')
      await nextTick()
      expect(JSON.parse(window.sessionStorage.getItem(STORAGE_KEY))).toMatchObject({ clientKey: key, inDoubt: true })
      // a reload keeps the doubt
      expect(useStaffOrders(payload()).inDoubt.value).toBe(true)

      answer = () => Promise.resolve({ ...sentAnswer() })
      await s.send()
      expect(orderPosts().map((b) => b.clientKey)).toEqual([key, key])
      expect(orderPosts()[1]).toEqual(orderPosts()[0])
      expect(s.inDoubt.value).toBe(false)
      expect(s.view.value).toBe('sent')
    })
  }

  it('does nothing on an empty cart or while a send is in flight', async () => {
    let resolve
    routePost(() => new Promise((r) => { resolve = r }))
    const s = useStaffOrders(payload())
    await s.send()
    expect(orderPosts()).toHaveLength(0)
    twoPlatesAndWater(s)
    const first = s.send()
    await s.send()
    expect(orderPosts()).toHaveLength(1)
    expect(s.sending.value).toBe(true)
    resolve(sentAnswer())
    await first
    expect(s.sending.value).toBe(false)
  })
})

describe('useStaffOrders: re-read', () => {
  it('re-reads on visibilitychange and applies the payload; a failure leaves the screen', async () => {
    api.get.mockResolvedValueOnce(payload({ thisMonth: { key: '2026-12', label: 'Δεκέμβριος 2026', orders: 5, total: 2000 } }))
    const s = useStaffOrders(payload())
    s.start()
    Object.defineProperty(document, 'visibilityState', { value: 'visible', configurable: true })
    document.dispatchEvent(new Event('visibilitychange'))
    await flush()
    expect(api.get).toHaveBeenCalledWith(DATA_URL)
    expect(s.data.value.thisMonth.orders).toBe(5)
    api.get.mockRejectedValueOnce(apiError(0, 'network'))
    await s.reload()
    expect(s.data.value.thisMonth.orders).toBe(5)
    s.stop()
  })
})
