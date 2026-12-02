import { describe, it, expect, vi } from 'vitest'
import { reprintBill, COMPOSER_SCRIPTS, composerReady } from '../../lib/billPrinter.js'

const order = (qty = [1, 0]) => ({
  id: 42,
  orderEntryGroups: [{ orderEntries: qty.map((quantity, i) => ({ id: i, quantity, family: 'a' })) }],
})
const printers = [
  { id: 1, name: 'Receipts', isReceiptPrinter: true, isActive: true },
  { id: 2, name: 'Kitchen', isReceiptPrinter: false, isActive: true },
  { id: 3, name: 'Old', isReceiptPrinter: true, isActive: false },
]
const setup = (o = order()) => {
  const api = { post: vi.fn().mockResolvedValue({}) }
  const compose = vi.fn().mockResolvedValue(['<xml/>'])
  const gql = vi.fn(async (q) => (q.includes('languages') ? { languages: [{ id: 1, isDefault: true }] } : { order: o }))
  return { api, compose, gql }
}

describe('reprintBill', () => {
  it('posts once per active receipt printer with the title', async () => {
    const d = setup()
    const r = await reprintBill(42, { ...d, printers })
    expect(r).toEqual({ ok: true, queued: 1 })
    expect(d.api.post).toHaveBeenCalledTimes(1)
    expect(d.api.post).toHaveBeenCalledWith('/admin/print-jobs/create', { printer: 'Receipts', xml: '<xml/>', title: 'Απόδειξη · Παραγγελία #42' })
  })

  it('refuses without a receipt printer and posts nothing', async () => {
    const d = setup()
    const r = await reprintBill(42, { ...d, printers: [printers[1]] })
    expect(r).toEqual({ ok: false, reason: 'no-printer' })
    expect(d.api.post).not.toHaveBeenCalled()
  })

  it('surfaces a POST error without throwing', async () => {
    const d = setup()
    d.api.post.mockRejectedValue(new Error('409'))
    expect((await reprintBill(42, { ...d, printers })).ok).toBe(false)
  })

  it('drops quantity-0 lines before composing; all-zero is empty', async () => {
    const d = setup()
    await reprintBill(42, { ...d, printers })
    const composed = d.compose.mock.calls[0][0]
    expect(composed.orderEntryGroups[0].orderEntries.map((e) => e.quantity)).toEqual([1])
    const e = setup(order([0]))
    expect(await reprintBill(42, { ...e, printers })).toEqual({ ok: false, reason: 'empty' })
    expect(e.api.post).not.toHaveBeenCalled()
  })
})

describe('composer loader', () => {
  it('loads lodash, epos, translations, then receipt-builder, in that order', () => {
    expect(COMPOSER_SCRIPTS).toEqual([
      '/assets/js/lodash.min.js',
      '/assets/js/epos-2.24.0.js',
      '/assets/js/translations.js',
      '/assets/js/receipt-builder.js',
    ])
  })

  it('is ready only when _, i18n, epson and ReceiptBuilder are all present', () => {
    const keys = ['_', 'i18n', 'epson', 'ReceiptBuilder']
    try {
      keys.forEach((k) => delete window[k])
      expect(composerReady()).toBe(false)
      keys.slice(0, 3).forEach((k) => { window[k] = {} })
      expect(composerReady()).toBe(false)
      window.ReceiptBuilder = {}
      expect(composerReady()).toBe(true)
    } finally {
      keys.forEach((k) => delete window[k])
    }
  })
})
