import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

vi.mock('../../lib/api.js', () => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}))

import { api } from '../../lib/api.js'
import {
  BASE,
  COMPOSER_SCRIPTS,
  composeTestPage,
  createPrinter,
  discardJobs,
  listPrinters,
  removePrinter,
  retryJobs,
  savePrinter,
  sendTestPage,
  stranded,
} from './printers.js'

/** A canvas context that records what was drawn, since jsdom has no 2D implementation. */
function fakeContext() {
  const calls = []
  const ctx = { canvas: null }
  for (const name of ['clearRect', 'fillRect', 'fillText', 'beginPath', 'moveTo', 'lineTo', 'stroke']) {
    ctx[name] = (...args) => calls.push([name, ...args])
  }
  ctx.calls = calls
  return ctx
}

/** `getContext` as jsdom would answer it if it had a 2D implementation: the context knows its own canvas. */
function stubCanvas(ctx) {
  HTMLCanvasElement.prototype.getContext = vi.fn(function () {
    ctx.canvas = this
    return ctx
  })
}

describe('printers.js — the fetch layer', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  /**
   * The literal URLs, because a rename of any of them is invisible to every mocked test above this file: a constant
   * compared with itself would pass whatever it was renamed to.
   */
  it('talks to the agreed endpoints', async () => {
    expect(BASE).toBe('/admin/api/printers')

    api.get.mockResolvedValue({ printers: [], endpointKeyed: false })
    await listPrinters()
    expect(api.get).toHaveBeenCalledWith('/admin/api/printers')

    api.post.mockResolvedValue({})
    await createPrinter({ name: 'Μπαρ' })
    expect(api.post).toHaveBeenCalledWith('/admin/api/printers', { name: 'Μπαρ' })

    api.put.mockResolvedValue({})
    await savePrinter(7, { name: 'Μπαρ' })
    expect(api.put).toHaveBeenCalledWith('/admin/api/printers/7', { name: 'Μπαρ' })

    api.delete.mockResolvedValue({})
    await removePrinter(7)
    expect(api.delete).toHaveBeenCalledWith('/admin/api/printers/7')

    await retryJobs(7)
    expect(api.post).toHaveBeenCalledWith('/admin/api/printers/7/retry', {})

    await discardJobs(7)
    expect(api.post).toHaveBeenCalledWith('/admin/api/printers/7/discard', {})
  })

  /** failed includes retryable (PrintJobsRepository::countFor), so the stranded ones are the difference. */
  it('counts the stranded failures as the ones Try again cannot reach', () => {
    expect(stranded({ pending: 1, failed: 4, retryable: 1 })).toBe(3)
    expect(stranded({ pending: 0, failed: 2, retryable: 2 })).toBe(0)
    expect(stranded({ pending: 9, failed: 0, retryable: 0 })).toBe(0)
    // A payload that disagreed with itself must not produce a negative count.
    expect(stranded({ pending: 0, failed: 1, retryable: 4 })).toBe(0)
  })
})

describe('printers.js — the test page', () => {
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

  /**
   * Spec 1.3: the document is composed by the PRODUCTION composer, so the test page travels exactly the path a real
   * ticket travels — a 576 px raster wrapped by `ReceiptBuilder.canvasToEposXml()`, as
   * `orders_app/print_order_receipt.twig` builds every receipt. A second composer here would answer a question
   * nobody asked.
   */
  it('composes the page with the production composer and returns its ePOS document', async () => {
    const ctx = fakeContext()
    stubCanvas(ctx)

    const xml = await composeTestPage({ id: 7, name: 'Κουζίνα', role: 'kitchen', printerAddress: '10.0.0.21' })

    expect(xml).toBe('<epos-print>…</epos-print>')
    expect(window.ReceiptBuilder.canvasToEposXml).toHaveBeenCalledTimes(1)
    const [passedCtx, height] = window.ReceiptBuilder.canvasToEposXml.mock.calls[0]
    expect(passedCtx).toBe(ctx)
    // The height is the drawn height, not the canvas's: the raster is cropped to what was drawn.
    expect(height).toBeGreaterThan(0)
    expect(height).toBeLessThan(ctx.canvas.height)
    // 576 px, which is the composer's own width and the width a real ticket is rastered at.
    expect(ctx.canvas.width).toBe(576)

    // The printer it is a test of is named on the paper, so a page that comes out of the wrong printer says so.
    const printed = ctx.calls.filter((c) => c[0] === 'fillText').map((c) => c[1]).join('\n')
    expect(printed).toContain('Κουζίνα')
    expect(printed).toContain('10.0.0.21')
  })

  it('refuses rather than posting an empty document when the browser has no canvas', async () => {
    HTMLCanvasElement.prototype.getContext = vi.fn(() => null)
    await expect(composeTestPage({ id: 7, name: 'Κουζίνα', role: 'kitchen' })).rejects.toThrow()
    expect(window.ReceiptBuilder.canvasToEposXml).not.toHaveBeenCalled()
  })

  it('posts the composed document to the printer\'s own test endpoint, by id', async () => {
    stubCanvas(fakeContext())
    api.post.mockResolvedValue({ printers: [], endpointKeyed: false, printerId: 7, jobId: 12 })

    const answer = await sendTestPage({ id: 7, name: 'Κουζίνα', role: 'kitchen', printerAddress: '10.0.0.21' })

    expect(api.post).toHaveBeenCalledWith('/admin/api/printers/7/test', { xml: '<epos-print>…</epos-print>' })
    expect(answer.jobId).toBe(12)
  })
})

/**
 * The composer is two legacy globals loaded by `<script>` tags, exactly as the orders app loads them. The sources are
 * pinned here because nothing else would notice a typo in either path: the page would simply never queue a test page.
 */
describe('printers.js — loading the composer', () => {
  it('appends the orders app\'s own two scripts, in order, when the globals are missing', async () => {
    vi.resetModules()
    delete window.epson
    delete window.ReceiptBuilder
    document.head.querySelectorAll('script').forEach((s) => s.remove())

    const fresh = await import('./printers.js')
    expect(fresh.COMPOSER_SCRIPTS).toEqual(['/assets/js/epos-2.24.0.js', '/assets/js/receipt-builder.js'])

    const ctx = fakeContext()
    const getContext = HTMLCanvasElement.prototype.getContext
    stubCanvas(ctx)
    const pending = fresh.composeTestPage({ id: 7, name: 'Κουζίνα', role: 'kitchen', printerAddress: '10.0.0.21' })

    const first = document.head.querySelector('script[src="/assets/js/epos-2.24.0.js"]')
    expect(first).not.toBeNull()
    // The second only after the first: the builder is the one that needs `epson` at call time.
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
})

describe('printers.js — the constants other files read', () => {
  it('exports the composer sources it loads', () => {
    expect(COMPOSER_SCRIPTS).toHaveLength(2)
  })
})
