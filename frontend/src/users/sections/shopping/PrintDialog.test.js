import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn() } }))

import { api } from '../../lib/api.js'
import PrintDialog from './PrintDialog.vue'
import { groupsFixture, suppliersFixture } from './fixtures.js'

const plain = (s) => s.replace(/ /g, ' ').replace(/\s+/g, ' ').trim()

let log
let getContext
const props = (over = {}) => ({
  printers: [{ id: 7, name: 'Γραφείο' }, { id: 8, name: 'Αποθήκη' }],
  dateLabel: 'Πέμπτη 5 Νοεμβρίου',
  note: 'Μεγάλο τραπέζι το Σάββατο',
  groups: groupsFixture(),
  suppliers: suppliersFixture(),
  layout: 'phone',
  saveNow: vi.fn(async () => { log.push('save'); return true }),
  ...over,
})
let mounted
const open = (over) => (mounted = mount(PrintDialog, { props: props(over), attachTo: document.body }))
const send = (w) => w.find('[data-testid="send"]')

beforeEach(() => {
  log = []
  api.post.mockReset()
  api.post.mockImplementation(async (url) => { log.push(`post ${url}`); return {} })
  getContext = HTMLCanvasElement.prototype.getContext
  const ctx = { font: '', textAlign: '', measureText: (s) => ({ width: String(s).length * 10 }), clearRect() {}, fillRect() {}, fillText() {}, beginPath() {}, moveTo() {}, lineTo() {}, stroke() {} }
  HTMLCanvasElement.prototype.getContext = vi.fn(function () { ctx.canvas = this; return ctx })
  window.epson = { ePOSBuilder: class {} }
  window.ReceiptBuilder = { W: 576, canvasToEposXml: vi.fn(() => '<epos-print>…</epos-print>') }
})
afterEach(() => {
  mounted?.unmount()
  mounted = undefined
  HTMLCanvasElement.prototype.getContext = getContext
  delete window.epson
  delete window.ReceiptBuilder
})

describe('PrintDialog: the printer picker', () => {
  it('offers exactly the payload\'s printers, the first chosen', () => {
    const w = open()
    expect(w.attributes('role')).toBe('dialog')
    const options = w.findAll('[data-testid="printer"]')
    expect(options.map((o) => o.text())).toEqual(['Γραφείο', 'Αποθήκη'])
    expect(options.map((o) => o.attributes('aria-pressed'))).toEqual(['true', 'false'])
    expect(send(w).attributes('disabled')).toBeUndefined()
  })

  it('says why there is nothing to print on when the payload has no utility printer, and cannot send', async () => {
    const w = open({ printers: [] })
    expect(w.findAll('[data-testid="printer"]')).toHaveLength(0)
    expect(plain(w.find('[data-testid="no-printers"]').text())).toContain('Δεν υπάρχει εκτυπωτής για τις λίστες αγορών')
    expect(send(w).attributes('disabled')).toBeDefined()
    await send(w).trigger('click')
    expect(api.post).not.toHaveBeenCalled()
    expect(w.vm.$props.saveNow).not.toHaveBeenCalled()
  })

  it('shows the ticket as it will print: suppliers and lines, no prices', () => {
    const text = plain(open().find('[data-testid="preview"]').text())
    expect(text).toContain('ΛΙΣΤΑ ΠΡΟΜΗΘΕΙΩΝ')
    expect(text).toContain('Ιχθυαγορά Χανίων')
    expect(text).toContain('6 kg Λαβράκι')
    expect(text).not.toMatch(/€|ΣΥΝΟΛΟ/)
  })

  it('closes from the × and from Cancel', async () => {
    const w = open()
    await w.find('[data-testid="close"]').trigger('click')
    await w.find('[data-testid="cancel"]').trigger('click')
    expect(w.emitted('close')).toHaveLength(2)
  })
})

describe('PrintDialog: printing', () => {
  it('saves the pending list FIRST, then composes and POSTs {printer, xml, title}', async () => {
    const w = open()
    await send(w).trigger('click')
    await flushPromises()
    expect(log).toEqual(['save', 'post /admin/print-jobs/create'])
    expect(api.post).toHaveBeenCalledWith('/admin/print-jobs/create', {
      printer: 'Γραφείο',
      xml: '<epos-print>…</epos-print>',
      title: 'Λίστα αγορών · Πέμπτη 5 Νοεμβρίου',
    })
  })

  it('prints on the printer that was picked', async () => {
    const w = open()
    await w.findAll('[data-testid="printer"]')[1].trigger('click')
    await send(w).trigger('click')
    await flushPromises()
    expect(api.post.mock.calls[0][1].printer).toBe('Αποθήκη')
  })

  it('is disabled while the print is in flight, posts once, and reports QUEUED (never printed)', async () => {
    let resolve
    api.post.mockImplementation(() => new Promise((r) => { resolve = r }))
    const w = open()
    await send(w).trigger('click')
    await flushPromises()
    expect(send(w).attributes('disabled')).toBeDefined()
    expect(plain(send(w).text())).toBe('Αποστολή…')
    await send(w).trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledTimes(1)
    expect(w.findAll('[data-testid="printer"]').every((b) => b.attributes('disabled') !== undefined)).toBe(true)

    resolve({})
    await flushPromises()
    const [toast] = w.emitted('toast')[0]
    expect(toast.tone).toBe('ok')
    expect(toast.text).toBe('Η λίστα μπήκε στην ουρά εκτύπωσης του «Γραφείο». Θα εκτυπωθεί όταν ο εκτυπωτής την παραλάβει.')
    expect(toast.text).not.toMatch(/Εκτυπώθηκε|τυπώθηκε\./)
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('does not print a list that could not be saved: no composing, no POST, the dialog stays and can retry', async () => {
    const saveNow = vi.fn(async () => false)
    const w = open({ saveNow })
    await send(w).trigger('click')
    await flushPromises()
    expect(api.post).not.toHaveBeenCalled()
    expect(window.ReceiptBuilder.canvasToEposXml).not.toHaveBeenCalled()
    expect(w.emitted('toast')[0][0]).toEqual({ text: 'Η λίστα δεν αποθηκεύτηκε, οπότε δεν στάλθηκε για εκτύπωση. Δοκιμάστε ξανά.', tone: 'error' })
    expect(w.emitted('close')).toBeUndefined()
    expect(send(w).attributes('disabled')).toBeUndefined()
    expect(plain(w.find('[data-testid="error"]').text())).toContain('δεν αποθηκεύτηκε')
  })

  it('surfaces a failed POST as a toast and in the dialog, and lets the person try again', async () => {
    api.post.mockRejectedValueOnce(new Error('boom'))
    const w = open()
    await send(w).trigger('click')
    await flushPromises()
    expect(w.emitted('toast')[0][0]).toEqual({ text: 'Η λίστα δεν μπήκε στην ουρά εκτύπωσης. Δοκιμάστε ξανά.', tone: 'error' })
    expect(w.emitted('close')).toBeUndefined()
    expect(w.find('[data-testid="error"]').exists()).toBe(true)
    expect(send(w).attributes('disabled')).toBeUndefined()

    api.post.mockResolvedValueOnce({})
    await send(w).trigger('click')
    await flushPromises()
    expect(w.find('[data-testid="error"]').exists()).toBe(false)
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('reports a ticket that could not be composed as a failure, not as queued', async () => {
    HTMLCanvasElement.prototype.getContext = vi.fn(() => null)
    const w = open()
    await send(w).trigger('click')
    await flushPromises()
    expect(api.post).not.toHaveBeenCalled()
    expect(w.emitted('toast')[0][0].tone).toBe('error')
  })
})
