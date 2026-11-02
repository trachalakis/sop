import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

import PrinterCard from './PrinterCard.vue'
import el from '../../messages/el.js'

const copy = el.printers

/**
 * One printer, with every dimension this card renders set to a value that is DISTINCT from the others'. The
 * fixtures below each move one dimension; a base row whose populations coincided (a seen printer with no address and
 * no routes, say) could not tell the connection cell from the routes cell at all.
 */
const printer = (over = {}) => ({
  id: 7,
  name: 'Κουζίνα',
  health: 'seen',
  lastSeenAt: '2026-10-30 21:14:02',
  lastStatus: 'NORMAL',
  lastError: null,
  isActive: true,
  isReceiptPrinter: false,
  isUtilityPrinter: false,
  printerType: 'server_direct_print',
  printerAddress: '10.0.0.21',
  routeNames: ['Σαλάτες', 'Ψητά'],
  routeCount: 2,
  queued: { pending: 0, failed: 0, retryable: 0 },
  ...over,
})

const ok = (extra = {}) => vi.fn().mockResolvedValue({ ok: true, ...extra })

function mountCard(over = {}, props = {}) {
  return mount(PrinterCard, {
    props: {
      printer: printer(over),
      endpointKeyed: false,
      busy: false,
      onTest: ok(),
      onRetry: ok({ requeued: 0 }),
      onDiscard: ok({ discarded: 0 }),
      ...props,
    },
  })
}

