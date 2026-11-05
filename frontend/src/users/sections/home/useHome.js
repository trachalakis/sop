import { ref, computed } from 'vue'
import { api } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'
import { shiftToast } from '../hours/useHours.js'

const HOME_URL = '/users-app/api/home'
const TOGGLE_URL = '/users-app/api/hours/toggle'

/**
 * State and the shift toggle for the employee Home. `props` is `GET /users-app/api/home`'s own payload (`Home::__invoke`
 * embeds it), so first paint and the first re-read cannot disagree.
 *
 * **No client clock.** Whether the employee is on shift, today's minutes, the recording time and the greeting's hour all
 * come from the payload (`shift`, `minutesToday`, `serverNow`) and move only when a payload does: after a toggle, and
 * when a suspended page comes back. Nothing ticks, so nothing here reads the phone's time.
 *
 * **The toggle is the Hours page's** (`POST /users-app/api/hours/toggle`, same locks, same refusals) and its answer is
 * toasted with the Hours sentences. The answer carries the open shift but not today's minutes, so it is applied and the
 * home payload re-read; a 409 (`stale`, `two_open`, `changed`) applies nothing and re-reads too.
 */
export function useHome(props) {
  const user = ref(props.user || { name: '' })
  const shift = ref(props.shift || null)
  const minutesToday = ref(props.minutesToday || 0)
  const apps = ref(props.apps || [])
  const serverNow = ref(props.serverNow)

  /** The toast: `{text, tone}` or null. One at a time, the last wins. */
  const toast = ref(null)
  let toastTimer = null
  function showToast(text, tone = 'ok', ms = 6000) {
    toast.value = { text, tone }
    clearTimeout(toastTimer)
    toastTimer = setTimeout(() => { toast.value = null }, ms)
  }

  const cardState = computed(() => (!shift.value ? 'off' : shift.value.stale ? 'stale' : 'on'))

  const writes = ref(0)
  const busy = computed(() => writes.value > 0)
  /** The newest read or applied answer; an older answer arriving late is dropped. */
  let token = 0

  function apply(payload) {
    token++
    user.value = payload.user
    shift.value = payload.shift
    minutesToday.value = payload.minutesToday
    apps.value = payload.apps
    serverNow.value = payload.serverNow
  }

  async function reload() {
    const mine = ++token
    try {
      const payload = await api.get(HOME_URL)
      if (mine === token) apply(payload)
    } catch {
      // a failed refresh leaves what is on screen
    }
  }

  /**
   * The Start / End button. Guarded here as well as disabled in the card, so a second call while one is in flight, or
   * one on a stale shift (which the server refuses anyway), does nothing.
   */
  async function toggle() {
    if (busy.value || cardState.value === 'stale') return
    writes.value++
    try {
      const answer = await api.post(TOGGLE_URL, {})
      token++
      shift.value = answer.openShift
      serverNow.value = answer.serverNow
      showToast(shiftToast(answer.result, answer.shift, answer.serverNow), 'ok')
      await reload() // today's minutes and the apps are not in the answer
    } catch (e) {
      showToast(e.message || t('common.error.generic'), 'error')
      if (e.status === 409 || e.code === 'network') await reload()
    } finally {
      writes.value--
    }
  }

  const onVisible = () => {
    if (typeof document !== 'undefined' && document.visibilityState === 'visible') reload()
  }
  function start() {
    stop()
    document.addEventListener('visibilitychange', onVisible)
  }
  function stop() {
    document.removeEventListener('visibilitychange', onVisible)
    clearTimeout(toastTimer)
  }

  return { user, shift, minutesToday, apps, serverNow, toast, cardState, busy, toggle, reload, start, stop }
}
