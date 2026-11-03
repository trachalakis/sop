import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn() } }))

import { api } from '../../lib/api.js'
import { COMPOSER_SCRIPTS, ticketLines, composeTicket, sendTicket, ticketTitle, PRINT_JOBS_URL } from './ticket.js'
import { groupsFixture, suppliersFixture } from './fixtures.js'

const args = (over = {}) => ({
  dateLabel: 'Πέμπτη 5 Νοεμβρίου',
  note: 'Μεγάλο τραπέζι το Σάββατο',
  groups: groupsFixture(),
  suppliers: suppliersFixture(),
  ...over,
})

/** A canvas context that records what was drawn (jsdom has no 2D implementation); every character is 10 px wide. */
function fakeContext() {
  const calls = []
  const ctx = { canvas: null, font: '', textAlign: '', calls }
  for (const name of ['clearRect', 'fillRect', 'fillText', 'beginPath', 'moveTo', 'lineTo', 'stroke']) {
    ctx[name] = (...a) => calls.push([name, ...a])
  }
  ctx.measureText = (text) => ({ width: String(text).length * 10 })
  return ctx
}
function stubCanvas(ctx) {
  HTMLCanvasElement.prototype.getContext = vi.fn(function () {
    ctx.canvas = this
    return ctx
  })
}
const drawn = (ctx) => ctx.calls.filter((c) => c[0] === 'fillText').map((c) => c[1])

describe('ticketLines: the list as paper', () => {
  it('is a header, then each supplier with contact and phone, then qty + unit + name (+ the supply note)', () => {
    const lines = ticketLines(args())
    expect(lines.map((l) => [l.kind, l.text])).toEqual([
      ['title', 'ΛΙΣΤΑ ΠΡΟΜΗΘΕΙΩΝ'],
      ['date', 'Πέμπτη 5 Νοεμβρίου'],
      ['note', 'Σημ.: Μεγάλο τραπέζι το Σάββατο'],
      ['rule', ''],
      ['supplier', 'Ιχθυαγορά Χανίων'],
      ['contact', 'Νίκος Παπαδάκης · 28210 11111'],
      ['item', '6 kg Λαβράκι'],
      ['itemNote', '400–600 γρ. το ένα'],
      ['supplier', 'Λαχαναγορά Χανίων'],
      ['contact', '28210 22222'],
      ['item', '8 kg Ντομάτες'],
      ['supplier', 'Χωρίς προμηθευτή'],
      ['item', '2 kg Κρεμμύδια'],
    ])
  })

  it('formats fractions the Greek way and leaves the note line out when there is no note', () => {
    const groups = groupsFixture()
    groups[0].items[0].quantity = 1.5
    const lines = ticketLines(args({ groups, note: '  ' }))
    expect(lines.some((l) => l.kind === 'note')).toBe(false)
    expect(lines.find((l) => l.kind === 'item').text).toBe('1,5 kg Λαβράκι')
  })

  it('emits no prices and no total, whatever the payload carries', () => {
    const text = ticketLines(args()).map((l) => l.text).join('\n')
    expect(text).not.toMatch(/€|ΣΥΝΟΛΟ|14[,.]5|1[,.]8|0[,.]9|87|103/)
    expect(ticketLines(args()).some((l) => /price|estimate|total/i.test(l.kind))).toBe(false)
  })

  it('has a supplier line without a contact line when the supplier has no details (or is unknown to the payload)', () => {
    const lines = ticketLines(args({ suppliers: [] }))
    expect(lines.filter((l) => l.kind === 'contact')).toHaveLength(0)
    expect(lines.filter((l) => l.kind === 'supplier')).toHaveLength(3)
  })
})

describe('ticket.js: the title the queue shows', () => {
  it('is «Λίστα αγορών · <date>»', () => {
    expect(ticketTitle('Πέμπτη 5 Νοεμβρίου')).toBe('Λίστα αγορών · Πέμπτη 5 Νοεμβρίου')
  })
})