describe('PrinterCard', () => {
  // P1 — spec 1.2, decision 2.
  it('shows four status states, never online/offline', () => {
    const labels = ['seen', 'notSeen', 'neverSeen', 'inactive'].map((health) => {
      const w = mountCard({ health })
      const text = w.text()
      // The design's binary, in either language: a card that carried it would have collapsed the four.
      expect(text).not.toMatch(/online|offline/i)
      return w.find('[data-test="health"]').text()
    })

    expect(labels).toEqual(['Σε σύνδεση', 'Εκτός σύνδεσης', 'Καμία επικοινωνία', 'Ανενεργός'])
    expect(new Set(labels).size).toBe(4)
  })

  // P3 — the fact beside the judgement.
  it('renders the last contact as the payload\'s plain timestamp', () => {
    expect(mountCard().find('[data-test="last-seen"]').text()).toBe('2026-10-30 21:14:02')
    expect(mountCard({ health: 'neverSeen', lastSeenAt: null }).find('[data-test="last-seen"]').text()).toBe(copy.noContact)
  })

  // P4 — spec 1.2 and the paper exclusion of 0.2.
  it('shows the address as the connection and no paper width anywhere', () => {
    const w = mountCard()
    expect(w.find('[data-test="connection"]').text()).toBe('10.0.0.21')
    expect(w.text()).not.toMatch(/mm|Χαρτί|Μοντέλο/)

    expect(mountCard({ printerAddress: '' }).find('[data-test="connection"]').text()).toBe(copy.noAddress)
  })

  // P10 — what it prints is the server's answer, bill line included.
  it('lists the routed categories, and says so when nothing is routed', () => {
    expect(mountCard().find('[data-test="prints"]').text()).toBe('Σαλάτες, Ψητά')
    expect(mountCard({ isReceiptPrinter: true, routeNames: ['Λογαριασμοί, αποδείξεις, παραστατικά'] }).find('[data-test="prints"]').text())
      .toBe('Λογαριασμοί, αποδείξεις, παραστατικά')
    expect(mountCard({ routeNames: [] }).find('[data-test="prints"]').text()).toBe(copy.routes.none)
  })

  it('caps a long route list and counts the rest', () => {
    const w = mountCard({ routeNames: ['Α', 'Β', 'Γ', 'Δ', 'Ε', 'Ζ'] })
    expect(w.find('[data-test="prints"]').text()).toBe('Α, Β, Γ, Δ +2 ακόμη')
  })

  // P7 — decision 4: the design disables this on every card, because all four printers are neverSeen.
  it('enables Print test page for a never-seen printer', () => {
    expect(mountCard({ health: 'neverSeen', lastSeenAt: null }).find('[data-test="test"]').attributes('disabled')).toBeUndefined()
    expect(mountCard({ health: 'inactive', isActive: false }).find('[data-test="test"]').attributes('disabled')).toBeUndefined()
    expect(mountCard({ health: 'notSeen' }).find('[data-test="test"]').attributes('disabled')).toBeUndefined()
  })

  // P5 — decision 9.
  it('shows the device error when there is one, and "never contacted" when there is not', () => {
    const withError = mountCard({ health: 'neverSeen', lastSeenAt: null, lastError: 'Τέλος χαρτιού' })
    expect(withError.find('[data-test="note"]').text()).toContain('Τέλος χαρτιού')
    expect(withError.find('[data-test="note"]').text()).not.toContain(copy.note.neverSeen)

    expect(mountCard({ health: 'neverSeen', lastSeenAt: null }).find('[data-test="note"]').text()).toContain(copy.note.neverSeen)

    const notSeen = mountCard({ health: 'notSeen' })
    expect(notSeen.find('[data-test="note"]').text()).toContain('Τελευταία επικοινωνία: 2026-10-30 21:14:02.')

    // The design's copy, which rests on a probe the server never makes and a fallback printer that does not exist.
    for (const w of [withError, notSeen]) {
      expect(w.text()).not.toMatch(/προσβάσιμ|Not reachable|εφεδρικ/i)
    }
  })

  // The same three stops and the same exception as the drawer's Active hint, said on the card. A parked printer
  // is not merely "sending nothing": the test page button two rows down still queues a job `Sdp` will serve.
  it('says what a parked printer stops, and that the test page is not one of those things', () => {
    const note = mountCard({ health: 'inactive', isActive: false }).find('[data-test="note"]').text()

    expect(note).toMatch(/δελτία παραγγελιών/)
    expect(note).toMatch(/λίστες αγορών/)
    expect(note).toMatch(/προβλέψεις/)
    expect(note).toMatch(/σελίδα δοκιμής/)
    expect(note).not.toMatch(/δεν του στέλνεται τίποτα/)
  })

  it('leaves a healthy printer without a note, and keeps the device\'s warning when it has one', () => {
    expect(mountCard().find('[data-test="note"]').exists()).toBe(false)
    expect(mountCard({ lastStatus: 'WARNING', lastError: 'Λίγο χαρτί' }).find('[data-test="note"]').text()).toContain('Λίγο χαρτί')
  })

  // P6 — decision 10.
  it('mentions the endpoint key when it is set and the printer has never polled', () => {
    expect(mountCard({ health: 'neverSeen', lastSeenAt: null }, { endpointKeyed: true }).find('[data-test="note-key"]').text())
      .toBe(copy.note.key)
    // Not when the key is unset...
    expect(mountCard({ health: 'neverSeen', lastSeenAt: null }, { endpointKeyed: false }).find('[data-test="note-key"]').exists()).toBe(false)
    // ...and not for a printer that HAS polled, whose silence the key cannot explain.
    expect(mountCard({ health: 'notSeen' }, { endpointKeyed: true }).find('[data-test="note-key"]').exists()).toBe(false)
  })

  // P11 — decision 14 and spec 1.7.
  it('offers Try again only when there are retryable failures', () => {
    expect(mountCard({ queued: { pending: 0, failed: 3, retryable: 0 } }).find('[data-test="retry"]').exists()).toBe(false)
    expect(mountCard({ queued: { pending: 0, failed: 2, retryable: 2 } }).find('[data-test="retry"]').exists()).toBe(true)
    expect(mountCard({ queued: { pending: 4, failed: 0, retryable: 0 } }).find('[data-test="retry"]').exists()).toBe(false)
  })

  it('offers Discard when there are stranded failures', () => {
    // 3 failed, none young enough: the live queue's shape, where Try again would do nothing.
    const stranded = mountCard({ queued: { pending: 0, failed: 3, retryable: 0 } })
    expect(stranded.find('[data-test="discard"]').exists()).toBe(true)
    expect(stranded.find('[data-test="queue-stranded"]').text()).toBe('3 αποτυχημένες εκτυπώσεις είναι πολύ παλιές για να ξαναμπούν στην ουρά')

    // All of them young: nothing is stranded, so there is nothing to discard.
    expect(mountCard({ queued: { pending: 0, failed: 2, retryable: 2 } }).find('[data-test="discard"]').exists()).toBe(false)

    // Both kinds in one queue, which is the case a single-population fixture cannot tell from either.
    const both = mountCard({ queued: { pending: 1, failed: 4, retryable: 1 } })
    expect(both.find('[data-test="retry"]').exists()).toBe(true)
    expect(both.find('[data-test="discard"]').exists()).toBe(true)
    expect(both.find('[data-test="queue-stranded"]').text()).toBe('3 αποτυχημένες εκτυπώσεις είναι πολύ παλιές για να ξαναμπούν στην ουρά')
    expect(both.find('[data-test="queue-pending"]').text()).toBe('1 εκκρεμής εκτύπωση στην ουρά')
  })

  // P8 — decisions 5 and 15.
  it('reports a test page as queued, not as sent', async () => {
    const onTest = ok()
    const w = mountCard({ health: 'neverSeen', lastSeenAt: null }, { onTest })

    await w.find('[data-test="test"]').trigger('click')
    await flushPromises()

    expect(onTest).toHaveBeenCalledWith(w.props('printer'))
    const notice = w.find('[data-test="notice"]').text()
    expect(notice).toBe('Η σελίδα δοκιμής μπήκε στην ουρά και περιμένει να την πάρει ο εκτυπωτής «Κουζίνα».')
    expect(notice).toMatch(/ουρά/)
    // The design's "Test page sent to X": the one thing nothing here can know.
    expect(notice).not.toMatch(/στάλθηκε|στείλ|sent/i)
  })

  it('shows the refusal when the test page cannot be queued', async () => {
    const onTest = vi.fn().mockResolvedValue({ ok: false, message: 'Η σελίδα δοκιμής είναι κενή' })
    const w = mountCard({}, { onTest })

    await w.find('[data-test="test"]').trigger('click')
    await flushPromises()

    expect(w.find('[data-test="notice"]').text()).toBe('Η σελίδα δοκιμής είναι κενή')
    expect(w.find('[data-test="notice"]').classes()).toContain('is-bad')
  })

  // P12 — decision 14's second half: `retryable` is 0 straight after a retry, which must not read as "nothing was
  // retryable". What happened is the response's own number.
  it('reports how many jobs a retry put back in the queue', async () => {
    const onRetry = ok({ requeued: 2 })
    const w = mountCard({ queued: { pending: 0, failed: 2, retryable: 2 } }, { onRetry })

    await w.find('[data-test="retry"]').trigger('click')
    await flushPromises()

    expect(onRetry).toHaveBeenCalledWith(w.props('printer'))
    expect(w.find('[data-test="notice"]').text()).toBe('2 εκτυπώσεις ξαναμπήκαν στην ουρά')
  })

  it('says plainly when a retry moved nothing', async () => {
    const w = mountCard({ queued: { pending: 0, failed: 2, retryable: 2 } }, { onRetry: ok({ requeued: 0 }) })
    await w.find('[data-test="retry"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="notice"]').text()).toBe(copy.queue.requeuedNone)
  })

  /**
   * Discard CANCELS the rows (they leave the queue and are kept, as cancelled, for retention's days), and the dialog says
   * so: removed from the queue, never deleted. Every other destructive action on this page asks first, and on this install `retryable` is 0 on every printer — so Discard
   * is the only queue button a card draws, with no Try again beside it to mis-click away from.
   */
  it('asks before discarding, names the count, and cancels nothing until it is answered', async () => {
    const onDiscard = ok({ discarded: 3 })
    const w = mountCard({ queued: { pending: 0, failed: 3, retryable: 0 } }, { onDiscard })

    await w.find('[data-test="discard"]').trigger('click')
    expect(onDiscard).not.toHaveBeenCalled()
    const dialog = w.find('[data-test="confirm-discard"]')
    expect(dialog.text()).toContain('Να αφαιρεθούν 3 αποτυχημένες εκτυπώσεις από την ουρά;')
    expect(dialog.text()).toContain(copy.queue.confirmDiscard.hint)

    await dialog.find('.bo-btn--danger').trigger('click')
    await flushPromises()

    expect(onDiscard).toHaveBeenCalledWith(w.props('printer'))
    expect(w.find('[data-test="notice"]').text()).toBe('3 εκτυπώσεις αφαιρέθηκαν από την ουρά')
    expect(w.find('[data-test="confirm-discard"]').exists()).toBe(false)
  })

  it('discards nothing when the question is dismissed, and counts one in the singular', async () => {
    const onDiscard = ok({ discarded: 1 })
    const w = mountCard({ queued: { pending: 0, failed: 1, retryable: 0 } }, { onDiscard })

    await w.find('[data-test="discard"]').trigger('click')
    expect(w.find('[data-test="confirm-discard"]').text()).toContain('Να αφαιρεθεί 1 αποτυχημένη εκτύπωση από την ουρά;')

    await w.find('[data-test="confirm-discard"] .bo-btn--outline').trigger('click')
    await flushPromises()

    expect(onDiscard).not.toHaveBeenCalled()
    expect(w.find('[data-test="confirm-discard"]').exists()).toBe(false)
    expect(w.find('[data-test="discard"]').exists()).toBe(true)
  })

  // The card says what a printer is for only where that changes what comes out of it: bills and receipts. No
  // role, and no sentence explaining that a role changes nothing.
  it('labels a receipt printer as one, and says nothing of a role on any printer', () => {
    const plain = mountCard()
    expect(plain.find('[data-test="receipt"]').exists()).toBe(false)
    expect(plain.find('[data-test="role"]').exists()).toBe(false)
    expect(plain.find('[data-test="role-note"]').exists()).toBe(false)
    expect(plain.find('.bo-printer__icon').classes()).not.toContain('is-receipt')

    const receipt = mountCard({ isReceiptPrinter: true })
    expect(receipt.find('[data-test="receipt"]').text()).toBe(copy.receipt)
    expect(receipt.find('[data-test="role"]').exists()).toBe(false)
    expect(receipt.find('.bo-printer__icon').classes()).toContain('is-receipt')
  })

  it('asks the page to edit this printer', async () => {
    const w = mountCard()
    await w.find('[data-test="edit"]').trigger('click')
    expect(w.emitted('edit')).toEqual([[7]])
  })

  it('disables its buttons while a write is in flight', () => {
    const w = mountCard({ queued: { pending: 0, failed: 4, retryable: 1 } }, { busy: true })
    expect(w.find('[data-test="retry"]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="discard"]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="test"]').attributes('disabled')).toBeDefined()
  })
})
