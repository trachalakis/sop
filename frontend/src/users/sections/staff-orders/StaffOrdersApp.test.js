import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

import { api } from '../../lib/api.js'
import { PRINT_JOBS_URL } from '../../lib/ticketPrint.js'
import StaffOrdersApp from './StaffOrdersApp.vue'
import { DATA_URL } from './useStaffOrders.js'
import { payload, sentAnswer, emptyPayload } from './fixtures.js'

const nb = (s) => s.replace(/ /g, ' ')
const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const items = (w) => w.findAll('[data-testid="item"]')
const itemNamed = (w, name) => items(w).find((r) => r.find('.so-item__name').text() === name)

function mountApp(props = payload(), search = '') {
  window.history.replaceState(null, '', `/users-app/orders${search}`)
  return mount(StaffOrdersApp, { props, attachTo: document.body })
}

beforeEach(() => {
  window.sessionStorage.clear()
  document.title = 'Οι παραγγελίες μου | Ταβέρνα'
  api.get.mockReset()
  api.post.mockReset()
  window.drawReceiptOnCanvas = vi.fn(() => ({ orderEntriesCount: 1, canvasHeight: 100 }))
  window.epson = { ePOSBuilder: class { COLOR_1 = 1; MODE_MONO = 2; CUT_FEED = 3; addImage() {} addFeedLine() {} addCut() {} toString() { return '<epos/>' } } }
  HTMLCanvasElement.prototype.getContext = vi.fn(() => ({}))
})
afterEach(() => {
  document.body.innerHTML = ''
  delete window.drawReceiptOnCanvas
  delete window.epson
})

describe('StaffOrdersApp: header and tabs', () => {
  it('kicker with the site name, title, the all-apps link, a tablist with Order selected', () => {
    const w = mountApp()
    expect(tid(w, 'kicker').text()).toBe('Ταβέρνα · μενού προσωπικού')
    expect(w.find('h1').text()).toBe('Οι παραγγελίες μου')
    expect(tid(w, 'all-apps').attributes()).toMatchObject({ href: '/users-app/', 'aria-label': 'Όλες οι εφαρμογές' })
    expect(w.find('[role="tablist"]').exists()).toBe(true)
    expect(w.findAll('[role="tab"]').map((x) => [x.text(), x.attributes('aria-selected')])).toEqual([['Παραγγελία', 'true'], ['Οι παραγγελίες μου', 'false']])
    expect(tid(w, 'order-tab').exists()).toBe(true)
  })

  it('the tab is URL state: ?tab=history opens the history; Order is the empty state and drops ?month=', async () => {
    const w = mountApp(payload(), '?tab=history')
    expect(tid(w, 'history-tab').exists()).toBe(true)
    await flushPromises()
    expect(window.location.search).toBe('?tab=history&month=2026-12')
    await w.findAll('[data-testid="month"]')[1].trigger('click')
    expect(window.location.search).toBe('?tab=history&month=2026-11')
    await tid(w, 'tab-order').trigger('click')
    expect(window.location.search).toBe('')
    expect(tid(w, 'order-tab').exists()).toBe(true)
    await tid(w, 'tab-history').trigger('click')
    expect(window.location.search).toContain('tab=history')
  })
})

