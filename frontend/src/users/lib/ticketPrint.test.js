import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

vi.mock('./api.js', () => ({ api: { post: vi.fn() } }))

import { api } from './api.js'
import { COMPOSER_SCRIPTS, PRINT_JOBS_URL, composeFor, queueTicket } from './ticketPrint.js'

beforeEach(() => {
  HTMLCanvasElement.prototype.getContext = vi.fn(() => ({}))
  window.epson = {
    ePOSBuilder: class {
      COLOR_1 = 1; MODE_MONO = 2; CUT_FEED = 3
      calls = []
      addImage = (...a) => this.calls.push(['image', ...a.slice(1)]); addFeedLine = (n) => this.calls.push(['feed', n]); addCut = (c) => this.calls.push(['cut', c])
      toString() { return JSON.stringify(this.calls) }
    },
  }
})
afterEach(() => { delete window.epson; delete window.drawReceiptOnCanvas })

describe('ticketPrint', () => {
  it('loads the SDK, then the receipt canvas', () => {
    expect(COMPOSER_SCRIPTS).toEqual(['/assets/js/epos-2.24.0.js', '/assets/js/receipt-canvas.js'])
  })

  it('composes a 576 px mono image, a feed and a cut; nothing for a printer the composer skips', () => {
    window.drawReceiptOnCanvas = vi.fn((ctx, printer) => ({ orderEntriesCount: printer.id === 1 ? 2 : 0, canvasHeight: 420 }))
    expect(composeFor({ id: 2 }, [], {}, {})).toEqual({ count: 0, xml: null })
    const out = composeFor({ id: 1 }, [], {}, {})
    expect(out.count).toBe(2)
    expect(JSON.parse(out.xml)).toEqual([['image', 0, 0, 576, 420, 1, 2], ['feed', 5], ['cut', 3]])
  })

  it('queues {printer, xml, title} on the print-jobs endpoint', async () => {
    api.post.mockResolvedValue({})
    await queueTicket({ printer: 'Bar', xml: '<x/>', title: 'T' })
    expect(api.post).toHaveBeenCalledWith(PRINT_JOBS_URL, { printer: 'Bar', xml: '<x/>', title: 'T' })
    expect(PRINT_JOBS_URL).toBe('/admin/print-jobs/create')
  })
})
