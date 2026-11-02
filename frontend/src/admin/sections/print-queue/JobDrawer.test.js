import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import PrintQueueApp from './PrintQueueApp.vue'
import { COUNTS, TICKET_ROWS, detail, job, payload, printer } from './fixtures.js'

const mountApp = (p = payload()) => mount(PrintQueueApp, { props: p, attachTo: document.body })
const advance = async (ms) => { await vi.advanceTimersByTimeAsync(ms) }
const $ = (w, k) => w.find(`[data-test="${k}"]`)
const texts = (w, k) => w.findAll(`[data-test="${k}"]`).map((e) => e.text())
const open = (id) => window.history.replaceState(null, '', `/admin/print-jobs?job=${id}`)

/** `get` answers the list for the list URL and `read(id)` for a detail URL. */
function serve({ list = payload(), read }) {
  api.get.mockImplementation((url) => {
    const m = /\/print-jobs\/(\d+)$/.exec(url)

    return m ? Promise.resolve().then(() => read(Number(m[1]))) : Promise.resolve(list)
  })
}

// jsdom has no canvas: a context that remembers what it was handed.
let painted
beforeEach(() => {
  painted = []
  vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockImplementation(function () {
    const canvas = this

    return {
      createImageData: (w, h) => ({ width: w, height: h, data: new Uint8ClampedArray(w * h * 4) }),
      putImageData: (image) => painted.push({ width: canvas.width, height: canvas.height, data: Array.from(image.data) }),
    }
  })
})

/** The painted RGBA as '#'/'.' rows, so a failure prints a picture. */
const picture = ({ width, height, data }) =>
  Array.from({ length: height }, (_, y) => Array.from({ length: width }, (_, x) => (data[(y * width + x) * 4] === 0 ? '#' : '.')).join(''))