describe('StaffOrdersApp: the Order tab', () => {
  it('month strip, section headings, staff price only, out of stock dimmed and not addable', async () => {
    const w = mountApp()
    expect(nb(tid(w, 'month-strip').text())).toBe('Δεκέμβριος · 2 παραγγελίες · 7,30 €μέχρι σήμερα')
    expect(w.findAll('[data-testid="section-name"]').map((x) => x.text())).toEqual(['Φαγητό', 'Ποτά'])
    expect(nb(itemNamed(w, 'Πιάτο ημέρας').find('[data-testid="item-price"]').text())).toBe('3,00 €')
    expect(nb(itemNamed(w, 'Ψάρι ημέρας').find('[data-testid="item-price"]').text())).toBe('15,00 €/κιλό')
    expect(w.text()).not.toMatch(/line-through/)
    const out = itemNamed(w, 'Μουσακάς')
    expect(out.classes()).toContain('so-item--out')
    expect(out.find('[data-testid="out-of-stock"]').text()).toBe('Εξαντλήθηκε')
    expect(out.find('[data-testid="add"]').attributes('disabled')).toBeDefined()
    await out.find('[data-testid="item-name"]').trigger('click')
    expect(tid(w, 'cart-empty').text()).toBe('Πατήστε ένα πιάτο για να το προσθέσετε στην παραγγελία')
  })

  it('tap on the row or "+" adds; the row turns into a tinted stepper; − takes one off', async () => {
    const w = mountApp()
    await itemNamed(w, 'Πιάτο ημέρας').find('[data-testid="item-name"]').trigger('click')
    let row = itemNamed(w, 'Πιάτο ημέρας')
    expect(row.classes()).toContain('so-item--in')
    expect(row.find('[data-testid="qty"]').text()).toBe('1')
    await row.find('[data-testid="more"]').trigger('click')
    await itemNamed(w, 'Νερό 500 ml').find('[data-testid="add"]').trigger('click')
    expect(nb(tid(w, 'cart-line').text())).toBe('3 είδη · 2× Πιάτο ημέρας, Νερό 500 ml')
    expect(nb(tid(w, 'send').text())).toBe('Αποστολή παραγγελίας · 6,30 €')
    expect(tid(w, 'note').exists()).toBe(true)
    await itemNamed(w, 'Νερό 500 ml').find('[data-testid="less"]').trigger('click')
    expect(itemNamed(w, 'Νερό 500 ml').find('[data-testid="stepper"]').exists()).toBe(false)
    await tid(w, 'clear').trigger('click')
    expect(tid(w, 'cart-empty').exists()).toBe(true)
  })

  it('an item with options opens the sheet (no kitchen timing); each save is its own line under the row', async () => {
    const w = mountApp()
    await itemNamed(w, 'Μπέργκερ').find('[data-testid="add"]').trigger('click')
    const sheet = () => w.find('[data-testid="options-sheet"]')
    expect(sheet().exists()).toBe(true)
    expect(w.find('[data-testid="opt-kicker"]').text()).toBe('Φαγητό')
    expect(w.find('[data-testid="opt-timing"]').exists()).toBe(false)
    const choose = async (i) => { await w.findAll('[data-testid="opt-choice"] input')[i].trigger('change') }
    await choose(0) // Μέτριο
    await choose(2) // Τυρί
    await w.find('[data-testid="opt-save"]').trigger('click')
    expect(sheet().exists()).toBe(false)
    await itemNamed(w, 'Μπέργκερ').find('[data-testid="item-name"]').trigger('click')
    await choose(1)
    await w.find('[data-testid="opt-save"]').trigger('click')
    const lines = w.findAll('[data-testid="configured-line"]')
    expect(lines.map((l) => nb(l.text()))).toEqual(['1×Μέτριο, Τυρί5,50 €', '1×Καλοψημένο5,00 €'])
    expect(nb(tid(w, 'cart-line').text())).toBe('2 είδη · 2× Μπέργκερ')

    await lines[0].find('[data-testid="edit-line"]').trigger('click')
    expect(w.find('[data-testid="opt-save"]').text()).toContain('Αποθήκευση αλλαγών')
    await w.find('[data-testid="opt-more"]').trigger('click')
    await w.find('[data-testid="opt-save"]').trigger('click')
    expect(nb(w.findAll('[data-testid="configured-line"]')[0].text())).toBe('2×Μέτριο, Τυρί11,00 €')
    await w.findAll('[data-testid="remove-line"]')[1].trigger('click')
    expect(w.findAll('[data-testid="configured-line"]')).toHaveLength(1)
  })

  it('a kg item requires its weight', async () => {
    const w = mountApp()
    await itemNamed(w, 'Ψάρι ημέρας').find('[data-testid="item-name"]').trigger('click')
    expect(w.find('[data-testid="opt-save"]').attributes('disabled')).toBeDefined()
    await w.find('[data-testid="opt-weight"]').setValue('400')
    await w.find('[data-testid="opt-save"]').trigger('click')
    expect(nb(w.find('[data-testid="configured-line"]').text())).toBe('1×400 γρ.6,00 €')
  })

  it('422: the sentence shows on its cart line', async () => {
    api.post.mockRejectedValue(Object.assign(new Error('x'), { status: 422, code: 'validation', fields: { 'lines.0': 'Το είδος εξαντλήθηκε' } }))
    const w = mountApp()
    await itemNamed(w, 'Πιάτο ημέρας').find('[data-testid="add"]').trigger('click')
    await tid(w, 'send').trigger('click')
    await flushPromises()
    expect(itemNamed(w, 'Πιάτο ημέρας').element.nextElementSibling.textContent).toBe('Το είδος εξαντλήθηκε')
    expect(tid(w, 'toast').exists()).toBe(true)
  })

  it('no answer: the cart is locked with a retry that replays the same key', async () => {
    api.post.mockRejectedValueOnce(Object.assign(new Error('x'), { status: 0, code: 'network', fields: {} }))
    const w = mountApp()
    await itemNamed(w, 'Πιάτο ημέρας').find('[data-testid="add"]').trigger('click')
    await tid(w, 'send').trigger('click')
    await flushPromises()
    expect(tid(w, 'in-doubt').exists()).toBe(true)
    expect(nb(tid(w, 'send').text())).toBe('Δοκιμάστε ξανά · 3,00 €')
    expect(itemNamed(w, 'Πιάτο ημέρας').find('[data-testid="more"]').attributes('disabled')).toBeDefined()
    expect(tid(w, 'clear').attributes('disabled')).toBeDefined()
    api.post.mockImplementation((url) => Promise.resolve(url === PRINT_JOBS_URL ? { id: 1 } : sentAnswer()))
    await tid(w, 'send').trigger('click')
    await flushPromises()
    const keys = api.post.mock.calls.filter(([u]) => u === DATA_URL).map(([, b]) => b.clientKey)
    expect(keys).toHaveLength(2)
    expect(keys[1]).toBe(keys[0])
    expect(tid(w, 'sent').exists()).toBe(true)
  })
})

