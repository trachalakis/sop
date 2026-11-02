import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

vi.mock('./printers.js', async (importOriginal) => {
  const real = await importOriginal()
  return { ...real, sendTestPage: vi.fn() }
})

import { api, ApiError } from '../../lib/api.js'
import { sendTestPage } from './printers.js'
import PrintersApp from './PrintersApp.vue'
import el from '../../messages/el.js'

const copy = el.printers

const printer = (over = {}) => ({
  id: 1,
  name: 'Κουζίνα',
  health: 'neverSeen',
  lastSeenAt: null,
  lastStatus: null,
  lastError: null,
  isActive: true,
  isReceiptPrinter: false,
  isUtilityPrinter: false,
  printerType: 'server_direct_print',
  printerAddress: '10.0.0.21',
  routeNames: ['Σαλάτες', 'Ψητά'],
  queued: { pending: 0, failed: 0, retryable: 0 },
  ...over,
})

/** One printer in each health state, so the header's four counts cannot be told apart by accident. */
const fourStates = () => [
  printer({ id: 1, name: 'Κουζίνα', health: 'seen', lastSeenAt: '2026-10-30 21:00:00' }),
  printer({ id: 2, name: 'Ψητά', health: 'notSeen', lastSeenAt: '2026-10-29 10:00:00' }),
  printer({ id: 3, name: 'Μπαρ', health: 'neverSeen' }),
  printer({ id: 4, name: 'Pass', health: 'inactive', isActive: false }),
]

/** This install's real shape: four printers, every health column NULL. */
const liveShape = () => fourStates().map((p) => ({ ...p, health: 'neverSeen', lastSeenAt: null }))

const mountApp = (printers = fourStates(), endpointKeyed = false) =>
  mount(PrintersApp, { props: { printers, endpointKeyed }, attachTo: document.body })

