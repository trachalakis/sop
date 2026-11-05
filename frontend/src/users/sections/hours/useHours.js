import { ref, computed, watch } from 'vue'
import { api } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'
import { useUrlState } from '../../lib/urlState.js'
import { clock, duration, euros, timeOf, monthKeyOf, yearOf } from '../../lib/format.js'

const HOURS_URL = '/users-app/api/hours'
const MONTH_KEY = /^\d{4}-\d{2}$/

/** The sentence a toggle answer is toasted with. Shared with the employee Home, which toggles the same shift. */
export function shiftToast(result, shift, at) {
  if (result === 'discarded') return t('hours.toast.discarded')
  if (result === 'ended') {
    return shift && shift.reason === 'no_rate'
      ? t('hours.toast.endedNoRate', { duration: duration(shift.minutes) })
      : t('hours.toast.ended', { duration: duration(shift.minutes), amount: euros(shift.money) })
  }
  return t('hours.toast.started', { time: timeOf(shift ? shift.in : at) })
}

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
 * `rateNow`, so the earned figure grows from `earnedSoFar` at the payload's `openShift.rate`, the scan's own snapshot.
 * It is never derived back from `earnedSoFar / elapsedMinutes` (that figure is rounded to the cent, and a slope read off
 * it at minute 1 is about 3% out) and never from `rateNow`.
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

  /**
   * The current month's detail, kept apart from `detail`: `detail` follows `?month=` (a month view replaces it), but
   * the home card's «Τελευταία βάρδια» must survive opening a month and coming back without a flash of «no shifts».
   */
  const homeDetail = ref(detail.value && detail.value.month === monthKeyOf(props.serverNow) ? detail.value : null)
  /** True after a failed read while a month view is open: the month view says so and offers a retry, not a forever-spinner. */
  const failed = ref(false)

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
    // A month the page opened on carries its own detail, but it is re-read like every month view is.
    if (month.value !== null) reload()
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
   * ABSENT then, which is not the same as 0), or a shift snapshotted at no rate (`rate` 0: its money is not knowable,
   * and «0,00 €» would claim it is; the card shows the no-rate note instead, see `cardHasRate`).
   */
  const earned = computed(() => {
    const shift = openShift.value
    if (!shift || shift.stale || typeof shift.earnedSoFar !== 'number') return null
    if (!(shift.rate > 0)) return null
    const sinceAnchorMinutes = (elapsedSeconds.value - shift.elapsedMinutes * 60) / 60
    return shift.earnedSoFar + (shift.rate / 60) * Math.max(0, sinceAnchorMinutes)
  })

  /**
   * Whether the card should claim a rate exists. While a shift runs it is THAT shift's snapshot that matters (a rate
   * set after the shift began does not price it); otherwise it is the rate in force now.
   */
  const cardHasRate = computed(() => {
    const shift = openShift.value
    return shift && !shift.stale ? shift.rate > 0 : me.value.hasRate
  })

  const cardState = computed(() => (!openShift.value ? 'off' : stale.value ? 'stale' : 'on'))

  // ── the figures ───────────────────────────────────────────────────────────────────────────────────────────────
  const currentMonthKey = computed(() => monthKeyOf(serverNow.value))
  const currentMonth = computed(() => months.value.find((m) => m.current) || { month: currentMonthKey.value, shifts: 0, minutes: 0, money: 0, current: true })

  /**
   * The newest REAL finished span of the current month, from the detail the page opened on. Null when none is known.
   * A span the server could not account for (zero minutes, or `inverted`/`future`) is a typo row, not «your last
   * shift»; a `no_rate` span is real work with no money and still counts.
   */
  const lastShift = computed(() => {
    const d = homeDetail.value
    if (!d || d.month !== currentMonthKey.value) return null
    for (const day of d.days || []) {
      for (const span of [...day.spans].reverse()) {
        if (!span.open && span.out && span.minutes > 0 && span.reason !== 'inverted' && span.reason !== 'future') return span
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

  /**
   * Take a payload as the truth. `settle: false` is for an answer that is known not to carry the open month's detail
   * (the toggle's: it always answers the CURRENT month), which must not bounce a month view home — the caller re-reads.
   */
  function apply(payload, { settle = true } = {}) {
    token++
    me.value = payload.me
    openShift.value = payload.openShift
    months.value = payload.months
    detail.value = payload.detail
    if (payload.detail && payload.detail.month === monthKeyOf(payload.serverNow)) homeDetail.value = payload.detail
    serverNow.value = payload.serverNow
    anchor(payload.serverNow)
    if (settle) settleMonth()
  }

  async function reload() {
    const mine = ++token
    try {
      const url = month.value && MONTH_KEY.test(month.value) ? `${HOURS_URL}?month=${month.value}` : HOURS_URL
      const payload = await api.get(url)
      if (mine !== token) return
      apply(payload)
      failed.value = false
    } catch {
      // a failed refresh leaves what is on screen; the next tick of the card is still anchored on the last good payload
      if (mine === token) failed.value = true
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
      // The answer is the CURRENT month's detail: with a month view open it must not close it, and the month view's
      // own figures are re-read (the shift just recorded is in them).
      const monthOpen = month.value !== null
      apply(payload, { settle: !monthOpen })
      showToast(shiftToast(result, shift, payload.serverNow), 'ok')
      if (monthOpen) reload()
    } catch (e) {
      showToast(e.message || t('common.error.generic'), 'error')
      if (e.status === 409 || e.code === 'network') await reload()
    } finally {
      writes.value--
    }
  }

  // A month the user opens is read the moment it opens: `detail` is still the current month's until the answer lands.
  watch(month, (key) => { if (key !== null) { failed.value = false; reload() } })

  function openMonth(key) { month.value = key }
  function closeMonth() {
    month.value = null
    // A page that opened straight onto a month never held the current month's detail: the home card needs it.
    if (!homeDetail.value || homeDetail.value.month !== currentMonthKey.value) reload()
  }

  return {
    me, openShift, months, detail, serverNow, month, toast,
    nowMs, elapsedSeconds, elapsedText, earned, cardHasRate, cardState, stale,
    currentMonth, currentMonthKey, lastShift, yearLine,
    busy, failed, toggle, reload, openMonth, closeMonth, start, stop,
  }
}