describe('JobDrawer', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    api.get.mockReset()
    api.post.mockReset()
    window.history.replaceState(null, '', '/admin/print-jobs')
    useToast().show('')
  })
  afterEach(() => {
    vi.useRealTimers()
    vi.restoreAllMocks()
    document.body.innerHTML = ''
  })

  it('opens on ?job= by reading the job, and draws the stored raster pixel for pixel', async () => {
    open(12)
    serve({ read: (id) => detail(id) })
    const w = mountApp()
    expect(document.querySelector('[role="dialog"] h2').textContent).toBe('#12')
    expect($(w, 'drawer-loading').text()).toBe('Φόρτωση…')
    await flushPromises()

    expect(api.get).toHaveBeenCalledWith('/admin/api/print-jobs/12')
    expect(w.find('[data-test="no-preview"]').exists()).toBe(false)
    expect(painted).toHaveLength(1)
    expect(picture(painted[0])).toEqual(TICKET_ROWS)
    expect($(w, 'canvas').attributes('aria-label')).toBe('Προεπισκόπηση εισιτηρίου')
    w.unmount()
  })

  it('shows "no preview" with the byte size for xml without an image', async () => {
    open(12)
    const xml = '<epos-print><text>Κουζίνα</text><cut/></epos-print>'
    serve({ read: (id) => detail(id, { xml }) })
    const w = mountApp()
    await flushPromises()

    expect(w.find('[data-test="canvas"]').exists()).toBe(false)
    expect($(w, 'no-preview').text()).toContain('Δεν υπάρχει προεπισκόπηση')
    // 'Κουζίνα' is 7 characters and 14 bytes: the size is the stored document's bytes.
    expect($(w, 'stored-size').text()).toBe(`Αποθηκευμένο μέγεθος: ${new TextEncoder().encode(xml).length} bytes`)
    expect(new TextEncoder().encode(xml).length).toBe(xml.length + 7)
    w.unmount()
  })

  it('a malformed image is "no preview" too, never a half-drawn ticket', async () => {
    open(12)
    serve({ read: (id) => detail(id, { xml: '<image width="16" height="9" mode="mono">sAFgxA==</image>' }) })
    const w = mountApp()
    await flushPromises()
    expect(w.find('[data-test="canvas"]').exists()).toBe(false)
    expect($(w, 'no-preview').exists()).toBe(true)
    expect(painted).toHaveLength(0)
    w.unmount()
  })

  it('does not redraw the ticket when a poll brings the same document', async () => {
    open(12)
    serve({ read: (id) => detail(id) })
    const w = mountApp()
    await flushPromises()
    await advance(5000)
    await advance(5000)
    expect(api.get.mock.calls.filter(([u]) => u === '/admin/api/print-jobs/12').length).toBe(3)
    expect(painted).toHaveLength(1)
    w.unmount()
  })

  describe('the status grid', () => {
    it('shows status, printer with health, created with its age from serverNow, sender, attempts and the error', async () => {
      open(12)
      serve({
        read: (id) => detail(id, {
          status: 'failed', displayStatus: 'failed', attempts: 3, error: 'Ο εκτυπωτής δεν απάντησε', createdAt: '2026-11-02T21:42:00+02:00', createdBy: 'Μαρία',
          failedAt: '2026-11-02T21:46:00+02:00', lastAttemptedAt: '2026-11-02T21:45:00+02:00', isRetryable: true,
        }),
      })
      const w = mountApp(payload({ printers: [printer(1, 'Κουζίνα', 'notSeen', { lastSeenAt: '2026-11-02T21:37:30+02:00' })] }))
      await flushPromises()

      expect($(w, 'd-status').text()).toBe('Απέτυχε')
      expect($(w, 'd-printer').text()).toContain('Κουζίνα')
      expect($(w, 'd-health').text()).toBe('Ο εκτυπωτής δεν απαντά · τελευταία επικοινωνία πριν από 10 λεπτά')
      expect($(w, 'd-offline-dot').exists()).toBe(true)
      expect($(w, 'd-created').text()).toBe('Σήμερα 21:42 · πριν από 5 λεπτά')
      expect($(w, 'd-by').text()).toBe('Μαρία')
      expect($(w, 'd-attempts').text()).toBe('3 προσπάθειες')
      expect($(w, 'd-error').text()).toBe('Ο εκτυπωτής δεν απάντησε')
      w.unmount()
    })

    it('says no attempts yet, a dash for an unknown sender, a parked printer in words, and nothing for a vanished one', async () => {
      open(12)
      serve({ read: (id) => detail(id, { createdBy: null, printer: id === 12 ? 'Ψητά' : 'Παλιός' }) })
      let w = mountApp(payload({ printers: [printer(3, 'Ψητά', 'inactive')] }))
      await flushPromises()
      expect($(w, 'd-attempts').text()).toBe('Καμία προσπάθεια ακόμη')
      expect($(w, 'd-by').text()).toBe('—')
      expect($(w, 'd-parked').text()).toBe('(ανενεργός)')
      expect(w.find('[data-test="d-health"]').exists()).toBe(false)
      expect(w.find('[data-test="d-error"]').exists()).toBe(false)
      w.unmount()

      serve({ read: (id) => detail(id, { printer: 'Παλιός' }) })
      w = mountApp(payload({ printers: [printer(3, 'Ψητά', 'inactive')] }))
      await flushPromises()
      expect($(w, 'd-printer').text()).toBe('Παλιός')
      expect(w.find('[data-test="d-parked"]').exists()).toBe(false)
      expect(w.find('[data-test="d-health"]').exists()).toBe(false)
      w.unmount()
    })
  })

  describe('history', () => {
    it('derives created, the last attempt and the failure from the columns, and says it is only the last attempt', async () => {
      open(12)
      serve({
        read: (id) => detail(id, {
          status: 'failed', displayStatus: 'failed', attempts: 5, error: 'Χωρίς χαρτί',
          createdAt: '2026-11-02T21:30:00+02:00', lastAttemptedAt: '2026-11-02T21:40:00+02:00', failedAt: '2026-11-02T21:41:00+02:00',
        }),
      })
      const w = mountApp()
      await flushPromises()

      expect(texts(w, 'log-at')).toEqual(['Σήμερα 21:30', 'Σήμερα 21:40', 'Σήμερα 21:41'])
      expect(texts(w, 'log-text')).toEqual(['Δημιουργήθηκε από Μαρία', 'Τελευταία προσπάθεια · 5 συνολικά', 'Απέτυχε · Χωρίς χαρτί'])
      expect($(w, 'history-note').text()).toBe('Καταγράφεται μόνο η ώρα της τελευταίας προσπάθειας.')
      w.unmount()
    })

    it('a cancelled job shows who cancelled it and when; one with no attempt has no attempt line', async () => {
      open(12)
      serve({ read: (id) => detail(id, { status: 'cancelled', displayStatus: 'cancelled', cancelledAt: '2026-11-02T21:44:00+02:00', cancelledBy: 'Νίκος' }) })
      const w = mountApp()
      await flushPromises()
      expect(texts(w, 'log-text')).toEqual(['Δημιουργήθηκε από Μαρία', 'Ακυρώθηκε από Νίκος'])
      expect(w.find('[data-test="history-note"]').exists()).toBe(false)
      w.unmount()
    })

    it('the cancelled-then-printed hybrid shows BOTH the cancellation and the print', async () => {
      open(12)
      // Four timestamps, all different: created 21:30, last hand-out 21:40, failed 21:41, cancelled 21:46.
      serve({
        read: (id) => detail(id, {
          status: 'completed', displayStatus: 'completed', attempts: 2, error: 'Χωρίς χαρτί',
          createdAt: '2026-11-02T21:30:00+02:00', lastAttemptedAt: '2026-11-02T21:40:00+02:00', failedAt: '2026-11-02T21:41:00+02:00',
          cancelledAt: '2026-11-02T21:46:00+02:00', cancelledBy: 'Νίκος',
        }),
      })
      const w = mountApp()
      await flushPromises()

      expect(texts(w, 'log-text')).toEqual([
        'Δημιουργήθηκε από Μαρία',
        'Τελευταία προσπάθεια · 2 συνολικά',
        'Απέτυχε · Χωρίς χαρτί',
        'Ακυρώθηκε από Νίκος',
        'Η συσκευή την τύπωσε παρά την ακύρωση',
      ])
      expect(texts(w, 'log-at')).toEqual(['Σήμερα 21:30', 'Σήμερα 21:40', 'Σήμερα 21:41', 'Σήμερα 21:46', '—'])
      w.unmount()
    })

    it('a legacy failed row with no failed_at shows the failure with a dash, not a date', async () => {
      open(12)
      serve({ read: (id) => detail(id, { status: 'failed', displayStatus: 'failed', attempts: 5, error: 'x', createdAt: '2026-06-01T10:00:00+03:00', failedAt: null, lastAttemptedAt: null }) })
      const w = mountApp()
      await flushPromises()
      expect(texts(w, 'log-at')).toEqual(['01/06 10:00', '—', '—'])
      expect(w.find('[data-test="history"]').text()).not.toMatch(/NaN|Invalid|null/)
      w.unmount()
    })
  })

  describe('actions', () => {
    const labels = async (over) => {
      open(12)
      serve({ read: (id) => detail(id, over) })
      const w = mountApp()
      await flushPromises()
      const found = ['d-retry', 'd-cancel', 'd-print-again'].filter((k) => w.find(`[data-test="${k}"]`).exists())
      w.unmount()

      return found
    }

    it('follows the status: failed retryable → retry + cancel; failed stranded → cancel only; pending → cancel; done → print again', async () => {
      expect(await labels({ status: 'failed', displayStatus: 'failed', isRetryable: true })).toEqual(['d-retry', 'd-cancel'])
      expect(await labels({ status: 'failed', displayStatus: 'failed', isRetryable: false })).toEqual(['d-cancel'])
      expect(await labels({})).toEqual(['d-cancel'])
      expect(await labels({ status: 'completed', displayStatus: 'completed' })).toEqual(['d-print-again'])
      expect(await labels({ status: 'cancelled', displayStatus: 'cancelled' })).toEqual(['d-print-again'])
    })

    it('Retry and Cancel post to the job and the drawer reads it again', async () => {
      open(12)
      let row = detail(12, { status: 'failed', displayStatus: 'failed', isRetryable: true, error: 'x' })
      serve({ read: () => row })
      const w = mountApp()
      await flushPromises()

      api.post.mockResolvedValue(payload({ jobs: [] }))
      row = detail(12)
      await $(w, 'd-retry').trigger('click')
      await flushPromises()
      expect(api.post).toHaveBeenLastCalledWith('/admin/api/print-jobs/12/retry?chip=pending', {})
      expect($(w, 'd-status').text()).toBe('Σε αναμονή')
      expect(w.find('[data-test="d-retry"]').exists()).toBe(false)

      row = detail(12, { status: 'cancelled', displayStatus: 'cancelled' })
      await $(w, 'd-cancel').trigger('click')
      await flushPromises()
      expect(api.post).toHaveBeenLastCalledWith('/admin/api/print-jobs/12/cancel?chip=pending', {})
      expect($(w, 'd-status').text()).toBe('Ακυρώθηκε')
      expect($(w, 'd-print-again').exists()).toBe(true)
      w.unmount()
    })

    it('disables cancel and move while in flight, with the reason', async () => {
      open(12)
      // Stored `pending`, but the device was handed it seconds ago: `displayStatus` says printing.
      serve({ read: (id) => detail(id, { status: 'pending', displayStatus: 'printing', isInFlight: true, attempts: 1, lastAttemptedAt: '2026-11-02T21:47:00+02:00' }) })
      const w = mountApp(payload({ printers: [printer(1, 'Κουζίνα'), printer(2, 'Μπαρ'), printer(3, 'Pass')] }))
      await flushPromises()
      const reason = 'Η εργασία τυπώνεται αυτή τη στιγμή — δοκιμάστε ξανά σε ένα λεπτό.'

      expect($(w, 'd-status').text()).toBe('Τυπώνεται')
      expect($(w, 'd-cancel').attributes('disabled')).toBeDefined()
      expect($(w, 'd-cancel').attributes('title')).toBe(reason)
      expect($(w, 'd-inflight').text()).toBe(reason)
      const targets = w.findAll('[data-test="move-target"]')
      expect(targets.map((b) => b.text())).toEqual(['Μπαρ', 'Pass'])
      for (const b of targets) {
        expect(b.attributes('disabled')).toBeDefined()
        expect(b.attributes('title')).toBe(reason)
      }
      expect(w.find('[data-test="d-retry"]').exists()).toBe(false)
      expect(w.find('[data-test="d-print-again"]').exists()).toBe(false)

      await $(w, 'd-cancel').trigger('click')
      await targets[0].trigger('click')
      expect(api.post).not.toHaveBeenCalled()
      w.unmount()
    })
  })

  describe('send to another printer', () => {
    const printers = [
      printer(1, 'Κουζίνα'), // the job's own
      printer(2, 'Μπαρ'),
      printer(3, 'Ψητά', 'inactive'),
      printer(4, 'Pass', 'notSeen'),
    ]

    it('offers active printers except the job\'s own; a parked one is greyed with its reason', async () => {
      open(12)
      serve({ read: (id) => detail(id) })
      const w = mountApp(payload({ printers }))
      await flushPromises()

      const targets = w.findAll('[data-test="move-target"]')
      expect(targets.map((b) => b.text())).toEqual(['Μπαρ', 'Ψητά(ανενεργός)', 'Pass'])
      expect(targets.map((b) => b.attributes('disabled') !== undefined)).toEqual([false, true, false])
      expect(targets[1].attributes('title')).toBe('Ο εκτυπωτής είναι ανενεργός — ενεργοποιήστε τον στους Εκτυπωτές.')
      expect(targets.some((b) => b.attributes('data-printer') === '1')).toBe(false)
      w.unmount()
    })

    it('marks a target that has not been heard from, and leaves it enabled', async () => {
      open(12)
      serve({ read: (id) => detail(id) })
      const w = mountApp(payload({ printers: [printer(1, 'Κουζίνα'), printer(2, 'Μπαρ'), printer(4, 'Pass', 'notSeen'), printer(5, 'Νέος', 'neverSeen'), printer(3, 'Ψητά', 'inactive')] }))
      await flushPromises()
      const target = (id) => w.find(`[data-printer="${id}"]`)
      const dot = (id) => target(id).find('[data-test="move-offline-dot"]')

      expect(dot(4).exists()).toBe(true)
      expect(dot(4).attributes('title')).toBe('Ο εκτυπωτής δεν απαντά')
      expect(dot(5).attributes('title')).toBe('Ο εκτυπωτής δεν έχει επικοινωνήσει ποτέ')
      expect(dot(2).exists()).toBe(false)
      expect(dot(3).exists()).toBe(false)
      expect(target(4).attributes('disabled')).toBeUndefined()
      expect(target(5).attributes('disabled')).toBeUndefined()
      w.unmount()
    })

    it('a dead job printer does not put the mark on a healthy target', async () => {
      open(12)
      serve({ read: (id) => detail(id) })
      const w = mountApp(payload({ printers: [printer(1, 'Κουζίνα', 'neverSeen'), printer(2, 'Μπαρ')] }))
      await flushPromises()
      expect(w.find('[data-printer="2"] [data-test="move-offline-dot"]').exists()).toBe(false)
      w.unmount()
    })

    it('a 422 toasts the sentence in fields.printer, not the generic message, and reads the job again', async () => {
      open(12)
      serve({ read: (id) => detail(id) })
      const w = mountApp(payload({ printers }))
      await flushPromises()
      const reads = () => api.get.mock.calls.filter(([u]) => u === '/admin/api/print-jobs/12').length
      expect(reads()).toBe(1)
      api.post.mockRejectedValue(new ApiError(422, 'validation', 'Μη έγκυρα στοιχεία', { printer: 'Ο εκτυπωτής είναι ανενεργός' }))
      await w.find('[data-printer="2"]').trigger('click')
      await flushPromises()
      expect(useToast().message.value).toBe('Ο εκτυπωτής είναι ανενεργός')
      expect(reads()).toBe(2)
      w.unmount()
    })

    it('moves by printer id and says where it went', async () => {
      open(12)
      let row = detail(12)
      serve({ read: () => row })
      const w = mountApp(payload({ printers }))
      await flushPromises()
      api.post.mockResolvedValue(payload({ jobs: [], printers }))
      row = detail(12, { printer: 'Μπαρ' })

      await w.find('[data-printer="2"]').trigger('click')
      await flushPromises()
      expect(api.post).toHaveBeenCalledWith('/admin/api/print-jobs/12/move?chip=pending', { printer: 2 })
      expect(useToast().message.value).toBe('Η εργασία #12 μπήκε στην ουρά για τον εκτυπωτή «Μπαρ»')
      expect($(w, 'd-printer').text()).toContain('Μπαρ')
      // The new own printer drops out of the targets, the old one returns.
      expect(texts(w, 'move-target')).toEqual(['Κουζίνα', 'Ψητά(ανενεργός)', 'Pass'])
      w.unmount()
    })

    it('a stranded failure gets no destinations, only the reason; a refusal toasts the server\'s sentence', async () => {
      open(12)
      serve({ read: (id) => detail(id, { status: 'failed', displayStatus: 'failed', isRetryable: false, error: 'x', createdAt: '2026-09-01T10:00:00+03:00' }) })
      const w = mountApp(payload({ printers }))
      await flushPromises()
      expect(w.findAll('[data-test="move-target"]')).toHaveLength(0)
      expect($(w, 'move-stranded').text()).toBe('Η εργασία είναι πολύ παλιά για να ξανασταλεί — ακυρώστε την.')
      w.unmount()

      // A pending job the server nonetheless judges stranded: the buttons are there (the payload cannot prove it), and the 409 is shown.
      serve({ read: (id) => detail(id) })
      const w2 = mountApp(payload({ printers }))
      await flushPromises()
      api.post.mockRejectedValue(new ApiError(409, 'conflict', 'Η εργασία είναι παλιότερη από 48 ώρες και δεν μπορεί να ξανασταλεί — ακυρώστε την', { status: 'stranded' }))
      await w2.find('[data-printer="2"]').trigger('click')
      await flushPromises()
      expect(useToast().message.value).toBe('Η εργασία είναι παλιότερη από 48 ώρες και δεν μπορεί να ξανασταλεί — ακυρώστε την')
      w2.unmount()
    })

    it('a finished job has no send-elsewhere section, and a lone printer says there is no other', async () => {
      open(12)
      serve({ read: (id) => detail(id, { status: 'completed', displayStatus: 'completed' }) })
      let w = mountApp(payload({ printers }))
      await flushPromises()
      expect(w.find('[data-test="move"]').exists()).toBe(false)
      w.unmount()

      serve({ read: (id) => detail(id) })
      w = mountApp(payload({ printers: [printer(1, 'Κουζίνα')] }))
      await flushPromises()
      expect($(w, 'move-none').text()).toBe('Δεν υπάρχει άλλος εκτυπωτής.')
      w.unmount()
    })
  })

  describe('print again', () => {
    const done = { status: 'completed', displayStatus: 'completed' }

    it('disables while its request is in flight, so a double click is one ticket, not two', async () => {
      open(12)
      serve({ read: (id) => detail(id, done) })
      const w = mountApp()
      await flushPromises()

      let resolve
      api.post.mockReturnValue(new Promise((r) => { resolve = r }))
      expect($(w, 'd-print-again').attributes('disabled')).toBeUndefined()
      await $(w, 'd-print-again').trigger('click')
      expect($(w, 'd-print-again').attributes('disabled')).toBeDefined()
      await $(w, 'd-print-again').trigger('click')
      await $(w, 'd-print-again').trigger('click')
      expect(api.post).toHaveBeenCalledTimes(1)
      expect(api.post).toHaveBeenCalledWith('/admin/api/print-jobs/12/print-again?chip=pending', {})

      // The request lands: a NEW row, named in the toast; the drawer stays on the original; the button is free again.
      resolve(payload({ jobs: [job(99)], job: job(99), fromJobId: 12 }))
      await flushPromises()
      expect(useToast().message.value).toBe('Η εργασία #12 μπήκε στην ουρά ξανά ως #99')
      expect(window.location.search).toBe('?job=12')
      expect($(w, 'd-print-again').attributes('disabled')).toBeUndefined()
      w.unmount()
    })

    it('enables again after a refusal, and toasts the server\'s sentence', async () => {
      open(12)
      serve({ read: (id) => detail(id, done) })
      const w = mountApp()
      await flushPromises()
      const sentence = 'Ο εκτυπωτής «Κουζίνα» είναι ανενεργός — ενεργοποιήστε τον στους Εκτυπωτές για να τυπώσετε ξανά'
      api.post.mockRejectedValue(new ApiError(409, 'conflict', sentence, { printer: sentence }))
      await $(w, 'd-print-again').trigger('click')
      await flushPromises()
      expect(useToast().message.value).toBe(sentence)
      expect($(w, 'd-print-again').attributes('disabled')).toBeUndefined()
      w.unmount()
    })
  })

  describe('the deep link and the live read', () => {
    it('refetches the open job on each poll tick, and the change shows in place', async () => {
      open(12)
      let row = detail(12, { status: 'pending', displayStatus: 'printing', isInFlight: true, attempts: 1, lastAttemptedAt: '2026-11-02T21:47:00+02:00' })
      serve({ read: () => row })
      const w = mountApp()
      await flushPromises()
      const reads = () => api.get.mock.calls.filter(([u]) => u === '/admin/api/print-jobs/12').length
      expect(reads()).toBe(1)
      expect($(w, 'd-status').text()).toBe('Τυπώνεται')

      row = detail(12, { status: 'completed', displayStatus: 'completed', attempts: 1, lastAttemptedAt: '2026-11-02T21:47:00+02:00' })
      await advance(5000)
      expect(reads()).toBe(2)
      expect($(w, 'd-status').text()).toBe('Εκτυπώθηκε')
      expect($(w, 'd-print-again').exists()).toBe(true)

      await advance(5000)
      expect(reads()).toBe(3)
      w.unmount()
    })

    it('a 409 reads the open job again, so a ticket the device just took stops offering Cancel', async () => {
      open(12)
      let row = detail(12)
      serve({ read: () => row })
      const w = mountApp()
      await flushPromises()
      const reads = () => api.get.mock.calls.filter(([u]) => u === '/admin/api/print-jobs/12').length
      expect(reads()).toBe(1)
      expect($(w, 'd-cancel').attributes('disabled')).toBeUndefined()

      row = detail(12, { displayStatus: 'printing', isInFlight: true, attempts: 1, lastAttemptedAt: '2026-11-02T21:47:20+02:00' })
      api.post.mockRejectedValue(new ApiError(409, 'conflict', 'Η εργασία τυπώνεται αυτή τη στιγμή — δοκιμάστε ξανά σε ένα λεπτό', { status: 'printing' }))
      await $(w, 'd-cancel').trigger('click')
      await flushPromises()
      expect(reads()).toBe(2)
      expect($(w, 'd-status').text()).toBe('Τυπώνεται')
      expect($(w, 'd-cancel').attributes('disabled')).toBeDefined()
      w.unmount()
    })

    it('while the list is paused the drawer still reads the newest printers and clock, and the list stays frozen', async () => {
      open(12)
      // Frozen on screen: Κουζίνα not heard from, serverNow 21:47:30. Newest answer: it is back, serverNow 21:57:30.
      const later = '2026-11-02T21:57:30+02:00'
      serve({
        list: payload({ jobs: [job(12)], serverNow: later, printers: [printer(1, 'Κουζίνα', 'seen', { lastSeenAt: '2026-11-02T21:56:30+02:00' })] }),
        read: (id) => detail(id, { status: 'completed', displayStatus: 'completed', attempts: 1, lastAttemptedAt: '2026-11-02T21:50:00+02:00' }),
      })
      const w = mountApp(payload({ jobs: [job(12)], printers: [printer(1, 'Κουζίνα', 'notSeen', { lastSeenAt: '2026-11-02T21:33:30+02:00' })] }))
      await flushPromises()
      await $(w, 'toggle-pause').trigger('click')
      expect($(w, 'd-health').text()).toBe('Ο εκτυπωτής δεν απαντά · τελευταία επικοινωνία πριν από 14 λεπτά')

      await advance(5000)
      expect($(w, 'd-status').text()).toBe('Εκτυπώθηκε')
      expect($(w, 'd-health').text()).toBe('Ο εκτυπωτής απαντά · τελευταία επικοινωνία πριν από 1 λεπτό')
      expect($(w, 'd-created').text()).toBe('Σήμερα 21:45 · πριν από 12 λεπτά')
      expect($(w, 'd-offline-dot').exists()).toBe(false)
      // The list underneath did not move: its row still shows the frozen offline dot.
      expect(w.find('[data-job="12"] [data-test="offline-dot"]').exists()).toBe(true)
      w.unmount()
    })

    it('does not read any job when none is open', async () => {
      serve({ read: (id) => detail(id) })
      const w = mountApp()
      await advance(5000)
      expect(api.get.mock.calls.filter(([u]) => /print-jobs\/\d+$/.test(u))).toHaveLength(0)
      w.unmount()
    })

    it('keeps reading the open job while the list is paused', async () => {
      open(12)
      serve({ read: (id) => detail(id) })
      const w = mountApp()
      await flushPromises()
      await $(w, 'toggle-pause').trigger('click')
      await advance(5000)
      expect(api.get.mock.calls.filter(([u]) => u === '/admin/api/print-jobs/12').length).toBe(2)
      w.unmount()
    })

    it('a 404 toasts the server\'s sentence and clears ?job=', async () => {
      open(404)
      serve({ read: () => { throw new ApiError(404, 'not_found', 'Η εργασία εκτύπωσης δεν βρέθηκε') } })
      const w = mountApp()
      await flushPromises()
      expect(useToast().message.value).toBe('Η εργασία εκτύπωσης δεν βρέθηκε')
      expect(window.location.search).toBe('')
      expect(document.querySelector('[role="dialog"]')).toBeNull()
      w.unmount()
    })

    it('a job that vanishes while open (pruned) closes the same way', async () => {
      open(12)
      let gone = false
      serve({ read: (id) => { if (gone) throw new ApiError(404, 'not_found', 'Η εργασία εκτύπωσης δεν βρέθηκε'); return detail(id) } })
      const w = mountApp()
      await flushPromises()
      gone = true
      await advance(5000)
      expect(window.location.search).toBe('')
      expect(useToast().message.value).toBe('Η εργασία εκτύπωσης δεν βρέθηκε')
      w.unmount()
    })

    it('a failed first read says so instead of loading for ever, and recovers on the next tick', async () => {
      open(12)
      let up = false
      serve({ read: (id) => { if (!up) throw new ApiError(0, 'network', 'δίκτυο'); return detail(id) } })
      const w = mountApp()
      await flushPromises()
      expect($(w, 'drawer-failed').text()).toBe('Δεν ήταν δυνατή η φόρτωση της εργασίας.')
      up = true
      await advance(5000)
      expect(w.find('[data-test="drawer-failed"]').exists()).toBe(false)
      expect($(w, 'd-status').exists()).toBe(true)
      w.unmount()
    })

    it('a late answer for the job that was open before does not replace the one now open', async () => {
      open(12)
      let slow
      api.get.mockImplementation((url) => {
        if (url === '/admin/api/print-jobs/12') return new Promise((r) => { slow = r })
        if (url === '/admin/api/print-jobs/13') return Promise.resolve(detail(13, { title: 'Δεύτερη' }))
        return Promise.resolve(payload())
      })
      const w = mountApp(payload({ jobs: [job(13), job(12)] }))
      await flushPromises()
      expect($(w, 'drawer-loading').exists()).toBe(true)

      await w.find('[data-job="13"] [data-test="open"]').trigger('click')
      await flushPromises()
      expect(document.querySelector('[role="dialog"] h2').textContent).toBe('#13')

      slow(detail(12, { title: 'Πρώτη' }))
      await flushPromises()
      expect(document.querySelector('[role="dialog"] h2').textContent).toBe('#13')
      expect(document.querySelector('[role="dialog"]').textContent).toContain('Δεύτερη')
      expect(document.querySelector('[role="dialog"]').textContent).not.toContain('Πρώτη')
      w.unmount()
    })

    it('Close clears ?job= and the drawer', async () => {
      open(12)
      serve({ read: (id) => detail(id) })
      const w = mountApp()
      await flushPromises()
      await $(w, 'd-close').trigger('click')
      expect(window.location.search).toBe('')
      expect(document.querySelector('[role="dialog"]')).toBeNull()
      w.unmount()
    })

    it('opens from a row\'s click for a job the list shows', async () => {
      serve({ read: (id) => detail(id) })
      const w = mountApp(payload({ jobs: [job(12)], counts: { ...COUNTS } }))
      await w.find('[data-job="12"] [data-test="open"]').trigger('click')
      await flushPromises()
      expect(window.location.search).toBe('?job=12')
      expect($(w, 'd-status').text()).toBe('Σε αναμονή')
      w.unmount()
    })
  })
})
