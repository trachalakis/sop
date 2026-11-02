import { ref, computed } from 'vue'
import { api } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'
import { useUrlState } from '../../lib/urlState.js'
import { clock, duration, euros, timeOf, monthKeyOf, yearOf } from '../../lib/format.js'

const HOURS_URL = '/users-app/api/hours'
const MONTH_KEY = /^\d{4}-\d{2}$/

/**
 * State, the toggle, and the display tick for the employee Hours home view. `props` is `GET /users-app/api/hours`'s own
 * payload (`Hours::__invoke` embeds it), so first paint and the first read cannot disagree.
 *
 * **Time comes from the server.** Every timestamp is an ISO string with an offset and is measured against `serverNow`,
 * never against the phone's clock (the phone's clock is the thing a waiter's phone gets wrong). The only thing the
 * client measures is how long ago the payload ARRIVED, on `performance.now()` — monotonic, so a clock that is set to
 * another year or adjusted mid-shift moves nothing. `visibilitychange` re-reads the payload, because a suspended tab's
 * timers stop and the tick would otherwise show the shift as shorter than it is.
 *
 * **Money is anchored, not recomputed.** The open shift's rate was snapshotted when it started and may differ from
 * `rateNow`, so the earned figure grows from `earnedSoFar` at the slope the payload's own two numbers imply
 * (`earnedSoFar / elapsedMinutes` per minute). `rateNow` is used for one case only: a shift less than a minute old
 * (`elapsedMinutes` 0), where there is no slope to read yet and a shift that young was snapshotted at the rate in force
 * a moment ago.
 */