describe('ticket.js: composing', () => {
  let getContext
  beforeEach(() => {
    vi.clearAllMocks()
    getContext = HTMLCanvasElement.prototype.getContext
    window.epson = { ePOSBuilder: class {} }
    window.ReceiptBuilder = { W: 576, canvasToEposXml: vi.fn(() => '<epos-print>…</epos-print>') }
  })
  afterEach(() => {
    HTMLCanvasElement.prototype.getContext = getContext
    delete window.epson
    delete window.ReceiptBuilder
  })

  it('draws the ticket on a 576 px canvas and returns the production composer\'s ePOS document', async () => {
    const ctx = fakeContext()
    stubCanvas(ctx)
    const xml = await composeTicket(args())

    expect(xml).toBe('<epos-print>…</epos-print>')
    expect(ctx.canvas.width).toBe(576)
    expect(window.ReceiptBuilder.canvasToEposXml).toHaveBeenCalledTimes(1)
    const [passed, height] = window.ReceiptBuilder.canvasToEposXml.mock.calls[0]
    expect(passed).toBe(ctx)
    expect(height).toBeGreaterThan(0)
    expect(height).toBeLessThanOrEqual(ctx.canvas.height)

    const text = drawn(ctx)
    expect(text).toContain('ΛΙΣΤΑ ΠΡΟΜΗΘΕΙΩΝ')
    expect(text).toContain('Ιχθυαγορά Χανίων')
    expect(text).toContain('6 kg Λαβράκι')
    expect(text).toContain('400–600 γρ. το ένα')
    expect(text.join('\n')).not.toMatch(/€|ΣΥΝΟΛΟ/)
  })

  it('draws the suppliers in order, each name before its own items', async () => {
    const ctx = fakeContext()
    stubCanvas(ctx)
    await composeTicket(args())
    const text = drawn(ctx)
    const at = (s) => text.indexOf(s)
    expect(at('Ιχθυαγορά Χανίων')).toBeLessThan(at('6 kg Λαβράκι'))
    expect(at('6 kg Λαβράκι')).toBeLessThan(at('Λαχαναγορά Χανίων'))
    expect(at('Λαχαναγορά Χανίων')).toBeLessThan(at('8 kg Ντομάτες'))
    expect(at('8 kg Ντομάτες')).toBeLessThan(at('Χωρίς προμηθευτή'))
  })

  it('wraps a line that is wider than the paper instead of cutting it', async () => {
    const ctx = fakeContext()
    stubCanvas(ctx)
    const groups = groupsFixture()
    groups[0].items[0].name = 'Λαβράκι ' + 'πολύ '.repeat(20) + 'μεγάλο'
    await composeTicket(args({ groups }))
    const pieces = drawn(ctx).filter((s) => s.includes('πολύ') || s.includes('μεγάλο'))
    expect(pieces.length).toBeGreaterThan(1)
    expect(Math.max(...pieces.map((s) => s.length * 10))).toBeLessThanOrEqual(576)
    expect(pieces.join(' ').replace(/\s+/g, ' ')).toContain('μεγάλο')
  })

  it('refuses rather than sending an empty document when the browser has no canvas', async () => {
    HTMLCanvasElement.prototype.getContext = vi.fn(() => null)
    await expect(composeTicket(args())).rejects.toThrow()
    expect(window.ReceiptBuilder.canvasToEposXml).not.toHaveBeenCalled()
  })
})

describe('ticket.js: sending', () => {
  let getContext
  beforeEach(() => {
    vi.clearAllMocks()
    getContext = HTMLCanvasElement.prototype.getContext
    window.epson = { ePOSBuilder: class {} }
    window.ReceiptBuilder = { W: 576, canvasToEposXml: () => '<epos-print>…</epos-print>' }
    stubCanvas(fakeContext())
  })
  afterEach(() => {
    HTMLCanvasElement.prototype.getContext = getContext
    delete window.epson
    delete window.ReceiptBuilder
  })

  it('POSTs {printer, xml, title} to the queue\'s create endpoint, the printer by name and nothing else', async () => {
    expect(PRINT_JOBS_URL).toBe('/admin/print-jobs/create')
    api.post.mockResolvedValue({})
    await sendTicket({ ...args(), printer: { id: 7, name: 'Γραφείο' } })
    expect(api.post).toHaveBeenCalledTimes(1)
    expect(api.post).toHaveBeenCalledWith('/admin/print-jobs/create', {
      printer: 'Γραφείο',
      xml: '<epos-print>…</epos-print>',
      title: 'Λίστα αγορών · Πέμπτη 5 Νοεμβρίου',
    })
  })

  it('posts nothing when composing fails', async () => {
    HTMLCanvasElement.prototype.getContext = vi.fn(() => null)
    await expect(sendTicket({ ...args(), printer: { id: 7, name: 'Γραφείο' } })).rejects.toThrow()
    expect(api.post).not.toHaveBeenCalled()
  })
})

describe('ticket.js: loading the composer', () => {
  it('appends the Epson SDK and then the shared builder, when the globals are missing', async () => {
    vi.resetModules()
    delete window.epson
    delete window.ReceiptBuilder
    document.head.querySelectorAll('script').forEach((s) => s.remove())

    const fresh = await import('./ticket.js')
    expect(fresh.COMPOSER_SCRIPTS).toEqual(['/assets/js/epos-2.24.0.js', '/assets/js/receipt-builder.js'])
    expect(COMPOSER_SCRIPTS).toEqual(fresh.COMPOSER_SCRIPTS)

    const ctx = fakeContext()
    const getContext = HTMLCanvasElement.prototype.getContext
    stubCanvas(ctx)
    const pending = fresh.composeTicket(args())

    const first = document.head.querySelector('script[src="/assets/js/epos-2.24.0.js"]')
    expect(first).not.toBeNull()
    expect(document.head.querySelector('script[src="/assets/js/receipt-builder.js"]')).toBeNull()
    window.epson = { ePOSBuilder: class {} }
    first.dispatchEvent(new Event('load'))
    await Promise.resolve()

    const second = document.head.querySelector('script[src="/assets/js/receipt-builder.js"]')
    expect(second).not.toBeNull()
    window.ReceiptBuilder = { W: 576, canvasToEposXml: () => '<epos/>' }
    second.dispatchEvent(new Event('load'))

    await expect(pending).resolves.toBe('<epos/>')

    HTMLCanvasElement.prototype.getContext = getContext
    delete window.epson
    delete window.ReceiptBuilder
  })

  it('rejects when a script cannot be loaded, so the print reports a failure', async () => {
    vi.resetModules()
    delete window.epson
    delete window.ReceiptBuilder
    document.head.querySelectorAll('script').forEach((s) => s.remove())
    const fresh = await import('./ticket.js')
    const pending = fresh.composeTicket(args())
    document.head.querySelector('script[src="/assets/js/epos-2.24.0.js"]').dispatchEvent(new Event('error'))
    await expect(pending).rejects.toThrow()
  })
})
