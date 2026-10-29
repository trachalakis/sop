import { ref, computed, watch } from 'vue'
import { api } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'

const BASE = '/admin/api'
const PERIODS = ['today', 'yesterday', 'week', 'month', 'custom']

function toId(value) {
  const n = Number(value)
  return value !== null && value !== undefined && value !== '' && Number.isInteger(n) && n > 0 ? n : null
}

const toDate = (value) => (typeof value === 'string' && value !== '' ? value : null)

/**
 * State and the one read-only fetch for the Reports page. props = { data, menus }, `data` being the payload the page
 * was rendered with (`{period, filters, overview?, waiters?}`).
 *
 * The URL holds six pieces of state (`view`, `period`, `from`, `to`, `menu`, `waiter`) and is trusted for none of them:
 * `useUrlState` hands back a string or null. Everything that changes the QUERY, and nothing else, fetches, once per
 * tick however many pieces moved. A fetch carries a sequence token so a slow answer cannot land over a newer one.
 * There is no write path here, so there is nothing to refuse, roll back or conflict.
 *
 * A custom period with no `from` or no `to` is not a question yet, so it asks nothing: it supersedes whatever is in
 * flight (an answer for the period the owner just left must not land under the custom tab), forgets what was last
 * requested (so going back to that period fetches again, instead of being skipped as "already shown") and clears
 * `loading`. A bare early return would leave stale figures under the wrong tab; do not shortcut it.
 *
 * Contract for the components built on this (Tasks 11-15):
 *  - After a failure STATE AND SCREEN DISAGREE: the tab says Month while the figures are today's. `data.period` is the
 *    only truth. Take headings, `periodText` and the empty-state period name from `data.period`, never from the state
 *    `period`, or the screen lies after any failure and during any slow fetch.
 *  - There is no retry signal: clicking the tab that is already selected is a no-op (the query is unchanged), so
 *    `reload()` must be wired to something visible.
 *  - `loading` means "an answer is pending", not "show nothing". The old figures stay underneath, so dim them, do not
 *    blank them.
 *  - `data` can be null (a page rendered without a payload).
 *  - No fetch on mount, and `useUrlState` reads `window.location` at construction, so a mount test must `replaceState`
 *    before it mounts.
 *  - `query` is the one string the screen is showing, built once: the export button must open
 *    `/admin/api/reports/export?${query}` rather than rebuild it (a rebuilt string would send the leftover `waiter` on
 *    the overview view, which `query` deliberately drops).
 *  - In tests, a mocked answer must echo the menu asked for or omit `filters.menu` (the menu is read back from the
 *    answer), and `api.get.mockReset()` is needed because `vi.clearAllMocks` leaves `mockReturnValueOnce` queues that
 *    cascade into the next test.
 *  - Prefer `flushPromises` to this file's test `settle()` in component tests: `settle()` counts microtasks.
 */
