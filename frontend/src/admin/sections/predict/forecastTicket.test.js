import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

vi.mock('../../lib/composerScripts.js', () => ({ loadComposer: vi.fn().mockResolvedValue(undefined) }))

import { loadComposer } from '../../lib/composerScripts.js'
import { composeForecastXml, printForecast } from './forecastTicket.js'

const data = {
  dateLabel: 'Σάββατο 12 Δεκεμβρίου 2026',
  day: { sections: [{ name: 'Ορεκτικά', items: [{ name: 'Χωριάτικη', count: 12.6 }] }] },
}
const drawn = []
const fakeCtx = () => new Proxy({ measureText: () => ({ width: 10 }), fillText: (s) => drawn.push(s) }, { get: (o, k) => (k in o ? o[k] : () => {}), set: () => true })

describe('composeForecastXml', () => {
  afterEach(() => { delete window.ReceiptBuilder; drawn.length = 0 })
  it('draws the title, date and items on a 576px canvas and wraps it through canvasToEposXml', () => {
    const canvas = { getContext: () => fakeCtx() }
    window.ReceiptBuilder = { W: 576, canvasToEposXml: vi.fn().mockReturnValue('<xml/>') }
    expect(composeForecastXml(data, { canvas })).toBe('<xml/>')
    expect(canvas.width).toBe(576)
    expect(window.ReceiptBuilder.canvasToEposXml).toHaveBeenCalledTimes(1)
    expect(drawn).toEqual(expect.arrayContaining(['ΠΡΟΒΛΕΨΗ', 'Σάββατο 12 Δεκεμβρίου 2026', 'Ορεκτικά', 'x13', 'Χωριάτικη']))
  })
  it('throws without the composer (printForecast catches it)', () => {
    expect(() => composeForecastXml(data, { canvas: { getContext: () => fakeCtx() } })).toThrow()
  })
})

describe('printForecast', () => {
  beforeEach(() => {
    window.ReceiptBuilder = { W: 576, canvasToEposXml: () => '<xml/>' }
    vi.spyOn(document, 'createElement').mockImplementation(() => ({ getContext: () => fakeCtx() }))
  })
  afterEach(() => { delete window.ReceiptBuilder; vi.restoreAllMocks() })

  it('posts once to the chosen printer with the forecast title', async () => {
    const api = { post: vi.fn().mockResolvedValue({}) }
    expect(await printForecast({ id: 3, name: 'Office' }, data, { api })).toEqual({ ok: true })
    expect(loadComposer).toHaveBeenCalled()
    expect(api.post).toHaveBeenCalledWith('/admin/print-jobs/create', { printer: 'Office', xml: '<xml/>', title: 'Πρόβλεψη · Σάββατο 12 Δεκεμβρίου 2026' })
  })
  it('answers ok:false on a POST error without throwing', async () => {
    const api = { post: vi.fn().mockRejectedValue(new Error('500')) }
    expect(await printForecast({ name: 'Office' }, data, { api })).toEqual({ ok: false, reason: 'error' })
  })
})
