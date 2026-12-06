import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import { api } from '../../lib/api.js'
import { errorMessage, refusalMessage } from '../../lib/errors.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { BASE, DAY, POLL_MS } from './attendance.js'

const FIELDS = ['day', 'serverNow', 'summary', 'onShiftNow', 'rows', 'totals', 'flaggedCount', 'banner']
// A refusal the edit dialog shows beside what it refused (the overlap, the 16-hour rule): not a toast, which would say it twice.
const EXPECTED = new Set([409, 422])

/** What the page holds of an answer: the payload and nothing else. */
function payloadOf(source) {
  const out = {}
  for (const key of FIELDS) out[key] = source[key] === undefined ? null : source[key]
  return out
}

/**
 * State and the one read-only fetch of the Who's working page. `props` IS the `GET /admin/api/attendance` payload the
 * page was rendered with (`Api\Attendance\ListAttendance::payload()` is the one builder: the page, every poll and
 * every navigation answer it).
 *
 *  - The URL holds one piece of state, `?day=`, and is trusted for nothing: the SERVER chooses what a missing or
 *    unusable day opens (today). The answer is read back (`adopt`) and the URL is made to say what is on screen; today
 *    is the empty key, so a page left open over midnight rolls onto the new day without a stale link.
 *  - WHAT IS ON SCREEN is `data`, never the URL: after a failed read the URL names a day the figures are not for, so
 *    the label and the arrows read `data.day`, and `failed` raises a retry.
 *  - There is NO client clock in here. "Today" is `data.day.today`, a running shift's hours are the payload's
 *    `minutes`, and the poll only re-reads; nothing ticks between answers.
 *  - The poll fires every `POLL_MS` ONLY while the day on screen is today (a past day is static, so asking again
 *    would only cost a query). It asks for no day at all, which is "today as the server sees it". It is skipped while
 *    a navigation read or another poll is out.
 *  - Every read carries a sequence token (`seq`): a navigation bumps it, so a slow poll that was already in flight
 *    can not put today's figures back over the day the owner just opened, and a newer answer can not be overwritten by
 *    an older one. A poll that fails keeps what is on screen and raises `stale` quietly (no toast every 15 seconds).
 *  - No fetch on mount, and `useUrlState` reads `window.location` at construction, so a mount test must `replaceState`
 *    before it mounts.
 */
export function useAttendance(props) {
  const data = ref(payloadOf(props))
  const url = useUrlState(['day'])
  const { show } = useToast()
  const loading = ref(false)
  const failed = ref(false)
  const stale = ref(false)
  // The scan id of the row whose edit dialog is open, or null. A row-level delete keeps its own confirm state in the page.
  const editing = ref(null)

  const dayKey = computed({
    get: () => (DAY.test(url.day.value || '') ? url.day.value : null),
    set: (v) => { url.day.value = DAY.test(v || '') ? v : null },
  })

  const isToday = computed(() => !!(data.value.day && data.value.day.today))
  const query = computed(() => (dayKey.value === null ? '' : `day=${dayKey.value}`))
  const endpoint = (q) => (q ? `${BASE}?${q}` : BASE)

  let seq = 0
  let pollSeq = null
  let timer = null

  /** Makes the URL say what the answer on screen is for. Today is the default, so it needs no key. */
  function adopt() {
    const d = data.value.day
    dayKey.value = d && !d.today ? d.key : null
  }

  function apply(answer) {
    data.value = payloadOf(answer)
    failed.value = false
    stale.value = false
    adopt()
  }

  /** A navigation (or a retry): reads the day the URL names. */
  async function load() {
    const mine = ++seq
    loading.value = true
    try {
      const answer = await api.get(endpoint(query.value))
      if (mine !== seq) return
      apply(answer)
    } catch (e) {
      if (mine !== seq) return
      failed.value = true
      show(errorMessage(e))
    } finally {
      if (mine === seq) loading.value = false
    }
  }

  const reload = () => load()

  /** The live refresh. Asks for today as the server sees it, so it also carries the page past midnight. */
  async function poll() {
    if (!isToday.value || loading.value || pollSeq === seq) return
    const mine = ++seq
    pollSeq = mine
    try {
      const answer = await api.get(BASE)
      if (mine !== seq) return
      apply(answer)
    } catch (e) {
      if (mine === seq) stale.value = true
    } finally {
      if (pollSeq === mine) pollSeq = null
    }
  }

  /** `key` is a day on the calendar; the server's own today is the empty key, whatever the page last believed it was. */
  function goTo(key) {
    if (!DAY.test(key || '')) return
    const target = key === data.value.day.max ? null : key
    dayKey.value = target
    const shown = isToday.value ? null : data.value.day.key
    if (target === shown) {
      // Back to what is on screen: nothing to ask, and a read still on its way for another day is not wanted.
      seq++
      loading.value = false
      failed.value = false
      return
    }
    load()
  }

  // ---- edits ----
  //
  // Correcting a shift from this page writes with the Timesheets core (the same person lock, the same validation), but
  // the answer is the ATTENDANCE day the page is viewing, not a month, so it is applied just like a poll's: the whole
  // payload wholesale, `seq` bumped so a slow poll already out can not put the pre-write figures back.

  const openEdit = (scanId) => { editing.value = scanId }
  const closeDialog = () => { editing.value = null }

  /** The day on screen (what the figures are for), sent with every write so the server answers the same day. */
  const viewedDay = () => (data.value.day && data.value.day.key) || null

  function refusal(e) {
    const status = e && e.status
    if (!EXPECTED.has(status)) show(errorMessage(e))
    // The row is gone (a race with the employee's own clock): close the dialog and read the day again.
    if (status === 404) { editing.value = null; load() }
    return { ok: false, status: status || 0, fields: e && e.fields && typeof e.fields === 'object' ? e.fields : {}, message: refusalMessage(e) }
  }

  /** One door for both writes: the answer is the refreshed day, applied wholesale, and it wins any poll in flight. */
  async function write(call) {
    let answer
    try {
      answer = await call()
    } catch (e) {
      return refusal(e)
    }
    if (!answer || !answer.day || !Array.isArray(answer.rows)) return refusal(null) // a 2xx we cannot read
    seq++
    loading.value = false
    apply(answer)
    return { ok: true }
  }

  const editEntry = (scanId, body) => write(() => api.put(`${BASE}/entries/${scanId}`, { ...body, day: viewedDay() }))
  const deleteEntry = (scanId) => write(() => api.delete(`${BASE}/entries/${scanId}?day=${viewedDay()}`))

  function start() {
    stop()
    timer = setInterval(poll, POLL_MS)
  }
  function stop() {
    if (timer !== null) clearInterval(timer)
    timer = null
  }

  adopt()
  onMounted(() => watch(isToday, (today) => (today ? start() : stop()), { immediate: true }))
  onBeforeUnmount(stop)

  return { data, loading, failed, stale, editing, goTo, reload, poll, openEdit, closeDialog, editEntry, deleteEntry }
}
