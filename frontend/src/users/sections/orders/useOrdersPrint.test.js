import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { ref } from 'vue'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

import { api } from '../../lib/api.js'
import { PRINT_JOBS_URL } from '../../lib/ticketPrint.js'
import { useOrdersPrint, pickBillPrinter, rememberBillPrinter, receiptPrinters } from './useOrdersPrint.js'
import { ticketsFor } from './billTicket.js'
import { boardFixture, orderFixture, twoFamilyOrder, line } from './fixtures.js'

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

const board = () => ref(boardFixture({ printers: [{ id: 1, name: 'Κουζίνα', isReceiptPrinter: false }, { id: 2, name: 'Receipts', isReceiptPrinter: true }, { id: 3, name: 'Μπαρ', isReceiptPrinter: false }] }))
const jobs = () => api.post.mock.calls.filter(([url]) => url === PRINT_JOBS_URL).map(([, body]) => body)

beforeEach(() => {
  api.post.mockReset()
  api.post.mockResolvedValue({ id: 1 })
  installGlobals()
})
afterEach(() => { delete window.drawReceiptOnCanvas; delete window.epson })

describe('useOrdersPrint.printRound', () => {
  it('shapes entries, header and helpers from the CURRENT order payload', async () => {
    const order = ref(orderFixture())
    const { printRound } = useOrdersPrint(board(), order)
    await printRound(31, [1, 2], '')
    const [, printer, entries, header, helpers] = draw.mock.calls[0]
    expect(printer).toEqual({ id: 1, name: 'Κουζίνα', isReceiptPrinter: false })
    expect(entries[1]).toMatchObject({
      timing: 1, quantity: 1, weight: null, notes: 'σάλτσα στο πλάι', family: 1, menuItemPrice: 7.5,
      menuItem: { menuPosition: 1, translations: [{ name: 'Σαλάτα', language: 'el' }], printers: [{ id: 1 }] },
      orderEntryExtras: [{ name: 'Χωρίς κρεμμύδι' }],
    })
    expect(header).toEqual({ waiterName: 'Μαρία Παπαδάκη', label: '', tableName: '7', adults: 4, minors: 2, notes: '' })
    expect(helpers.hasManyFamilies).toBe(false)
    expect(helpers.getTranslation(entries[0].menuItem, 'el')).toEqual({ name: 'Ψωμί & ντιπ' })
    expect(helpers.getTranslation(entries[0].menuItem, 'en')).toEqual({ name: 'Ψωμί & ντιπ' })
    expect(helpers.calculateOrderEntryPrice(entries[0])).toBe(9)
  })

  it('a drink is timing 6; a zero-unit line still reaches a receipt printer; many families flag the ticket', async () => {
    const order = ref(orderFixture({ families: [{ n: 1 }, { n: 2 }], rounds: [{ id: 40, number: 3, note: 'μαζί', lines: [line(50, 'Κρασί', { isDrink: true, unit: 0, total: 0, printerIds: [3] })] }] }))
    const { printRound } = useOrdersPrint(board(), order)
    const out = await printRound(40, [50], 'EXTRA')
    const [, , entries, header, helpers] = draw.mock.calls[0]
    expect(entries[0].timing).toBe(6)
    expect(entries[0].menuItemPrice).toBe(1)
    expect(header).toMatchObject({ label: 'EXTRA', notes: 'μαζί' })
    expect(helpers.hasManyFamilies).toBe(true)
    expect(jobs().map((j) => j.printer)).toEqual(['Receipts', 'Μπαρ'])
    expect(jobs()[1]).toEqual({ printer: 'Μπαρ', xml: '<epos/>', title: 'Μπαρ · Τραπέζι 7 · γύρος 3' })
    expect(out).toEqual({ queued: 2, failed: 0 })
  })

  it('skips a printer the composer gives nothing to', async () => {
    const { printRound } = useOrdersPrint(board(), ref(orderFixture()))
    await printRound(31, [1], '')
    expect(jobs().map((j) => j.printer)).toEqual(['Κουζίνα', 'Receipts'])
  })

  it('labels FIRE and takes its round number from the named round', async () => {
    const { printRound } = useOrdersPrint(board(), ref(orderFixture()))
    await printRound(32, [7, 8], 'FIRE')
    expect(draw.mock.calls[0][3]).toMatchObject({ label: 'FIRE', notes: 'μετά το κυρίως' })
    expect(jobs()[0].title).toBe('Κουζίνα · Τραπέζι 7 · γύρος 2')
  })

  it('records a failed queue per printer, never throws, and Print again retries just that ticket', async () => {
    api.post.mockImplementation((url, body) => (body.printer === 'Receipts' ? Promise.reject(new Error('down')) : Promise.resolve({})))
    const p = useOrdersPrint(board(), ref(orderFixture()))
    const out = await p.printRound(31, [1, 2], '')
    expect(out).toEqual({ queued: 1, failed: 1 })
    expect(p.failures.value.map((f) => f.printerName)).toEqual(['Receipts'])

    api.post.mockClear()
    api.post.mockResolvedValue({})
    expect(await p.failures.value[0].retry()).toBe(true)
    expect(jobs()).toEqual([{ printer: 'Receipts', xml: '<epos/>', title: 'Receipts · Τραπέζι 7 · γύρος 1' }])
    expect(p.failures.value).toEqual([])
  })

  it('a composer that will not load fails every printer, quietly', async () => {
    delete window.drawReceiptOnCanvas
    delete window.epson
    const realAppend = document.head.appendChild.bind(document.head)
    const spy = vi.spyOn(document.head, 'appendChild').mockImplementation((el) => { realAppend(el); el.dispatchEvent(new Event('error')); return el })
    const p = useOrdersPrint(board(), ref(orderFixture()))
    const out = await p.printRound(31, [1], '')
    spy.mockRestore()
    expect(out.failed).toBe(3)
    expect(p.failures.value).toHaveLength(3)
    p.dismiss(p.failures.value[0].id)
    expect(p.failures.value).toHaveLength(2)
  })

  it('nothing to print: no lines, no jobs', async () => {
    const { printRound } = useOrdersPrint(board(), ref(orderFixture()))
    expect(await printRound(31, [4], '')).toEqual({ queued: 0, failed: 0 }) // quantity 0
    expect(draw).not.toHaveBeenCalled()
  })
})

