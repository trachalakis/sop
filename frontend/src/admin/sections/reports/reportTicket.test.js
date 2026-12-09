import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

vi.mock('../../lib/composerScripts.js', () => ({ loadComposer: vi.fn().mockResolvedValue(undefined) }))

import { t } from '../../lib/i18n.js'
import { loadComposer } from '../../lib/composerScripts.js'
import { composeReportXml, printReport, reportLines } from './reportTicket.js'

const period = { period: 'today', label: 'Τρί 20 Οκτ 2026' }
const list = [{ id: 7, name: 'Μαρία', sales: 1780, tables: 24, guests: 70, share: 0.4 }]
const ovRows = [{ id: 12, name: 'Νίκος', sales: 1320.5, tables: 17, guests: 52, share: 0.3 }]
const kv = (value) => ({ value, comparison: null })
const overview = {
  period,
  filters: { view: 'overview', menu: null, waiter: null },
  overview: { kpis: { sales: kv(3000), tables: kv(10), tableSales: kv(2000), guests: kv(20), guestSales: kv(1000), cancelledAmount: kv(5) }, waiters: ovRows },
}
const waiters = {
  period,
  filters: { view: 'waiters', menu: null, waiter: 12 },
  waiters: { list, team: { sales: 4111.7, tables: 57, guests: 166, cancelledAmount: 210.4 }, selected: null },
}
const rowsOf = (lines) => lines.filter((l) => l.kind === 'row').map((l) => l.name)
const fakeCtx = () => new Proxy({ measureText: () => ({ width: 10 }) }, { get: (o, k) => (k in o ? o[k] : () => {}), set: () => true })

describe('reportLines', () => {
  it('overview view uses the overview waiters and the six card figures', () => {
    const lines = reportLines(overview, t)
    expect(rowsOf(lines)).toEqual(['Νίκος'])
    const stats = lines.filter((l) => l.kind === 'stat')
    expect(stats).toHaveLength(6)
    expect(stats[2]).toMatchObject({ label: 'Πελάτες', value: '20' })
    expect(lines[0].text).toBe('ΑΝΑΦΟΡΑ')
    expect(lines[1].text).toBe('Τρί 20 Οκτ 2026')
  })

  it('waiters view uses the whole team list and the team figures', () => {
    const lines = reportLines(waiters, t, { menuName: 'À la carte' })
    expect(rowsOf(lines)).toEqual(['Μαρία'])
    expect(lines.filter((l) => l.kind === 'stat')).toHaveLength(4)
    expect(lines.some((l) => l.kind === 'sub' && l.text === 'À la carte')).toBe(true)
  })
})

describe('composeReportXml', () => {
  afterEach(() => { delete window.ReceiptBuilder })
  it('wraps the canvas through ReceiptBuilder.canvasToEposXml', () => {
    const canvas = { getContext: () => fakeCtx() }
    window.ReceiptBuilder = { W: 576, canvasToEposXml: vi.fn().mockReturnValue('<xml/>') }
    expect(composeReportXml(overview, t, { canvas })).toBe('<xml/>')
    expect(canvas.width).toBe(576)
    expect(window.ReceiptBuilder.canvasToEposXml).toHaveBeenCalledTimes(1)
  })
})

describe('printReport', () => {
  beforeEach(() => {
    window.ReceiptBuilder = { W: 576, canvasToEposXml: () => '<xml/>' }
    vi.spyOn(document, 'createElement').mockImplementation(() => ({ getContext: () => fakeCtx() }))
  })
  afterEach(() => { delete window.ReceiptBuilder; vi.restoreAllMocks() })

  it('posts once to the chosen printer with the period title', async () => {
    const api = { post: vi.fn().mockResolvedValue({}) }
    const r = await printReport({ id: 2, name: 'Bar' }, overview, t, { api })
    expect(r).toEqual({ ok: true })
    expect(loadComposer).toHaveBeenCalled()
    expect(api.post).toHaveBeenCalledTimes(1)
    expect(api.post).toHaveBeenCalledWith('/admin/print-jobs/create', { printer: 'Bar', xml: '<xml/>', title: 'Αναφορά · Τρί 20 Οκτ 2026' })
  })

  it('answers ok:false on a POST error without throwing', async () => {
    const api = { post: vi.fn().mockRejectedValue(new Error('409')) }
    expect(await printReport({ name: 'Bar' }, overview, t, { api })).toEqual({ ok: false, reason: 'error' })
  })
})
