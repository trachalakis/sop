import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import { api } from '../../lib/api.js'
import { errorMessage } from '../../lib/errors.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { BASE, DAY, POLL_MS } from './attendance.js'

const FIELDS = ['day', 'serverNow', 'summary', 'onShiftNow', 'rows', 'totals', 'banner']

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

  return { data, loading, failed, stale, goTo, reload, poll }
}