describe('useOrdersPrint.reprintRound', () => {
  it('prints the round\'s live, non-held lines, labelled REPRINT', async () => {
    const { reprintRound } = useOrdersPrint(board(), ref(orderFixture()))
    await reprintRound(32)
    const [, , entries, header] = draw.mock.calls[0]
    expect(header.label).toBe('REPRINT')
    expect(entries.map((e) => e.menuItem.translations[0].name)).toEqual(['Κρασί χύμα', 'Νερό 1L'])
  })

  it('drops zero-quantity lines', async () => {
    const { reprintRound } = useOrdersPrint(board(), ref(orderFixture()))
    await reprintRound(31)
    expect(draw.mock.calls[0][2].map((e) => e.quantity)).toEqual([2, 1, 1])
  })
})

describe('useOrdersPrint.printLineUnits', () => {
  it('prints JUST the added units of the line, labelled EXTRA, under the line\'s own round', async () => {
    const order = ref(orderFixture())
    order.value.rounds[0].lines[0] = line(1, 'Ψωμί & ντιπ', { quantity: 5, total: 2250, unit: 450 })
    const { printLineUnits } = useOrdersPrint(board(), order)
    const out = await printLineUnits(1, 3, 'EXTRA')
    const [, , entries, header] = draw.mock.calls[0]
    expect(entries).toHaveLength(1)
    expect(entries[0]).toMatchObject({ quantity: 3, totalCents: 1350, menuItemPrice: 4.5 })
    expect(entries[0].menuItem.translations[0].name).toBe('Ψωμί & ντιπ')
    expect(header).toMatchObject({ label: 'EXTRA', tableName: '7', notes: '' })
    expect(jobs()[0].title).toBe('Κουζίνα · Τραπέζι 7 · γύρος 1')
    expect(out).toEqual({ queued: 2, failed: 0 })
  })

  it('defaults to EXTRA; an unknown line or a non-positive count prints nothing', async () => {
    const { printLineUnits } = useOrdersPrint(board(), ref(orderFixture()))
    await printLineUnits(2, 1)
    expect(draw.mock.calls[0][3].label).toBe('EXTRA')
    draw.mockClear()
    expect(await printLineUnits(999, 1)).toEqual({ queued: 0, failed: 0 })
    expect(await printLineUnits(2, 0)).toEqual({ queued: 0, failed: 0 })
    expect(draw).not.toHaveBeenCalled()
  })

  it('a failed queue lands in failures like any ticket', async () => {
    api.post.mockImplementation((url, body) => (body.printer === 'Κουζίνα' ? Promise.reject(new Error('down')) : Promise.resolve({})))
    const p = useOrdersPrint(board(), ref(orderFixture()))
    const out = await p.printLineUnits(2, 1)
    expect(out).toEqual({ queued: 1, failed: 1 })
    expect(p.failures.value.map((f) => f.printerName)).toEqual(['Κουζίνα'])
  })
})