export function useHours(props, { now = () => performance.now() } = {}) {
  const me = ref(props.me || { name: '', rateNow: null, hasRate: false })
  const openShift = ref(props.openShift || null)
  const months = ref(props.months || [])
  const detail = ref(props.detail || null)
  const serverNow = ref(props.serverNow)

  const { month } = useUrlState(['month'])
  /** A `?month=` the server did not open (garbled, or outside the window) is not a month view. */
  const settleMonth = () => {
    if (month.value !== null && (!detail.value || month.value !== detail.value.month || !MONTH_KEY.test(month.value))) month.value = null
  }
  settleMonth()

  /** The toast: `{text, tone}` or null. One at a time, the last wins. */
  const toast = ref(null)
  let toastTimer = null
  function showToast(text, tone = 'ok', ms = 6000) {
    toast.value = { text, tone }
    clearTimeout(toastTimer)
    toastTimer = setTimeout(() => { toast.value = null }, ms)
  }

  // ── the tick ──────────────────────────────────────────────────────────────────────────────────────────────────
  let anchorServerMs = Date.parse(props.serverNow)
  let anchorPerf = now()
  const perf = ref(anchorPerf)
  /** The server's "now", advanced by the monotonic time since the payload arrived. */
  const nowMs = computed(() => anchorServerMs + (perf.value - anchorPerf))
  let interval = null

  function anchor(iso) {
    anchorServerMs = Date.parse(iso)
    anchorPerf = now()
    perf.value = anchorPerf
  }

  const onVisible = () => {
    if (typeof document !== 'undefined' && document.visibilityState === 'visible') reload()
  }
  function start() {
    stop()
    interval = setInterval(() => { perf.value = now() }, 1000)
    document.addEventListener('visibilitychange', onVisible)
  }
  function stop() {
    clearInterval(interval)
    interval = null
    document.removeEventListener('visibilitychange', onVisible)
    clearTimeout(toastTimer)
  }

  // ── the open shift ────────────────────────────────────────────────────────────────────────────────────────────
  const stale = computed(() => Boolean(openShift.value && openShift.value.stale))
  const checkInMs = computed(() => (openShift.value ? Date.parse(openShift.value.checkInAt) : null))
  const elapsedSeconds = computed(() => (openShift.value ? Math.max(0, Math.floor((nowMs.value - checkInMs.value) / 1000)) : 0))
  const elapsedText = computed(() => clock(elapsedSeconds.value))

  /**
   * «Κερδισμένα ως τώρα», or null when there is nothing honest to show: no open shift, a stale one (`earnedSoFar` is
   * ABSENT then, which is not the same as 0), or a shift worth nothing because no rate was ever set.
   */
  const earned = computed(() => {
    const shift = openShift.value
    if (!shift || shift.stale || typeof shift.earnedSoFar !== 'number') return null
    const perMinute = shift.elapsedMinutes > 0 ? shift.earnedSoFar / shift.elapsedMinutes : (me.value.rateNow || 0) / 60
    if (perMinute === 0 && shift.earnedSoFar === 0 && !me.value.hasRate) return null
    const sinceAnchorMinutes = (elapsedSeconds.value - shift.elapsedMinutes * 60) / 60
    return shift.earnedSoFar + perMinute * Math.max(0, sinceAnchorMinutes)
  })

  const cardState = computed(() => (!openShift.value ? 'off' : stale.value ? 'stale' : 'on'))

  // ── the figures ───────────────────────────────────────────────────────────────────────────────────────────────
  const currentMonthKey = computed(() => monthKeyOf(serverNow.value))
  const currentMonth = computed(() => months.value.find((m) => m.current) || { month: currentMonthKey.value, shifts: 0, minutes: 0, money: 0, current: true })

  /** The newest finished span of the current month, from the detail the page opened on. Null when none is known. */
  const lastShift = computed(() => {
    const d = detail.value
    if (!d || d.month !== currentMonthKey.value) return null
    for (const day of d.days || []) {
      for (const span of [...day.spans].reverse()) {
        if (!span.open && span.out && typeof span.minutes === 'number') return span
      }
    }
    return null
  })

  const yearLine = computed(() => {
    const year = yearOf(serverNow.value)
    const rows = months.value.filter((m) => m.month.startsWith(year))
    return {
      year,
      minutes: rows.reduce((n, m) => n + m.minutes, 0),
      money: rows.reduce((n, m) => n + m.money, 0),
    }
  })

  // ── reads and the one write ───────────────────────────────────────────────────────────────────────────────────
  const writes = ref(0)
  const busy = computed(() => writes.value > 0)
  /** The newest read or applied answer; an older answer arriving late is dropped. */
  let token = 0

  function apply(payload) {
    token++
    me.value = payload.me
    openShift.value = payload.openShift
    months.value = payload.months
    detail.value = payload.detail
    serverNow.value = payload.serverNow
    anchor(payload.serverNow)
    settleMonth()
  }

  async function reload() {
    const mine = ++token
    try {
      const url = month.value && MONTH_KEY.test(month.value) ? `${HOURS_URL}?month=${month.value}` : HOURS_URL
      const payload = await api.get(url)
      if (mine !== token) return
      apply(payload)
    } catch {
      // a failed refresh leaves what is on screen; the next tick of the card is still anchored on the last good payload
    }
  }

  /**
   * The Start / End button. Disabled while a request is out (the button reads `busy`), and guarded here too, so a
   * second call while one is in flight does nothing. A 409 means the card on screen was already out of date: the
   * server's sentence is toasted, NOTHING of the refusal is applied, and the payload is re-read.
   */
  async function toggle() {
    if (busy.value || cardState.value === 'stale') return
    writes.value++
    try {
      const answer = await api.post(`${HOURS_URL}/toggle`, {})
      const { result, shift, ...payload } = answer
      apply(payload)
      showToast(toastFor(result, shift, payload.serverNow), 'ok')
    } catch (e) {
      showToast(e.message || t('common.error.generic'), 'error')
      if (e.status === 409 || e.code === 'network') await reload()
    } finally {
      writes.value--
    }
  }

  function toastFor(result, shift, at) {
    if (result === 'discarded') return t('hours.toast.discarded')
    if (result === 'ended') {
      return shift && shift.reason === 'no_rate'
        ? t('hours.toast.endedNoRate', { duration: duration(shift.minutes) })
        : t('hours.toast.ended', { duration: duration(shift.minutes), amount: euros(shift.money) })
    }
    return t('hours.toast.started', { time: timeOf(shift ? shift.in : at) })
  }

  function openMonth(key) { month.value = key }
  function closeMonth() { month.value = null }

  return {
    me, openShift, months, detail, serverNow, month, toast,
    nowMs, elapsedSeconds, elapsedText, earned, cardState, stale,
    currentMonth, currentMonthKey, lastShift, yearLine,
    busy, toggle, reload, openMonth, closeMonth, start, stop,
  }
}
