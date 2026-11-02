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
import el from '../../messages/el.js'
import { NOW, COUNTS, job, printer, payload } from './fixtures.js'

const copy = el.printQueue
const LIST = '/admin/api/print-jobs?chip=pending'

const mountApp = (p = payload()) => mount(PrintQueueApp, { props: p, attachTo: document.body })
const ids = (w) => w.findAll('[data-test="row"]').map((r) => Number(r.attributes('data-job')))
const advance = async (ms) => { await vi.advanceTimersByTimeAsync(ms) }

describe('PrintQueueApp', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    api.get.mockReset()
    api.post.mockReset()
    window.history.replaceState(null, '', '/admin/print-jobs')
    useToast().show('')
  })
  afterEach(() => {
    vi.useRealTimers()
    document.body.innerHTML = ''
  })

  it('polls every 5 seconds and applies the payload', async () => {
    api.get.mockResolvedValue(payload({ jobs: [job(14), job(13), job(12), job(11)], counts: { ...COUNTS, pending: 4 } }))
    const w = mountApp()
    expect(ids(w)).toEqual([12, 11])

    await advance(4999)
    expect(api.get).not.toHaveBeenCalled()
    await advance(1)
    expect(api.get).toHaveBeenCalledTimes(1)
    expect(api.get).toHaveBeenCalledWith(LIST)
    expect(ids(w)).toEqual([14, 13, 12, 11])
    expect(w.find('[data-test="count-pending"]').text()).toBe('4')

    await advance(5000)
    expect(api.get).toHaveBeenCalledTimes(2)
    w.unmount()
  })

  describe('pause', () => {
    // Applied: 12, 11 (two rows). The next answer holds five: 15..11 -> three the frozen list does not show.
    const fiveRows = () => payload({
      jobs: [job(15), job(14), job(13), job(12), job(11)],
      counts: { ...COUNTS, pending: 5 },
      serverNow: '2026-11-02T21:49:00+02:00',
    })

    it('paused: keeps fetching, applies nothing, counts arrivals', async () => {
      api.get.mockResolvedValue(fiveRows())
      const w = mountApp()
      await w.find('[data-test="toggle-pause"]').trigger('click')

      expect(w.find('[data-test="live"]').text()).toBe('Σε παύση από τις 21:47')
      // Nothing held yet: the banner says the list is frozen.
      expect(w.find('[data-test="paused-note"]').text()).toBe('Η λίστα είναι παγωμένη από τις 21:47. Η εκτύπωση συνεχίζεται κανονικά.')

      await advance(5000)
      expect(api.get).toHaveBeenCalledTimes(1)
      expect(ids(w)).toEqual([12, 11])
      expect(w.find('[data-test="count-pending"]').text()).toBe('2')
      expect(w.find('[data-test="paused-note"]').text())
        .toBe('3 νέες εργασίες από τις 21:47 — δεν εμφανίζονται. Η εκτύπωση συνεχίζεται κανονικά.')

      // Still fetching on the next tick, and the figure follows the NEWEST answer rather than accumulating.
      api.get.mockResolvedValue(payload({ jobs: [job(16), ...fiveRows().jobs], serverNow: '2026-11-02T21:49:05+02:00' }))
      await advance(5000)
      expect(api.get).toHaveBeenCalledTimes(2)
      expect(w.find('[data-test="paused-note"]').text()).toContain('4 νέες εργασίες από τις 21:47')
      expect(ids(w)).toEqual([12, 11])
      w.unmount()
    })

    it('one arrival reads in the singular', async () => {
      api.get.mockResolvedValue(payload({ jobs: [job(13), job(12), job(11)] }))
      const w = mountApp()
      await w.find('[data-test="toggle-pause"]').trigger('click')
      await advance(5000)
      expect(w.find('[data-test="paused-note"]').text())
        .toBe('1 νέα εργασία από τις 21:47 — δεν εμφανίζεται. Η εκτύπωση συνεχίζεται κανονικά.')
      w.unmount()
    })

    it('refresh once applies and stays paused; resume applies and resumes', async () => {
      api.get.mockResolvedValue(fiveRows())
      const w = mountApp()
      await w.find('[data-test="toggle-pause"]').trigger('click')
      await advance(5000)
      expect(ids(w)).toEqual([12, 11])

      // Refresh once: ONE fetch, applied, and the page is still paused.
      api.get.mockResolvedValue(payload({ jobs: [job(16), ...fiveRows().jobs], serverNow: '2026-11-02T21:50:00+02:00' }))
      await w.find('[data-test="refresh-once"]').trigger('click')
      await flushPromises()
      expect(api.get).toHaveBeenCalledTimes(2)
      expect(ids(w)).toEqual([16, 15, 14, 13, 12, 11])
      expect(w.find('[data-test="paused-banner"]').exists()).toBe(true)
      expect(w.find('[data-test="live"]').text()).toBe('Σε παύση από τις 21:47')
      expect(w.find('[data-test="paused-note"]').text()).toContain('παγωμένη')

      // The poll goes on holding things back.
      api.get.mockResolvedValue(payload({ jobs: [job(17), job(16), ...fiveRows().jobs], serverNow: '2026-11-02T21:50:05+02:00' }))
      await advance(5000)
      expect(ids(w)).toEqual([16, 15, 14, 13, 12, 11])
      expect(w.find('[data-test="paused-note"]').text()).toContain('1 νέα εργασία')

      // Resume: the held answer is shown, the banner goes, the pill is live again.
      await w.find('[data-test="resume"]').trigger('click')
      await flushPromises()
      expect(ids(w)).toEqual([17, 16, 15, 14, 13, 12, 11])
      expect(w.find('[data-test="paused-banner"]').exists()).toBe(false)
      expect(w.find('[data-test="live"]').text()).toBe('Σε λειτουργία · ανανέωση κάθε 5 δευτερόλεπτα')

      // ...and applying again on the next tick.
      api.get.mockResolvedValue(payload({ jobs: [job(18), job(17)], counts: { ...COUNTS, pending: 2 } }))
      await advance(5000)
      expect(ids(w)).toEqual([18, 17])
      w.unmount()
    })
  })

  it('renders the five chips with counts and filters by chip', async () => {
    const w = mountApp()
    const chips = w.findAll('[role="tab"]')
    expect(chips.map((c) => c.attributes('data-test'))).toEqual(['chip-pending', 'chip-failed', 'chip-printed', 'chip-cancelled', 'chip-all'])
    expect(chips.map((c) => c.text())).toEqual(['Σε αναμονή2', 'Απέτυχαν3', 'Εκτυπώθηκαν5', 'Ακυρώθηκαν1', 'Όλες11'])
    expect(w.find('[data-test="chip-pending"]').attributes('aria-selected')).toBe('true')

    api.get.mockResolvedValue(payload({
      jobs: [job(30, { status: 'failed', displayStatus: 'failed', error: 'Χωρίς απάντηση' })],
      counts: { ...COUNTS, pending: 9 },
    }))
    await w.find('[data-test="chip-failed"]').trigger('click')
    // Immediately: no timer advanced.
    expect(api.get).toHaveBeenCalledWith('/admin/api/print-jobs?chip=failed')
    await flushPromises()
    expect(ids(w)).toEqual([30])
    expect(w.find('[data-test="chip-failed"]').attributes('aria-selected')).toBe('true')
    expect(window.location.search).toBe('?chip=failed')
    w.unmount()
  })

  it('a chip switch applies even while paused, and the old chip\'s rows never show under the new one', async () => {
    let release
    api.get.mockReturnValue(new Promise((r) => { release = r }))
    const w = mountApp()
    await w.find('[data-test="toggle-pause"]').trigger('click')
    await w.find('[data-test="chip-failed"]').trigger('click')
    expect(ids(w)).toEqual([])
    release(payload({ jobs: [job(30, { displayStatus: 'failed', status: 'failed' })] }))
    await flushPromises()
    expect(ids(w)).toEqual([30])
    expect(w.find('[data-test="paused-banner"]').exists()).toBe(true)
    w.unmount()
  })

  it('opens on the chip in the URL with a fetch already on its way', async () => {
    window.history.replaceState(null, '', '/admin/print-jobs?chip=cancelled')
    api.get.mockResolvedValue(payload({ jobs: [job(40, { displayStatus: 'cancelled', status: 'cancelled' })] }))
    const w = mountApp()
    expect(api.get).toHaveBeenCalledWith('/admin/api/print-jobs?chip=cancelled')
    expect(ids(w)).toEqual([])
    await flushPromises()
    expect(ids(w)).toEqual([40])
    w.unmount()
  })

  it('a failed row shows the error and the offline dot from health', () => {
    const w = mountApp(payload({
      jobs: [
        job(1, { printer: 'Κουζίνα', status: 'failed', displayStatus: 'failed', error: 'Ο εκτυπωτής δεν απάντησε', failedAt: '2026-11-02T21:46:00+02:00' }),
        job(2, { printer: 'Μπαρ' }),
        job(3, { printer: 'Pass' }),
        job(4, { printer: 'Παλιός εκτυπωτής' }),
        job(5, { printer: 'Ψητά' }),
      ],
      printers: [printer(1, 'Κουζίνα', 'neverSeen'), printer(2, 'Μπαρ', 'seen'), printer(3, 'Pass', 'inactive'), printer(5, 'Ψητά', 'notSeen')],
    }))
    const row = (n) => w.find(`[data-job="${n}"]`)

    expect(row(1).find('[data-test="error"]').text()).toBe('Ο εκτυπωτής δεν απάντησε')
    expect(row(1).find('[data-test="status"]').text()).toBe('Απέτυχε')
    expect(row(1).find('[data-test="failed-at"]').text()).toBe('απέτυχε πριν από 1 λεπτό')
    expect(row(1).find('[data-test="offline-dot"]').exists()).toBe(true)
    expect(row(1).find('[data-test="offline-dot"]').attributes('title')).toBe('Ο εκτυπωτής δεν έχει επικοινωνήσει ποτέ')
    expect(row(5).find('[data-test="offline-dot"]').attributes('title')).toBe('Ο εκτυπωτής δεν απαντά')
    // Seen: no dot. Parked: text, not an alarm. Deleted: its name and nothing else.
    expect(row(2).find('[data-test="offline-dot"]').exists()).toBe(false)
    expect(row(3).find('[data-test="offline-dot"]').exists()).toBe(false)
    expect(row(3).find('[data-test="parked"]').text()).toBe('(ανενεργός)')
    expect(row(4).find('[data-test="offline-dot"]').exists()).toBe(false)
    expect(row(4).find('[data-test="printer"]').text()).toBe('Παλιός εκτυπωτής')
    w.unmount()
  })

  it('relative times come from serverNow, not the client clock', async () => {
    // The browser believes it is 2031; the server says 21:47:30 on 2 Nov 2026.
    vi.setSystemTime(new Date('2031-06-01T12:00:00Z'))
    const w = mountApp(payload({
      jobs: [
        job(1, { createdAt: '2026-11-02T21:45:00+02:00' }),
        job(2, { createdAt: '2026-11-02T18:30:00+02:00' }),
        job(3, { createdAt: '2026-10-30T21:40:00+02:00' }),
      ],
    }))
    const cell = (n, k) => w.find(`[data-job="${n}"] [data-test="${k}"]`).text()
    expect(cell(1, 'ago')).toBe('πριν από 2 λεπτά')
    expect(cell(1, 'created')).toBe('Σήμερα 21:45')
    expect(cell(2, 'ago')).toBe('πριν από 3 ώρες')
    expect(cell(3, 'ago')).toBe('πριν από 3 ημέρες')
    expect(cell(3, 'created')).toBe('30/10 21:40')
    w.unmount()
  })

  it('the backlog row with no failed_at renders without a date', () => {
    const w = mountApp(payload({
      jobs: [job(7, {
        title: null,
        status: 'failed',
        displayStatus: 'failed',
        error: 'Μη διαθέσιμος εκτυπωτής',
        attempts: 5,
        createdAt: '2026-06-01T10:00:00+03:00',
        failedAt: null,
        createdBy: null,
        isRetryable: false,
      })],
    }))
    const row = w.find('[data-job="7"]')
    expect(row.exists()).toBe(true)
    // No title: the printer alone. The id is the heading above it, and was said twice.
    expect(row.find('[data-test="what"]').text()).toBe('Κουζίνα')
    expect(row.find('[data-test="id"]').text()).toBe('#7')
    expect(row.find('[data-test="error"]').text()).toBe('Μη διαθέσιμος εκτυπωτής')
    expect(row.find('[data-test="failed-at"]').exists()).toBe(false)
    expect(row.find('[data-test="created"]').text()).toBe('01/06 10:00')
    expect(row.text()).not.toMatch(/NaN|Invalid|undefined|null/)
    // Not retryable (stranded): Cancel only.
    expect(row.find('[data-test="retry"]').exists()).toBe(false)
    expect(row.find('[data-test="cancel"]').exists()).toBe(true)
    w.unmount()
  })

  it('a job with no createdAt at all renders no date rather than NaN', () => {
    const w = mountApp(payload({ jobs: [job(8, { createdAt: null })] }))
    expect(w.find('[data-job="8"] [data-test="created"]').text()).toBe('')
    expect(w.find('[data-job="8"] [data-test="ago"]').exists()).toBe(false)
    w.unmount()
  })

  describe('failed banner', () => {
    it('shows with Επανάληψη όλων when counts.failed > 0, from the counts and not the rows on screen', () => {
      // The Pending chip lists no failed row at all; the banner follows the count.
      const w = mountApp(payload({ jobs: [job(1)], counts: { ...COUNTS, failed: 3 } }))
      expect(w.find('[data-test="failed-banner"]').exists()).toBe(true)
      expect(w.find('[data-test="failed-note"]').text()).toBe('3 εργασίες απέτυχαν. Οι παραγγελίες βρίσκονται ακόμη στην εφαρμογή.')
      expect(w.find('[data-test="retry-all"]').text()).toBe('Επανάληψη όλων')
      w.unmount()
    })

    it('is absent, button and all, on zero failed', () => {
      const w = mountApp(payload({ jobs: [job(1, { status: 'failed', displayStatus: 'failed' })], counts: { ...COUNTS, failed: 0 } }))
      expect(w.find('[data-test="failed-banner"]').exists()).toBe(false)
      expect(w.find('[data-test="retry-all"]').exists()).toBe(false)
      w.unmount()
    })

    it('retry-all posts, applies the refreshed payload and says how many could not be sent', async () => {
      api.post.mockResolvedValue(payload({ jobs: [job(1)], counts: { ...COUNTS, failed: 2 }, retried: 4, skippedStranded: 2 }))
      const w = mountApp()
      await w.find('[data-test="retry-all"]').trigger('click')
      await flushPromises()

      expect(api.post).toHaveBeenCalledWith('/admin/api/print-jobs/retry-all?chip=pending', {})
      expect(ids(w)).toEqual([1])
      expect(w.find('[data-test="failed-note"]').text()).toContain('2 εργασίες απέτυχαν')
      expect(useToast().message.value).toBe('4 εργασίες μπήκαν ξανά στην ουρά · 2 δεν μπορούν (παλιές — ακυρώστε τις)')
      w.unmount()
    })

    it('says so when nothing could be retried', async () => {
      api.post.mockResolvedValue(payload({ retried: 0, skippedStranded: 1 }))
      const w = mountApp()
      await w.find('[data-test="retry-all"]').trigger('click')
      await flushPromises()
      expect(useToast().message.value).toBe('Καμία εργασία δεν μπήκε ξανά στην ουρά · 1 δεν μπορεί (παλιά — ακυρώστε την)')
      w.unmount()
    })
  })

  describe('row actions', () => {
    const failedRetryable = job(3, { status: 'failed', displayStatus: 'failed', isRetryable: true, error: 'x' })
    const inFlight = job(2, { displayStatus: 'printing', attempts: 1, isInFlight: true })
    const plain = job(1)
    const done = job(9, { status: 'completed', displayStatus: 'completed' })

    it('offers Retry on a retryable failure only, and Cancel on pending and failed only', () => {
      const w = mountApp(payload({ jobs: [failedRetryable, inFlight, plain, done, job(8, { status: 'failed', displayStatus: 'failed', isRetryable: false })] }))
      const has = (n, k) => w.find(`[data-job="${n}"] [data-test="${k}"]`).exists()
      expect([has(3, 'retry'), has(2, 'retry'), has(1, 'retry'), has(9, 'retry'), has(8, 'retry')]).toEqual([true, false, false, false, false])
      expect([has(3, 'cancel'), has(2, 'cancel'), has(1, 'cancel'), has(9, 'cancel'), has(8, 'cancel')]).toEqual([true, true, true, false, true])
      w.unmount()
    })

    it('a row in flight has a disabled Cancel that says why; the others are enabled', () => {
      const w = mountApp(payload({ jobs: [inFlight, plain] }))
      const flying = w.find('[data-job="2"] [data-test="cancel"]')
      expect(flying.attributes('disabled')).toBeDefined()
      expect(flying.attributes('title')).toBe('Η εργασία τυπώνεται αυτή τη στιγμή — δοκιμάστε ξανά σε ένα λεπτό.')
      expect(w.find('[data-job="2"] [data-test="status"]').text()).toBe('Τυπώνεται')
      expect(w.find('[data-job="1"] [data-test="cancel"]').attributes('disabled')).toBeUndefined()
      w.unmount()
    })

    it('Cancel and Retry post to their endpoints and apply the answer', async () => {
      const w = mountApp(payload({ jobs: [failedRetryable, plain] }))
      api.post.mockResolvedValue(payload({ jobs: [plain] }))

      await w.find('[data-job="3"] [data-test="retry"]').trigger('click')
      await flushPromises()
      expect(api.post).toHaveBeenLastCalledWith('/admin/api/print-jobs/3/retry?chip=pending', {})
      expect(ids(w)).toEqual([1])
      expect(useToast().message.value).toBe('Η εργασία #3 μπήκε ξανά στην ουρά')

      await w.find('[data-job="1"] [data-test="cancel"]').trigger('click')
      await flushPromises()
      expect(api.post).toHaveBeenLastCalledWith('/admin/api/print-jobs/1/cancel?chip=pending', {})
      expect(useToast().message.value).toBe('Η εργασία #1 ακυρώθηκε')
      w.unmount()
    })

    it('a 409 toasts the server\'s own sentence and re-reads the queue', async () => {
      const w = mountApp(payload({ jobs: [plain] }))
      api.post.mockRejectedValue(new ApiError(409, 'conflict', 'Η εργασία τυπώνεται αυτή τη στιγμή.', { status: 'in_flight' }))
      api.get.mockResolvedValue(payload({ jobs: [job(1, { isInFlight: true, displayStatus: 'printing' })] }))
      await w.find('[data-job="1"] [data-test="cancel"]').trigger('click')
      await flushPromises()
      expect(useToast().message.value).toBe('Η εργασία τυπώνεται αυτή τη στιγμή.')
      expect(api.get).toHaveBeenCalledWith(LIST)
      expect(w.find('[data-job="1"] [data-test="cancel"]').attributes('disabled')).toBeDefined()
      w.unmount()
    })

    it('a write\'s answer is not overwritten by a poll that was already in flight', async () => {
      const w = mountApp(payload({ jobs: [plain] }))
      let slow
      api.get.mockReturnValue(new Promise((r) => { slow = r }))
      await advance(5000) // a poll starts and hangs
      api.post.mockResolvedValue(payload({ jobs: [] , counts: { ...COUNTS, pending: 0 } }))
      await w.find('[data-job="1"] [data-test="cancel"]').trigger('click')
      await flushPromises()
      expect(ids(w)).toEqual([])
      slow(payload({ jobs: [plain] })) // the old answer, arriving late
      await flushPromises()
      expect(ids(w)).toEqual([])
      w.unmount()
    })

    it('a write answered after a chip switch never shows its chip\'s rows under the new one', async () => {
      const w = mountApp(payload({ jobs: [plain] }))
      let answerCancel
      api.post.mockReturnValue(new Promise((r) => { answerCancel = r }))
      await w.find('[data-job="1"] [data-test="cancel"]').trigger('click')
      expect(api.post).toHaveBeenLastCalledWith('/admin/api/print-jobs/1/cancel?chip=pending', {})

      // The owner moves to Failed before the cancel answers; that chip's own read is on its way.
      api.get.mockResolvedValue(payload({ jobs: [job(30, { status: 'failed', displayStatus: 'failed' })] }))
      await w.find('[data-test="chip-failed"]').trigger('click')

      // The cancel answers with PENDING's rows: they are not Failed's, and are not applied under that label.
      answerCancel(payload({ jobs: [job(5), job(6)], counts: { ...COUNTS, pending: 2 } }))
      await flushPromises()

      expect(ids(w)).toEqual([30])
      expect(api.get).toHaveBeenLastCalledWith('/admin/api/print-jobs?chip=failed')
      expect(useToast().message.value).toBe('Η εργασία #1 ακυρώθηκε')
      w.unmount()
    })

    it('the job cell is an openable button that sets ?job=', async () => {
      const w = mountApp(payload({ jobs: [plain] }))
      await w.find('[data-job="1"] [data-test="open"]').trigger('click')
      expect(window.location.search).toBe('?job=1')
      w.unmount()
    })
  })

  describe('clear printed', () => {
    const A = { serverNow: '2026-11-02T21:47:30+02:00', completedInTable: 7 }
    const B = { serverNow: '2026-11-02T21:47:35+02:00', completedInTable: 9 }

    it('names the table-wide count of the payload on screen, and posts that payload\'s serverNow', async () => {
      const w = mountApp(payload({ serverNow: A.serverNow, counts: { ...COUNTS, completedInTable: A.completedInTable } }))
      await w.find('[data-test="clear-printed"]').trigger('click')
      expect(w.find('[data-test="clear-body"]').text()).toContain('Θα διαγραφούν 7 εκτυπωμένες εργασίες από τον πίνακα')

      // A tick lands while the dialog is open, with a different serverNow AND a different count.
      api.get.mockResolvedValue(payload({ serverNow: B.serverNow, counts: { ...COUNTS, completedInTable: B.completedInTable } }))
      await advance(5000)
      expect(w.find('[data-test="clear-body"]').text()).toContain('7 εκτυπωμένες')

      api.post.mockResolvedValue(payload({ serverNow: '2026-11-02T21:47:40+02:00', counts: { ...COUNTS, completedInTable: 0 }, deleted: 7 }))
      await w.find('[data-test="clear-confirm"]').trigger('click')
      await flushPromises()

      expect(api.post).toHaveBeenCalledWith('/admin/api/print-jobs/clear-printed?chip=pending', { before: A.serverNow })
      expect(useToast().message.value).toBe('Διαγράφηκαν 7 εκτυπωμένες εργασίες')
      expect(w.find('[data-test="clear-body"]').exists()).toBe(false)
      expect(w.find('[data-test="clear-printed"]').attributes('disabled')).toBeDefined()
      w.unmount()
    })

    it('keeping closes the dialog and sends nothing', async () => {
      const w = mountApp()
      await w.find('[data-test="clear-printed"]').trigger('click')
      await w.find('[data-test="clear-keep"]').trigger('click')
      expect(w.find('[data-test="clear-body"]').exists()).toBe(false)
      expect(api.post).not.toHaveBeenCalled()
      w.unmount()
    })

    it('is disabled when the table holds nothing printed', () => {
      const w = mountApp(payload({ counts: { ...COUNTS, completedInTable: 0 } }))
      expect(w.find('[data-test="clear-printed"]').attributes('disabled')).toBeDefined()
      w.unmount()
    })
  })

  it('says the list is not refreshing when the poll fails, and recovers when it does not', async () => {
    api.get.mockRejectedValue(new ApiError(0, 'network', 'x'))
    const w = mountApp()
    await advance(5000)
    expect(w.find('[data-test="live"]').text()).toBe('Η λίστα δεν ανανεώνεται · δεν υπάρχει επικοινωνία με τον διακομιστή')
    api.get.mockResolvedValue(payload())
    await advance(5000)
    expect(w.find('[data-test="live"]').text()).toBe('Σε λειτουργία · ανανέωση κάθε 5 δευτερόλεπτα')
    w.unmount()
  })

  it('shows the header summary, the footer rule and the empty state', () => {
    const w = mountApp(payload({ jobs: [], counts: { ...COUNTS, pending: 1, failed: 1, printed: 1 } }))
    expect(w.find('.bo-header__summary').text()).toBe('1 εργασία σε αναμονή · 1 απέτυχε · 1 εκτυπώθηκε τις τελευταίες 24 ώρες')
    expect(w.find('[data-test="foot-note"]').text()).toBe('Οι εκτυπωμένες και οι ακυρωμένες εργασίες διατηρούνται για 7 ημέρες και μετά διαγράφονται.')
    expect(w.find('[data-test="empty"]').text()).toContain('Δεν περιμένει τίποτα να τυπωθεί')
    expect(w.find('a[href="/admin/printers"]').text()).toBe('Ρυθμίσεις εκτυπωτών')
    w.unmount()
  })
})
