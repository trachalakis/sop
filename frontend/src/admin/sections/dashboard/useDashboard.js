import { ref, onMounted, onBeforeUnmount } from 'vue'
import { api } from '../../lib/api.js'
import { BASE, POLL_MS } from './dashboard.js'

const FIELDS = ['serverNow', 'dateLine', 'kpis', 'chart', 'topItems', 'rightNow', 'staff']

/** What the page holds of an answer: the payload and nothing else. */
function payloadOf(source) {
  const out = {}
  for (const key of FIELDS) out[key] = source[key] === undefined ? null : source[key]
  return out
}

/**
 * State and the one read-only fetch of the Dashboard. `props` IS the `GET /admin/api/dashboard` payload the page was
 * rendered with (`Api\Dashboard\ListData::payload()` builds both), so first paint and every poll cannot disagree.
 *
 *  - The Dashboard is always "the current trading day as the SERVER sees it", so a poll asks with no date at all: a
 *    page left open past the 02:00/05:00 boundary rolls onto the new day by itself.
 *  - No client clock: nothing ticks between answers, and "now" is the payload's `serverNow`/`dateLine`.
 *  - Every poll takes a token (`seq`); only the newest one may apply its answer, so a slow poll that was overtaken can
 *    not put older figures back. A poll that fails keeps what is on screen and raises `stale` quietly, with no toast
 *    every 15 seconds, and the next good answer clears it.
 *  - No fetch on mount; a tab coming back to the foreground re-reads at once instead of waiting for the interval.
 */
export function useDashboard(props) {
  const data = ref(payloadOf(props))
  const stale = ref(false)

  let seq = 0
  let timer = null

  async function poll() {
    const mine = ++seq
    try {
      const answer = await api.get(BASE)
      if (mine !== seq) return
      data.value = payloadOf(answer)
      stale.value = false
    } catch (e) {
      if (mine === seq) stale.value = true
    }
  }

  const onVisible = () => { if (document.visibilityState === 'visible') poll() }

  onMounted(() => {
    timer = setInterval(poll, POLL_MS)
    document.addEventListener('visibilitychange', onVisible)
  })
  onBeforeUnmount(() => {
    if (timer !== null) clearInterval(timer)
    timer = null
    document.removeEventListener('visibilitychange', onVisible)
    seq++ // an answer still on its way has no page to land on
  })

  return { data, stale, poll }
}