export function useReports(props) {
  const data = ref(props.data || null)
  const url = useUrlState(['view', 'period', 'from', 'to', 'menu', 'waiter'])
  const { show } = useToast()
  const loading = ref(false)

  const view = computed({
    get: () => (url.view.value === 'waiters' ? 'waiters' : 'overview'),
    set: (v) => { url.view.value = v === 'waiters' ? 'waiters' : null },
  })
  const period = computed({
    get: () => (PERIODS.includes(url.period.value) ? url.period.value : 'today'),
    set: (v) => { url.period.value = PERIODS.includes(v) && v !== 'today' ? v : null },
  })
  const from = computed({ get: () => toDate(url.from.value), set: (v) => { url.from.value = toDate(v) } })
  const to = computed({ get: () => toDate(url.to.value), set: (v) => { url.to.value = toDate(v) } })
  const menuId = computed({ get: () => toId(url.menu.value), set: (v) => { url.menu.value = toId(v) === null ? null : String(v) } })
  const waiterId = computed({ get: () => toId(url.waiter.value), set: (v) => { url.waiter.value = toId(v) === null ? null : String(v) } })

  /**
   * What the server is asked. A custom range is sent only for a custom period and a waiter only for the waiters view:
   * the server validates `from`, `to` and `waiter` whenever they are present (an unknown waiter is a 422), so a
   * leftover from an earlier choice must not be able to refuse a question that never used it, nor refetch one.
   */
  const query = computed(() => {
    const q = new URLSearchParams()
    q.set('view', view.value)
    q.set('period', period.value)
    if (period.value === 'custom') {
      if (from.value !== null) q.set('from', from.value)
      if (to.value !== null) q.set('to', to.value)
    }
    if (menuId.value !== null) q.set('menu', String(menuId.value))
    if (view.value === 'waiters' && waiterId.value !== null) q.set('waiter', String(waiterId.value))
    return q.toString()
  })

  // The query the latest fetch was made for, or the page's first paint was adopted at. A change that leaves it as it was
  // asks nothing new. Null until there is one: the page's own payload answers the URL as it arrived.
  let requested = null
  // Bumped by every fetch, so only the latest one may land.
  let seq = 0

  /**
   * The answer says which question it answered, and the state is made to say the same, so the URL is the truth about
   * the figures on screen. Not everything is asked as it was given:
   *  - `menu`: an unknown but well-formed id becomes "all menus" and comes back as `filters.menu: null`.
   *  - `period`, `from`, `to`, `waiter`: the PAGE (not the endpoint) opens on something instead of refusing a
   *    hand-edited URL, dropping the key the endpoint would have refused, and a custom range that loses a date falls
   *    back to today. Without reading that back the screen is right and the state is not, and the page then raises a
   *    "could not load" alert after zero fetches, whose retry only repeats the junk.
   * `filters` carries no period (it is `payload.period.period`), and `from`/`to` are the echo of what was asked, so they
   * are read only where they mean something: for a custom period, or where the state was custom and the answer is not
   * (to forget the range that was dropped). A leftover range under another period is the owner's, and the query already
   * ignores it. The same for `waiter`, which is only asked, and so only answered, on the per-waiter view.
   * (`view` is sanitised too, but it is only ever sent already valid.)
   *
   * Reading an answer back is not a new question (`requested`), and it is only ever called for an answer that is still
   * wanted: `load()` drops one whose question was changed meanwhile before it gets here, so a choice made while the
   * answer was in flight is not overwritten.
   */
  function adopt(payload) {
    const filters = payload && payload.filters
    if (!filters || typeof filters !== 'object' || filters.menu === undefined) return
    const answered = payload.period && typeof payload.period.period === 'string' ? payload.period.period : null
    const wasCustom = period.value === 'custom'
    menuId.value = filters.menu
    if (answered !== null) period.value = answered
    if ((answered === 'custom' || wasCustom) && filters.from !== undefined && filters.to !== undefined) {
      from.value = filters.from
      to.value = filters.to
    }
    if (filters.view === 'waiters' && filters.waiter !== undefined) waiterId.value = filters.waiter
    // Reading the answer back is not a new question.
    requested = query.value
  }

  async function load() {
    const mine = ++seq
    // Not a question yet: see the docblock. Supersede, forget, and stop loading; do not merely return.
    if (period.value === 'custom' && (from.value === null || to.value === null)) {
      requested = null
      loading.value = false
      return
    }
    const sent = query.value
    requested = sent
    loading.value = true
    try {
      const payload = await api.get(`${BASE}/reports?${sent}`)
      // Superseded by a newer fetch, or by a change the watcher has not turned into one yet: the answer is for a
      // question nobody is asking any more, and its filters must not overwrite the choice that replaced it.
      if (mine !== seq || query.value !== sent) return
      data.value = payload
      adopt(payload)
    } catch (e) {
      if (mine !== seq || query.value !== sent) return
      show(e.message)
    } finally {
      if (mine === seq) loading.value = false
    }
  }

  /** Fetches the current question again: a retry after a failure, or a refresh of figures that have moved on. */
  function reload() {
    return load()
  }

  /** The per-waiter view is a selection: both pieces move together, so the watcher below sees one change. */
  function pickWaiter(id) {
    view.value = 'waiters'
    waiterId.value = id
  }

  // The first paint is the page's own payload, so there is no fetch on mount; what it says is still read back.
  adopt(props.data)
  watch(query, (next) => { if (next !== requested) load() })

  return { view, period, from, to, menuId, waiterId, query, data, loading, reload, pickWaiter }
}