describe('StaffOrdersApp: Order sent', () => {
  it('shows the answer\'s lines and total, queue-honest print copy, no "saved" text; the two buttons', async () => {
    api.post.mockImplementation((url) => Promise.resolve(url === PRINT_JOBS_URL ? { id: 1 } : sentAnswer()))
    const w = mountApp()
    await itemNamed(w, 'Πιάτο ημέρας').find('[data-testid="add"]').trigger('click')
    await tid(w, 'send').trigger('click')
    await flushPromises()
    expect(tid(w, 'sent-title').text()).toBe('Η παραγγελία στάλθηκε')
    expect(nb(tid(w, 'sent-where').text())).toBe('Το δελτίο στάλθηκε στην ουρά των εκτυπωτών κουζίνας και μπαρ · 6,30 € προστέθηκαν στον μήνα')
    expect(w.findAll('[data-testid="sent-row"]').map((r) => nb(r.text()))).toEqual(['2×Πιάτο ημέρας6,00 €', '1×Νερό 500 ml0,30 €'])
    expect(nb(tid(w, 'sent-total').text())).toBe('6,30 €')
    expect(tid(w, 'sent-print').text()).toBe('3 δελτία μπήκαν στην ουρά εκτύπωσης')
    expect(tid(w, 'sent').text()).not.toMatch(/εξοικονόμ|γλιτώσ|saved|τυπώθηκε|εκτυπώθηκε/i)

    await tid(w, 'sent-again').trigger('click')
    expect(tid(w, 'order-tab').exists()).toBe(true)
    expect(tid(w, 'cart-empty').exists()).toBe(true)
  })

  it('"See my orders" opens the history tab with the refreshed months', async () => {
    api.post.mockImplementation((url) => Promise.resolve(url === PRINT_JOBS_URL ? { id: 1 } : sentAnswer()))
    const w = mountApp()
    await itemNamed(w, 'Πιάτο ημέρας').find('[data-testid="add"]').trigger('click')
    await tid(w, 'send').trigger('click')
    await flushPromises()
    await tid(w, 'sent-history').trigger('click')
    await flushPromises()
    expect(window.location.search).toBe('?tab=history&month=2026-12')
    expect(w.findAll('[data-testid="past-order"]')).toHaveLength(3)
  })

  it('a print failure is listed on the sent view and can be retried', async () => {
    let fail = true
    api.post.mockImplementation((url, body) => {
      if (url !== PRINT_JOBS_URL) return Promise.resolve(sentAnswer({ printers: [{ id: 1, name: 'Κουζίνα', isReceiptPrinter: false }] }))
      return fail ? Promise.reject(new Error('down')) : Promise.resolve({ id: 1 })
    })
    const w = mountApp()
    await itemNamed(w, 'Πιάτο ημέρας').find('[data-testid="add"]').trigger('click')
    await tid(w, 'send').trigger('click')
    await flushPromises()
    expect(w.findAll('[data-testid="print-failure"]')).toHaveLength(1)
    fail = false
    await tid(w, 'print-again').trigger('click')
    await flushPromises()
    expect(w.findAll('[data-testid="print-failure"]')).toHaveLength(0)
  })
})

describe('StaffOrdersApp: empty history', () => {
  it('renders the empty state', () => {
    const w = mountApp(emptyPayload(), '?tab=history')
    expect(tid(w, 'history-empty').exists()).toBe(true)
  })
})