describe('useOrdersPrint.printBill', () => {
  function drawableCanvas() {
    HTMLCanvasElement.prototype.getContext = vi.fn(function () {
      return {
        canvas: this,
        measureText: (x) => ({ width: String(x).length * 12 }),
        fillText: vi.fn(), fillRect: vi.fn(), beginPath: vi.fn(), moveTo: vi.fn(), lineTo: vi.fn(), stroke: vi.fn(),
      }
    })
  }
  beforeEach(drawableCanvas)

  it('queues every ticket × copies to the chosen printer by NAME, titled «Λογαριασμός · Τραπέζι <t>» (+ family)', async () => {
    const order = ref(twoFamilyOrder())
    const { printBill } = useOrdersPrint(board(), order)
    const models = ticketsFor(order.value, { mode: 'family', familyNs: [1, 2] })
    const r = await printBill(models, { printerId: 2, copies: 2 })
    expect(r).toEqual({ queued: 4, failed: 0 })
    expect(jobs().map((j) => [j.printer, j.title, j.xml])).toEqual([
      ['Receipts', 'Λογαριασμός · Τραπέζι 5 · Οικογένεια A', '<epos/>'],
      ['Receipts', 'Λογαριασμός · Τραπέζι 5 · Οικογένεια A', '<epos/>'],
      ['Receipts', 'Λογαριασμός · Τραπέζι 5 · Οικογένεια B', '<epos/>'],
      ['Receipts', 'Λογαριασμός · Τραπέζι 5 · Οικογένεια B', '<epos/>'],
    ])
    await printBill(ticketsFor(order.value, { mode: 'one' }), { printerId: 2 })
    expect(jobs()[4].title).toBe('Λογαριασμός · Τραπέζι 5')
  })

  it('onFirstQueued runs exactly once per call', async () => {
    const order = ref(twoFamilyOrder())
    const { printBill } = useOrdersPrint(board(), order)
    const stamp = vi.fn(async () => ({ ok: true }))
    await printBill(ticketsFor(order.value, { mode: 'family', familyNs: [1, 2] }), { printerId: 2, copies: 3, onFirstQueued: stamp })
    expect(jobs()).toHaveLength(6)
    expect(stamp).toHaveBeenCalledTimes(1)
  })

  it('a refused ticket lands in failures; its retry queues it and only then fires onFirstQueued', async () => {
    api.post.mockRejectedValue(new Error('down'))
    const order = ref(twoFamilyOrder())
    const { printBill, failures } = useOrdersPrint(board(), order)
    const stamp = vi.fn()
    const r = await printBill(ticketsFor(order.value, { mode: 'one' }), { printerId: 2, onFirstQueued: stamp })
    expect(r).toEqual({ queued: 0, failed: 1 })
    expect(stamp).not.toHaveBeenCalled()
    expect(failures.value).toHaveLength(1)
    expect(failures.value[0].printerName).toBe('Receipts')
    api.post.mockResolvedValue({ id: 2 })
    expect(await failures.value[0].retry()).toBe(true)
    expect(stamp).toHaveBeenCalledTimes(1)
    expect(failures.value).toHaveLength(0)
  })

  it('an unknown printer or nothing to print queues nothing', async () => {
    const order = ref(twoFamilyOrder())
    const { printBill } = useOrdersPrint(board(), order)
    expect(await printBill(ticketsFor(order.value, { mode: 'one' }), { printerId: 99 })).toEqual({ queued: 0, failed: 0 })
    expect(await printBill([], { printerId: 2 })).toEqual({ queued: 0, failed: 0 })
    expect(jobs()).toHaveLength(0)
  })
})

describe('bill printer choice', () => {
  const printers = [{ id: 2, name: 'Receipts', isReceiptPrinter: true }, { id: 4, name: 'Ταμείο', isReceiptPrinter: true }]
  afterEach(() => { vi.restoreAllMocks(); window.localStorage.clear() })

  it('receiptPrinters keeps the receipt printers only', () => {
    expect(receiptPrinters(boardFixture()).map((p) => p.name)).toEqual(['Receipts'])
  })

  it('the remembered printer when it is still listed, else the first, else null', () => {
    expect(pickBillPrinter(printers).id).toBe(2)
    rememberBillPrinter(4)
    expect(pickBillPrinter(printers).id).toBe(4)
    rememberBillPrinter(77)
    expect(pickBillPrinter(printers).id).toBe(2)
    expect(pickBillPrinter([])).toBeNull()
  })

  it('storage that throws is the first printer, never an error', () => {
    vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => { throw new Error('blocked') })
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => { throw new Error('blocked') })
    expect(() => rememberBillPrinter(4)).not.toThrow()
    expect(pickBillPrinter(printers).id).toBe(2)
  })
})