describe('PrintersApp', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    api.get.mockReset()
    window.history.replaceState(null, '', '/admin/printers')
  })

  it('renders a card per printer, from the props the page was painted with', () => {
    const w = mountApp()
    expect(w.findAll('.bo-printer')).toHaveLength(4)
    expect(w.findAll('.bo-printer [data-test="name"]').map((n) => n.text())).toEqual(['Κουζίνα', 'Ψητά', 'Μπαρ', 'Pass'])
  })

  // P2 — decision 2. The design's `{{summary}}` is "4 printers · 0 online · 4 offline".
  it('counts the four states in the page header', () => {
    expect(mountApp().find('.bo-header__summary').text())
      .toBe('4 εκτυπωτές · 1 σε σύνδεση · 1 εκτός σύνδεσης · 1 χωρίς καμία επικοινωνία · 1 ανενεργός')
  })

  it('names only the states that have printers in them, and never an online/offline binary', () => {
    const w = mountApp(liveShape())
    const summary = w.find('.bo-header__summary').text()

    expect(summary).toBe('4 εκτυπωτές · 4 χωρίς καμία επικοινωνία')
    // Not "0 online · 4 offline", and not the words at all: every one of these printers has never been heard from,
    // and "offline" would claim each had once been online.
    expect(summary).not.toMatch(/σε σύνδεση|εκτός σύνδεσης|online|offline/i)
  })

  it('shows the empty card when there is no printer at all', () => {
    const w = mountApp([])
    expect(w.find('.bo-card--dashed').text()).toContain(copy.empty)
    expect(w.find('.bo-header__summary').text()).toBe('0 εκτυπωτές')
  })

  it('opens the drawer on a card\'s Edit, and on Add', async () => {
    const w = mountApp()
    await w.findAll('.bo-printer [data-test="edit"]')[1].trigger('click')
    expect(w.find('.bo-drawer').exists()).toBe(true)
    expect(w.find('.bo-drawer [data-test="name"]').element.value).toBe('Ψητά')
    expect(window.location.search).toBe('?printer=2')

    await w.find('.bo-drawer__header .bo-btn--round').trigger('click')
    expect(w.find('.bo-drawer').exists()).toBe(false)

    await w.find('[data-test="add"]').trigger('click')
    expect(w.find('.bo-drawer__kicker').text()).toBe(copy.drawer.kickerNew)
    expect(w.find('.bo-drawer [data-test="name"]').element.value).toBe('')
  })

  it('opens the drawer the url names on first paint', () => {
    window.history.replaceState(null, '', '/admin/printers?printer=3')
    const w = mountApp()
    expect(w.find('.bo-drawer [data-test="name"]').element.value).toBe('Μπαρ')
  })

  // P13 — decision 12: the rename's warning is in the drawer, its cost is in the toast.
  it('says how many jobs a rename will move', async () => {
    const w = mountApp([printer()])
    api.put.mockResolvedValue({
      printers: [printer({ name: 'Κουζίνα 2' })],
      endpointKeyed: false,
      printerId: 1,
      movedJobs: 12,
    })

    await w.findAll('.bo-printer [data-test="edit"]')[0].trigger('click')
    await w.find('.bo-drawer [data-test="name"]').setValue('Κουζίνα 2')
    expect(w.find('[data-test="rename-warning"]').text()).toContain('Κουζίνα 2')

    await w.find('.bo-drawer [data-test="save"]').trigger('click')
    await flushPromises()

    expect(api.put).toHaveBeenCalledWith('/admin/api/printers/1', {
      name: 'Κουζίνα 2',
      isActive: true,
      isReceiptPrinter: false,
      isUtilityPrinter: false,
      printerType: 'server_direct_print',
      printerAddress: '10.0.0.21',
    })
    expect(w.find('.bo-toast').text()).toBe('Αποθηκεύτηκε · Κουζίνα 2 · 12 εκτυπώσεις στην ουρά μεταφέρθηκαν στο νέο όνομα')
    expect(w.find('.bo-printer [data-test="name"]').text()).toBe('Κουζίνα 2')
  })

  // P15 — decision 13.
  it('refuses to delete and shows the queue counts on a 409', async () => {
    const w = mountApp([printer()])
    api.delete.mockRejectedValue(new ApiError(409, 'conflict', 'Ο εκτυπωτής έχει 3 εκκρεμείς και 24 αποτυχημένες εκτυπώσεις', { pending: '3', failed: '24' }))

    await w.findAll('.bo-printer [data-test="edit"]')[0].trigger('click')
    await w.find('[data-test="remove"]').trigger('click')
    await w.find('[data-test="confirm-remove"] .bo-btn--danger').trigger('click')
    await flushPromises()

    expect(w.find('[data-test="delete-blocked"]').text()).toContain('3 εκκρεμείς')
    expect(w.find('[data-test="blocked-counts"]').text()).toBe('3 εκκρεμείς εκτυπώσεις στην ουρά · 24 αποτυχημένες εκτυπώσεις')
    expect(w.findAll('.bo-printer')).toHaveLength(1)
    expect(w.find('.bo-drawer').exists()).toBe(true)
  })

  it('removes a printer and says what it cost', async () => {
    const w = mountApp([printer(), printer({ id: 2, name: 'Μπαρ' })])
    api.delete.mockResolvedValue({ printers: [printer({ id: 2, name: 'Μπαρ' })], endpointKeyed: false, clearedRoutes: 572, orphanedCategories: 2 })

    await w.findAll('.bo-printer [data-test="edit"]')[0].trigger('click')
    await w.find('[data-test="remove"]').trigger('click')
    await w.find('[data-test="confirm-remove"] .bo-btn--danger').trigger('click')
    await flushPromises()

    expect(api.delete).toHaveBeenCalledWith('/admin/api/printers/1')
    expect(w.findAll('.bo-printer')).toHaveLength(1)
    expect(w.find('.bo-drawer').exists()).toBe(false)
    expect(w.find('.bo-toast').text()).toBe('Αφαιρέθηκε · Κουζίνα · 2 κατηγορίες έμειναν χωρίς εκτυπωτή')
  })

  it('adds a printer', async () => {
    const w = mountApp([])
    api.post.mockResolvedValue({ printers: [printer({ id: 9, name: 'Μπαρ', isReceiptPrinter: true })], endpointKeyed: false, printerId: 9 })

    await w.find('[data-test="add"]').trigger('click')
    await w.find('.bo-drawer [data-test="name"]').setValue('Μπαρ')
    await w.find('.bo-drawer [data-field="receipt"] .bo-toggle-row').trigger('click')
    await w.find('.bo-drawer [data-test="save"]').trigger('click')
    await flushPromises()

    expect(api.post).toHaveBeenCalledWith('/admin/api/printers', {
      name: 'Μπαρ',
      isActive: true,
      isReceiptPrinter: true,
      isUtilityPrinter: false,
      printerType: 'server_direct_print',
      printerAddress: '',
    })
    expect(w.findAll('.bo-printer')).toHaveLength(1)
    expect(w.find('.bo-toast').text()).toBe('Προστέθηκε · Μπαρ')
  })

  // P8 — decisions 4, 5 and 15, end to end through the page.
  it('queues a test page for a printer that has never been heard from, and reports it as queued', async () => {
    const w = mountApp(liveShape())
    sendTestPage.mockResolvedValue({ printers: liveShape(), endpointKeyed: false, printerId: 1, jobId: 44 })

    const button = w.findAll('.bo-printer [data-test="test"]')[0]
    expect(button.attributes('disabled')).toBeUndefined()

    await button.trigger('click')
    await flushPromises()

    expect(sendTestPage).toHaveBeenCalledWith(expect.objectContaining({ id: 1 }))
    const notice = w.findAll('.bo-printer')[0].find('[data-test="notice"]').text()
    expect(notice).toBe('Η σελίδα δοκιμής μπήκε στην ουρά και περιμένει να την πάρει ο εκτυπωτής «Κουζίνα».')
    expect(notice).not.toMatch(/στάλθηκε/)
  })

  // P6 — the endpoint key reaches the cards from the payload, not from each card's own guess.
  it('passes the endpoint-key fact down to the cards that need it', () => {
    const keyed = mountApp(liveShape(), true)
    expect(keyed.findAll('[data-test="note-key"]')).toHaveLength(4)
    expect(mountApp(liveShape(), false).findAll('[data-test="note-key"]')).toHaveLength(0)
    // One printer has been heard from, so the key cannot explain its silence.
    expect(mountApp(fourStates(), true).findAll('[data-test="note-key"]')).toHaveLength(1)
  })

  it('re-reads the list on Refresh', async () => {
    const w = mountApp([printer()])
    api.get.mockResolvedValue({ printers: [printer({ name: 'Κουζίνα 2', health: 'seen', lastSeenAt: '2026-10-31 09:00:00' })], endpointKeyed: true })

    await w.find('[data-test="refresh"]').trigger('click')
    await flushPromises()

    expect(api.get).toHaveBeenCalledWith('/admin/api/printers')
    expect(w.find('.bo-printer [data-test="name"]').text()).toBe('Κουζίνα 2')
    expect(w.find('.bo-printer [data-test="health"]').text()).toBe(copy.health.seen)
  })

  it('retries this printer\'s queue and reports what moved', async () => {
    const w = mountApp([printer({ queued: { pending: 0, failed: 4, retryable: 1 } })])
    api.post.mockResolvedValue({
      printers: [printer({ queued: { pending: 1, failed: 3, retryable: 0 } })],
      endpointKeyed: false,
      printerId: 1,
      requeued: 1,
    })

    await w.find('.bo-printer [data-test="retry"]').trigger('click')
    await flushPromises()

    expect(api.post).toHaveBeenCalledWith('/admin/api/printers/1/retry', {})
    expect(w.find('[data-test="notice"]').text()).toBe('1 εκτύπωση ξαναμπήκε στην ουρά')
    // retryable is 0 now because the job is pending again: the card must not read that as "nothing was retryable".
    expect(w.find('.bo-printer [data-test="retry"]').exists()).toBe(false)
    expect(w.find('[data-test="queue-pending"]').text()).toBe('1 εκκρεμής εκτύπωση στην ουρά')
  })

  it('discards this printer\'s stranded failures', async () => {
    const w = mountApp([printer({ queued: { pending: 0, failed: 37, retryable: 0 } })])
    api.post.mockResolvedValue({
      printers: [printer({ queued: { pending: 0, failed: 0, retryable: 0 } })],
      endpointKeyed: false,
      printerId: 1,
      discarded: 37,
    })

    await w.find('.bo-printer [data-test="discard"]').trigger('click')
    // Through the confirmation, which names the 37: Discard takes them out of the queue for good, so it asks first.
    expect(api.post).not.toHaveBeenCalled()
    expect(w.find('[data-test="confirm-discard"]').text()).toContain('Να αφαιρεθούν 37 αποτυχημένες εκτυπώσεις από την ουρά;')
    await w.find('[data-test="confirm-discard"] .bo-btn--danger').trigger('click')
    await flushPromises()

    expect(api.post).toHaveBeenCalledWith('/admin/api/printers/1/discard', {})
    expect(w.find('[data-test="notice"]').text()).toBe('37 εκτυπώσεις αφαιρέθηκαν από την ουρά')
    expect(w.find('.bo-printer [data-test="discard"]').exists()).toBe(false)
  })
})
