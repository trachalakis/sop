import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }))

import { api } from '../../lib/api.js'
import { useTakeoutPrint, entryPrice, entriesTotal, PRINT_JOBS_URL } from './useTakeoutPrint.js'

const PRINTERS = [
  { id: 1, name: 'Receipts', printerAddress: 'a', isReceiptPrinter: true },
  { id: 2, name: 'Kitchen', printerAddress: 'b', isReceiptPrinter: false },
  { id: 3, name: 'Bar', printerAddress: 'c', isReceiptPrinter: false },
]

const item = (extra = {}) => ({
  timing: 1, quantity: 2, weight: null, notes: '', menuItemPrice: 5, discount: 0,
  menuItem: { id: 9, price: 5, menuPosition: 1, translations: [{ name: 'Γύρος', language: 'el' }], printers: [{ id: 2 }] },
  orderEntryExtras: [], orderEntryCancellations: [],
  ...extra,
})

let draw
let order
function installGlobals() {
  draw = vi.fn((ctx, printer, entries) => ({
    orderEntriesCount: printer.isReceiptPrinter ? entries.length : entries.filter((e) => e.menuItem.printers.some((p) => p.id === printer.id)).length,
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

const gqlBodies = []
beforeEach(() => {
  api.post.mockReset(); api.post.mockResolvedValue(null)
  gqlBodies.length = 0
  order = {
    id: 12, ticketNumber: 7,
    orderEntryGroups: [{ id: 1, createdAt: 'x', notes: 'χωρίς κρεμμύδι', orderEntries: [item(), item({ id: 5, quantity: 0, orderEntryCancellations: [{ id: 1 }, { id: 2 }] })] }],
  }
  global.fetch = vi.fn(async (url, init) => {
    gqlBodies.push({ url, body: init.body })
    const data = init.body.includes('printers {') && !init.body.includes('order(') ? { printers: PRINTERS } : { order }
    return { ok: true, status: 200, json: async () => ({ data }) }
  })
  installGlobals()
})
afterEach(() => { delete window.drawReceiptOnCanvas; delete window.epson })

const jobs = () => api.post.mock.calls.filter(([url]) => url === PRINT_JOBS_URL).map(([, body]) => body)

describe('useTakeoutPrint.printEntries', () => {
  it('composes a TAKE AWAY ticket per printer and queues {printer, xml, title}', async () => {
    const { printEntries } = useTakeoutPrint()
    const out = await printEntries([item()], { ticketNumber: 7, notes: 'allergy', markAsPaid: true })
    expect(draw).toHaveBeenCalledTimes(3)
    const [, printer, , header, helpers] = draw.mock.calls[0]
    expect(printer.name).toBe('Receipts')
    expect(header).toEqual({ label: 'TAKE AWAY', ticketNumber: 7, notes: 'allergy' })
    expect(helpers.total).toBe(10)
    expect(helpers.getTranslation({ translations: [{ name: 'Γύρος', language: 'el' }] }, 'en')).toEqual({ name: '' })
    expect(jobs().map((j) => j.printer)).toEqual(['Receipts', 'Kitchen'])
    expect(jobs()[0]).toEqual({ printer: 'Receipts', xml: '<epos/>', title: 'Take-away · #7' })
    expect(out.queued).toBe(2)
  })

  it('prints the receipt printer twice unless the customer pays now, others once', async () => {
    const { printEntries } = useTakeoutPrint()
    await printEntries([item()], { ticketNumber: 7, markAsPaid: false })
    expect(jobs().map((j) => j.printer)).toEqual(['Receipts', 'Receipts', 'Kitchen'])
    api.post.mockClear()
    await printEntries([item()], { ticketNumber: 7, markAsPaid: true })
    expect(jobs().map((j) => j.printer)).toEqual(['Receipts', 'Kitchen'])
  })

  it('skips a printer that has nothing to print for it', async () => {
    const { printEntries } = useTakeoutPrint()
    const out = await printEntries([item({ menuItem: { ...item().menuItem, printers: [{ id: 3 }] } })], { ticketNumber: 1, markAsPaid: true })
    expect(jobs().map((j) => j.printer)).toEqual(['Receipts', 'Bar'])
    expect(out.queued).toBe(2)
  })

  it('reads the printer list once, with the cached query, and never uses the JSON client for GraphQL', async () => {
    const { printEntries } = useTakeoutPrint()
    await printEntries([item()], { ticketNumber: 1 })
    await printEntries([item()], { ticketNumber: 2 })
    expect(gqlBodies).toHaveLength(1)
    expect(gqlBodies[0].url).toBe('/admin/graph-ql?useCachedResults=true')
    expect(gqlBodies[0].body.startsWith('{ printers')).toBe(true)
  })

  it('rejects when the queue refuses a job', async () => {
    api.post.mockRejectedValue(new Error('boom'))
    await expect(useTakeoutPrint().printEntries([item()], { ticketNumber: 1 })).rejects.toThrow('boom')
  })
})

describe('useTakeoutPrint.reprint', () => {
  it('customer: receipt printers only, one copy, marked REPRINT, notes carried, lines with nothing left dropped', async () => {
    const out = await useTakeoutPrint().reprint(12, 'customer')
    const orderQuery = gqlBodies.find((g) => g.body.includes('order(id: 12)'))
    expect(orderQuery.url).toBe('/admin/graph-ql')
    expect(orderQuery.body).toContain('printers: effectivePrinters')
    expect(jobs()).toEqual([{ printer: 'Receipts', xml: '<epos/>', title: 'Take-away · #7 · επανεκτύπωση' }])
    const [, , entries, header] = draw.mock.calls[0]
    expect(entries).toHaveLength(1)
    expect(header).toEqual({ label: 'TAKE AWAY', ticketNumber: 7, notes: 'REPRINT\nχωρίς κρεμμύδι' })
    expect(out.queued).toBe(1)
  })

  it('a line with only some units cancelled still prints, at what is left', async () => {
    order.orderEntryGroups[0].orderEntries[0] = item({ id: 4, quantity: 1, orderEntryCancellations: [{ id: 9 }] })
    await useTakeoutPrint().reprint(12, 'customer')
    const [, , entries] = draw.mock.calls[0]
    expect(entries.map((e) => e.quantity)).toEqual([1])
  })

  it('kitchen: the non-receipt printers that serve a line, one copy each', async () => {
    const out = await useTakeoutPrint().reprint(12, 'kitchen')
    expect(jobs().map((j) => j.printer)).toEqual(['Kitchen'])
    expect(out.queued).toBe(1)
  })

  it('refuses a non-numeric order id before building a query from it', async () => {
    await expect(useTakeoutPrint().reprint('1) { x } { y', 'customer')).rejects.toThrow('Invalid order id')
    expect(global.fetch).not.toHaveBeenCalled()
  })

  it('rejects when GraphQL answers errors', async () => {
    global.fetch = vi.fn(async () => ({ ok: true, status: 200, json: async () => ({ errors: [{ message: 'x' }] }) }))
    await expect(useTakeoutPrint().reprint(12, 'customer')).rejects.toThrow()
  })
})

describe('useTakeoutPrint.loadOrder', () => {
  it('reads the order with each line\'s stored cancellations, and rejects a bad id or a missing order', async () => {
    const loaded = await useTakeoutPrint().loadOrder(12)
    expect(loaded.id).toBe(12)
    const body = gqlBodies.find((g) => g.body.includes('order(id: 12)')).body
    expect(body).toContain('orderEntryCancellations { id, createdAt, cancellationReason }')
    await expect(useTakeoutPrint().loadOrder('x')).rejects.toThrow('Invalid order id')
    order = null
    await expect(useTakeoutPrint().loadOrder(12)).rejects.toThrow('Order not found')
  })
})

describe('pricing', () => {
  it('prices a line like the floor: weight scaling, extras, quantity, less discount', () => {
    expect(entryPrice(item())).toBe(10)
    expect(entryPrice(item({ orderEntryExtras: [{ name: 'x', price: 0.5 }], discount: 1 }))).toBe(10)
    expect(entryPrice(item({ weight: 500, quantity: 1, menuItemPrice: 20 }))).toBe(10)
    expect(entryPrice(item({ weight: 1500, quantity: 1, menuItemPrice: 20 }))).toBe(30)
    expect(entriesTotal([item(), item({ quantity: 1 })])).toBe(15)
  })
})
