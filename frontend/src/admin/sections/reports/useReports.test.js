import { describe, it, expect, vi, beforeEach } from 'vitest'
import { nextTick } from 'vue'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import { useReports } from './useReports.js'

// A payload carries a marker in its sales figure, so a test can tell WHICH answer is on screen.
const payload = (marker, over = {}) => ({
  period: { period: 'today', reportable: true },
  filters: { view: 'overview' },
  overview: { sales: { value: marker, comparison: null } },
  ...over,
})
const sales = (m) => m.data.value.overview.sales.value

const props = (data = payload(100)) => ({ data, menus: [] })
const params = () => Object.fromEntries(new URLSearchParams(window.location.search))
const lastUrl = () => api.get.mock.calls[api.get.mock.calls.length - 1][0]
const queryOf = (url) => Object.fromEntries(new URLSearchParams(url.split('?')[1]))

function deferred() {
  let resolve, reject
  const promise = new Promise((res, rej) => { resolve = res; reject = rej })
  return { promise, resolve, reject }
}

/** Lets a fetch's continuation, and the watcher flush that precedes it, run. */
const settle = async () => { await nextTick(); await Promise.resolve(); await Promise.resolve(); await nextTick() }

describe('useReports', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    api.get.mockReset() // clearAllMocks leaves a failed test's unused mockReturnValueOnce queue to the next test
    window.history.replaceState(null, '', '/admin/reports')
    useToast().message.value = ''
  })

  it('starts on the payload the page carried, without fetching, and defaults every filter', () => {
    const m = useReports(props())
    expect(api.get).not.toHaveBeenCalled()
    expect(m.data.value.overview.sales.value).toBe(100)
    expect(m.view.value).toBe('overview')
    expect(m.period.value).toBe('today')
    expect(m.from.value).toBeNull()
    expect(m.to.value).toBeNull()
    expect(m.menuId.value).toBeNull()
    expect(m.waiterId.value).toBeNull()
    expect(m.loading.value).toBe(false)
  })

  it('reads the six pieces of state from the url', () => {
    window.history.replaceState(null, '', '/admin/reports?view=waiters&period=custom&from=2025-03-01&to=2025-03-09&menu=3&waiter=7')
    const m = useReports(props())
    expect(m.view.value).toBe('waiters')
    expect(m.period.value).toBe('custom')
    expect(m.from.value).toBe('2025-03-01')
    expect(m.to.value).toBe('2025-03-09')
    expect(m.menuId.value).toBe(3)
    expect(m.waiterId.value).toBe(7)
  })

  it('does not trust the url: an unknown period is today, an unknown view the overview, a non-id an absent one', () => {
    window.history.replaceState(null, '', '/admin/reports?view=sideways&period=rubbish&menu=abc&waiter=-4')
    const m = useReports(props())
    expect(m.view.value).toBe('overview')
    expect(m.period.value).toBe('today')
    expect(m.menuId.value).toBeNull()
    expect(m.waiterId.value).toBeNull()
  })

  it('mirrors its state to the url and drops what is back at its default', async () => {
    api.get.mockResolvedValue(payload(1))
    const m = useReports(props())
    m.period.value = 'month'
    m.menuId.value = 4
    await settle()
    expect(params()).toEqual({ period: 'month', menu: '4' })
    m.period.value = 'today'
    m.menuId.value = null
    await settle()
    expect(params()).toEqual({})
  })

  it('fetches once per change, with the query the state spells, and puts the answer on screen', async () => {
    api.get.mockResolvedValue(payload(200, { period: { period: 'month', reportable: true } }))
    const m = useReports(props())
    m.period.value = 'month'
    await settle()
    expect(api.get).toHaveBeenCalledTimes(1)
    expect(lastUrl().split('?')[0]).toBe('/admin/api/reports')
    expect(queryOf(lastUrl())).toEqual({ view: 'overview', period: 'month' })
    expect(sales(m)).toBe(200)
    expect(m.loading.value).toBe(false)
  })

  it('is loading from the change until the answer lands', async () => {
    const d = deferred()
    api.get.mockReturnValueOnce(d.promise)
    const m = useReports(props())
    m.period.value = 'week'
    await settle()
    expect(m.loading.value).toBe(true)
    expect(sales(m)).toBe(100)
    d.resolve(payload(300))
    await settle()
    expect(m.loading.value).toBe(false)
    expect(sales(m)).toBe(300)
  })

  it('several changes in one tick are one fetch, not one per piece of state', async () => {
    api.get.mockResolvedValue(payload(1))
    const m = useReports(props())
    m.period.value = 'custom'
    m.from.value = '2025-03-01'
    m.to.value = '2025-03-09'
    m.menuId.value = 2
    await settle()
    expect(api.get).toHaveBeenCalledTimes(1)
    expect(queryOf(lastUrl())).toEqual({ view: 'overview', period: 'custom', from: '2025-03-01', to: '2025-03-09', menu: '2' })
  })

  it('pickWaiter sets the view and the waiter together and fetches once, not twice', async () => {
    api.get.mockResolvedValue(payload(1, { waiters: { list: [], team: null, selected: null } }))
    const m = useReports(props())
    m.pickWaiter(54)
    expect(m.view.value).toBe('waiters')
    expect(m.waiterId.value).toBe(54)
    await settle()
    expect(api.get).toHaveBeenCalledTimes(1)
    expect(queryOf(lastUrl())).toEqual({ view: 'waiters', period: 'today', waiter: '54' })
    expect(params()).toEqual({ view: 'waiters', waiter: '54' })
  })

  it('sends a waiter only for the waiters view, and a custom range only for a custom period', async () => {
    window.history.replaceState(null, '', '/admin/reports?waiter=9&from=2025-03-01&to=2025-03-09')
    api.get.mockResolvedValue(payload(1))
    const m = useReports(props())
    m.menuId.value = 1
    await settle()
    expect(queryOf(lastUrl())).toEqual({ view: 'overview', period: 'today', menu: '1' })
    // the leftovers of an earlier choice are still in the url and still the state, but they are not the question
    expect(m.waiterId.value).toBe(9)
    expect(m.from.value).toBe('2025-03-01')
  })

  it('does not fetch again for a change the query does not show', async () => {
    window.history.replaceState(null, '', '/admin/reports?waiter=9')
    api.get.mockResolvedValue(payload(1))
    const m = useReports(props())
    m.waiterId.value = 11
    m.from.value = '2025-04-01'
    m.period.value = 'today'
    await settle()
    expect(api.get).not.toHaveBeenCalled()
  })

  it('discards an answer that arrives after a newer one, whichever the two payloads say', async () => {
    const slow = deferred()
    const fast = deferred()
    api.get.mockReturnValueOnce(slow.promise).mockReturnValueOnce(fast.promise)
    const m = useReports(props())
    m.period.value = 'month'
    await settle()
    m.period.value = 'week'
    await settle()
    expect(api.get).toHaveBeenCalledTimes(2)

    fast.resolve(payload(222))
    await settle()
    expect(sales(m)).toBe(222)
    expect(m.loading.value).toBe(false)

    slow.resolve(payload(111))
    await settle()
    expect(sales(m)).toBe(222)
    expect(m.loading.value).toBe(false)
  })

  it('discards the older of two fetches for the SAME question, which only the token can tell from the newer', async () => {
    // month -> week -> month: the first answer is for the question now being asked again, so what it asked is no help
    const first = deferred()
    const second = deferred()
    const third = deferred()
    api.get.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise).mockReturnValueOnce(third.promise)
    const m = useReports(props())
    m.period.value = 'month'
    await settle()
    m.period.value = 'week'
    await settle()
    m.period.value = 'month'
    await settle()
    expect(api.get).toHaveBeenCalledTimes(3)
    third.resolve(payload(333))
    await settle()
    first.resolve(payload(111))
    await settle()
    expect(sales(m)).toBe(333)
    second.resolve(payload(222))
    await settle()
    expect(sales(m)).toBe(333)
    expect(m.loading.value).toBe(false)
  })

  it('reload twice in a row: the second answer wins even when the first arrives last', async () => {
    const first = deferred()
    const second = deferred()
    api.get.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise)
    const m = useReports(props())
    m.reload()
    m.reload()
    second.resolve(payload(222))
    await settle()
    first.resolve(payload(111))
    await settle()
    expect(sales(m)).toBe(222)
    expect(api.get.mock.calls[0][0]).toBe(api.get.mock.calls[1][0])
  })

  it('keeps loading while only the older of two fetches has answered', async () => {
    const slow = deferred()
    const fast = deferred()
    api.get.mockReturnValueOnce(slow.promise).mockReturnValueOnce(fast.promise)
    const m = useReports(props())
    m.period.value = 'month'
    await settle()
    m.period.value = 'week'
    await settle()
    slow.resolve(payload(111))
    await settle()
    expect(sales(m)).toBe(100)
    expect(m.loading.value).toBe(true)
    fast.resolve(payload(222))
    await settle()
    expect(sales(m)).toBe(222)
    expect(m.loading.value).toBe(false)
  })

  it('lands the newer answer when it arrives first and the older one fails afterwards, with no toast for the older', async () => {
    const slow = deferred()
    const fast = deferred()
    api.get.mockReturnValueOnce(slow.promise).mockReturnValueOnce(fast.promise)
    const m = useReports(props())
    m.period.value = 'month'
    await settle()
    m.period.value = 'week'
    await settle()
    fast.resolve(payload(222))
    await settle()
    slow.reject(new ApiError(500, 'error', 'Κάτι πήγε στραβά'))
    await settle()
    expect(sales(m)).toBe(222)
    expect(m.loading.value).toBe(false)
    expect(useToast().message.value).toBe('')
  })

  it('a failed fetch toasts and leaves the previous figures on screen', async () => {
    api.get.mockRejectedValueOnce(new ApiError(422, 'validation', 'Δεν βρέθηκε ο σερβιτόρος', { waiter: 'Δεν βρέθηκε ο σερβιτόρος' }))
    const m = useReports(props(payload(100)))
    m.pickWaiter(999999)
    await settle()
    expect(api.get).toHaveBeenCalledTimes(1)
    expect(useToast().message.value).toBe('Δεν βρέθηκε ο σερβιτόρος')
    expect(sales(m)).toBe(100)
    expect(m.loading.value).toBe(false)
  })

  it('a custom period missing its start or its end asks nothing: no fetch, no toast, the figures kept, not loading', async () => {
    api.get.mockResolvedValue(payload(1))
    const m = useReports(props(payload(100)))
    m.period.value = 'custom'
    await settle()
    expect(api.get).not.toHaveBeenCalled()
    expect(useToast().message.value).toBe('')
    expect(sales(m)).toBe(100)
    expect(m.loading.value).toBe(false)
    m.from.value = '2025-03-01' // the end is still missing
    await settle()
    expect(api.get).not.toHaveBeenCalled()
    expect(m.loading.value).toBe(false)
    m.to.value = '2025-03-09'
    await settle()
    expect(api.get).toHaveBeenCalledTimes(1)
    expect(queryOf(lastUrl())).toEqual({ view: 'overview', period: 'custom', from: '2025-03-01', to: '2025-03-09' })
  })

  it('a custom period with an end but no start asks nothing either', async () => {
    window.history.replaceState(null, '', '/admin/reports?period=custom&to=2025-03-09')
    api.get.mockResolvedValue(payload(1))
    const m = useReports(props(payload(100)))
    m.menuId.value = 2 // the query moves, the question is still incomplete
    await settle()
    expect(api.get).not.toHaveBeenCalled()
    expect(useToast().message.value).toBe('')
    expect(m.loading.value).toBe(false)
    await m.reload()
    expect(api.get).not.toHaveBeenCalled()
    expect(m.loading.value).toBe(false)
  })

  it('leaving a period for an incomplete custom one and coming back is not skipped, and the old answer cannot land under the wrong tab', async () => {
    const month = deferred()
    api.get.mockReturnValueOnce(month.promise).mockResolvedValueOnce(payload(222, { period: { period: 'month', reportable: true } }))
    const m = useReports(props(payload(100)))
    m.period.value = 'month'
    await settle()
    expect(m.loading.value).toBe(true)
    m.period.value = 'custom'
    await settle()
    expect(m.loading.value).toBe(false)
    month.resolve(payload(111))
    await settle()
    expect(sales(m)).toBe(100) // dropped: it answers a question the owner has left
    m.period.value = 'month'
    await settle()
    expect(api.get).toHaveBeenCalledTimes(2)
    expect(sales(m)).toBe(222)
    expect(m.loading.value).toBe(false)
  })

  it('a failure after a good answer leaves that answer, not the page it replaced', async () => {
    api.get.mockResolvedValueOnce(payload(200)).mockRejectedValueOnce(new ApiError(0, 'network', 'Δεν υπάρχει σύνδεση'))
    const m = useReports(props(payload(100)))
    m.period.value = 'week'
    await settle()
    expect(sales(m)).toBe(200)
    m.period.value = 'month'
    await settle()
    expect(sales(m)).toBe(200)
    expect(useToast().message.value).toBe('Δεν υπάρχει σύνδεση')
  })

  it('reload fetches the current query again, once', async () => {
    api.get.mockResolvedValueOnce(payload(200)).mockResolvedValueOnce(payload(250))
    const m = useReports(props())
    m.period.value = 'week'
    await settle()
    await m.reload()
    expect(api.get).toHaveBeenCalledTimes(2)
    expect(api.get.mock.calls[1][0]).toBe(api.get.mock.calls[0][0])
    expect(sales(m)).toBe(250)
    await settle()
    expect(api.get).toHaveBeenCalledTimes(2)
  })

  it('reload after a failure is how the owner retries', async () => {
    api.get.mockRejectedValueOnce(new ApiError(0, 'network', 'Δεν υπάρχει σύνδεση')).mockResolvedValueOnce(payload(300))
    const m = useReports(props())
    m.period.value = 'week'
    await settle()
    expect(sales(m)).toBe(100)
    await m.reload()
    expect(sales(m)).toBe(300)
  })

  it('reads the menu back from the answer: an unknown id the server turned into "all menus" is no longer the state', async () => {
    window.history.replaceState(null, '', '/admin/reports?menu=999')
    api.get.mockResolvedValue(payload(5, { period: { period: 'week', reportable: true }, filters: { view: 'overview', menu: null, waiter: null, from: null, to: null } }))
    const m = useReports(props())
    m.period.value = 'week'
    await settle()
    expect(queryOf(lastUrl()).menu).toBe('999')
    expect(m.menuId.value).toBeNull()
    expect(params()).toEqual({ period: 'week' })
    // adopting what the server said is not a new question
    await settle()
    expect(api.get).toHaveBeenCalledTimes(1)
  })

  it('keeps the menu the server kept', async () => {
    api.get.mockResolvedValue(payload(5, { filters: { view: 'overview', menu: 3, waiter: null, from: null, to: null } }))
    const m = useReports(props())
    m.menuId.value = 3
    await settle()
    expect(m.menuId.value).toBe(3)
    expect(api.get).toHaveBeenCalledTimes(1)
  })

  it('reads the menu back from the payload the page carried, so a stale link starts out honest', async () => {
    window.history.replaceState(null, '', '/admin/reports?menu=999')
    const m = useReports(props(payload(100, { filters: { view: 'overview', menu: null, waiter: null, from: null, to: null } })))
    expect(m.menuId.value).toBeNull()
    await settle()
    expect(params()).toEqual({})
    expect(api.get).not.toHaveBeenCalled()
  })

  describe('reads the rest of the question back too, so the URL is the truth about the figures on screen', () => {
    const answerFor = (period, filters, over = {}) => payload(5, {
      period: { period, reportable: true },
      filters: { view: 'overview', menu: null, waiter: null, from: null, to: null, ...filters },
      ...over,
    })

    it('a custom range the server dropped (a date it cannot read) leaves the state on today, with no range, and asks nothing', async () => {
      window.history.replaceState(null, '', '/admin/reports?period=custom&from=junk&to=2026-02-17')
      const m = useReports(props(answerFor('today', {})))
      expect(m.period.value).toBe('today')
      expect(m.from.value).toBeNull()
      expect(m.to.value).toBeNull()
      await settle()
      expect(params()).toEqual({})
      expect(api.get).not.toHaveBeenCalled()
    })

    it('a waiter the server dropped is no longer the state on the per-waiter view, and asks nothing', async () => {
      window.history.replaceState(null, '', '/admin/reports?view=waiters&waiter=999')
      const m = useReports(props(answerFor('today', { view: 'waiters' }, { overview: undefined, waiters: { list: [], selected: null } })))
      expect(m.waiterId.value).toBeNull()
      expect(m.view.value).toBe('waiters')
      await settle()
      expect(params()).toEqual({ view: 'waiters' })
      expect(api.get).not.toHaveBeenCalled()
    })

    it('keeps a valid custom range and a valid waiter as they were given', async () => {
      window.history.replaceState(null, '', '/admin/reports?view=waiters&waiter=7&period=custom&from=2026-02-16&to=2026-02-17')
      const m = useReports(props(answerFor('custom', { view: 'waiters', waiter: 7, from: '2026-02-16', to: '2026-02-17' })))
      expect(m.period.value).toBe('custom')
      expect([m.from.value, m.to.value, m.waiterId.value]).toEqual(['2026-02-16', '2026-02-17', 7])
      expect(params()).toEqual({ view: 'waiters', waiter: '7', period: 'custom', from: '2026-02-16', to: '2026-02-17' })
    })

    it('leaves alone a leftover waiter on the overview view and a leftover range under another period: the owner\'s, and not asked', async () => {
      window.history.replaceState(null, '', '/admin/reports?waiter=7&period=week&from=2026-02-16&to=2026-02-17')
      const m = useReports(props(answerFor('week', {})))
      expect([m.waiterId.value, m.from.value, m.to.value]).toEqual([7, '2026-02-16', '2026-02-17'])
    })

    it('adopting an answer is not a new question: a fetched answer that corrects the period, the range and the waiter causes no second fetch', async () => {
      window.history.replaceState(null, '', '/admin/reports?view=waiters&waiter=9&period=custom&from=2026-02-16&to=2026-02-17')
      const m = useReports(props(answerFor('custom', { view: 'waiters', waiter: 9, from: '2026-02-16', to: '2026-02-17' })))
      // the owner asks for another range; the answer (as the page route would give it) says: no range, today, no waiter
      api.get.mockResolvedValue(answerFor('today', { view: 'waiters' }))
      m.to.value = '2026-02-18'
      await settle()
      expect(api.get).toHaveBeenCalledTimes(1)
      expect([m.period.value, m.from.value, m.to.value, m.waiterId.value]).toEqual(['today', null, null, null])
      expect(params()).toEqual({ view: 'waiters' })
      await settle()
      await settle()
      expect(api.get).toHaveBeenCalledTimes(1)
    })

    it('does not swallow a period change made while the answer was in flight', async () => {
      const d = deferred()
      api.get.mockReturnValueOnce(d.promise).mockResolvedValueOnce(answerFor('month', {}))
      const m = useReports(props())
      m.period.value = 'week'
      await settle()
      // The answer lands in the same tick the owner moves on, before the watcher has turned that into a fetch: the case
      // the guard in load() exists for, and the one a simple "later answer wins" cannot see.
      d.resolve(answerFor('yesterday', {})) // an answer that disagrees with both
      m.period.value = 'month'
      await settle()
      expect(m.period.value).toBe('month')
      expect(api.get).toHaveBeenCalledTimes(2)
      expect(queryOf(lastUrl()).period).toBe('month')
    })

    it('does not swallow a range or a waiter picked while the answer was in flight', async () => {
      const d = deferred()
      api.get.mockReturnValueOnce(d.promise).mockResolvedValueOnce(answerFor('custom', { view: 'waiters', waiter: 12, from: '2026-02-16', to: '2026-02-19' }))
      window.history.replaceState(null, '', '/admin/reports?view=waiters&waiter=7&period=custom&from=2026-02-16&to=2026-02-17')
      const m = useReports(props(answerFor('custom', { view: 'waiters', waiter: 7, from: '2026-02-16', to: '2026-02-17' })))
      m.to.value = '2026-02-18'
      await settle()
      // the first answer dropped the range, the date and the waiter, and lands in the tick the owner picks again
      d.resolve(answerFor('today', { view: 'waiters' }))
      m.pickWaiter(12)
      m.to.value = '2026-02-19'
      await settle()
      expect([m.period.value, m.to.value, m.waiterId.value]).toEqual(['custom', '2026-02-19', 12])
      expect(api.get).toHaveBeenCalledTimes(2)
      expect(queryOf(lastUrl())).toEqual({ view: 'waiters', period: 'custom', from: '2026-02-16', to: '2026-02-19', waiter: '12' })
    })
  })

  it('tolerates an answer with no filters block', async () => {
    api.get.mockResolvedValue({ period: { period: 'week' }, overview: { sales: { value: 9 } } })
    const m = useReports(props())
    m.period.value = 'week'
    await settle()
    expect(sales(m)).toBe(9)
    expect(m.period.value).toBe('week')
  })

  it('does not let an answer for a question already changed land or rewrite the newer choice', async () => {
    const d = deferred()
    api.get.mockReturnValueOnce(d.promise).mockResolvedValueOnce(payload(2))
    const m = useReports(props())
    m.menuId.value = 3
    await settle()
    // the answer for menu 3 resolves (it says "all menus") in the same tick the owner picks menu 5
    d.resolve(payload(3, { filters: { view: 'overview', menu: null, waiter: null, from: null, to: null } }))
    m.menuId.value = 5
    await settle()
    expect(m.menuId.value).toBe(5)
    expect(sales(m)).toBe(2)
    expect(api.get).toHaveBeenCalledTimes(2)
  })

  it('a reload in the same tick as a change is the one fetch: the watcher sees the query already requested', async () => {
    api.get.mockResolvedValue(payload(1))
    const m = useReports(props())
    m.period.value = 'week'
    m.reload()
    await settle()
    expect(api.get).toHaveBeenCalledTimes(1)
  })

  it('the view setter writes only a valid value, so junk never reaches the address bar', async () => {
    api.get.mockResolvedValue(payload(1))
    const m = useReports(props())
    m.view.value = 'junk'
    await settle()
    expect(params()).toEqual({})
    expect(m.view.value).toBe('overview')
    expect(api.get).not.toHaveBeenCalled()
    m.view.value = 'waiters'
    await settle()
    expect(params()).toEqual({ view: 'waiters' })
    m.view.value = 'junk'
    await settle()
    expect(params()).toEqual({})
  })

  it('a failure for a question already changed does not toast, even when it is the newest request', async () => {
    const d = deferred()
    api.get.mockReturnValueOnce(d.promise).mockResolvedValueOnce(payload(2))
    const m = useReports(props())
    m.menuId.value = 3
    await settle()
    // the request fails in the same tick the owner picks menu 5, before the watcher has turned that into a fetch
    d.reject(new ApiError(500, 'error', 'Κάτι πήγε στραβά'))
    m.menuId.value = 5
    await settle()
    expect(useToast().message.value).toBe('')
    expect(sales(m)).toBe(2)
    expect(api.get).toHaveBeenCalledTimes(2)
  })

  it('returns the query the screen is showing, the one string the export button must reuse', async () => {
    window.history.replaceState(null, '', '/admin/reports?waiter=9&period=month&menu=4')
    const m = useReports(props())
    expect(new URLSearchParams(m.query.value).get('waiter')).toBeNull() // dropped on the overview view
    expect(queryOf('x?' + m.query.value)).toEqual({ view: 'overview', period: 'month', menu: '4' })
    api.get.mockResolvedValue(payload(1))
    m.pickWaiter(9)
    await settle()
    expect(lastUrl()).toBe(`/admin/api/reports?${m.query.value}`)
  })
})
