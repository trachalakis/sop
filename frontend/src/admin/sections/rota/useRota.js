import { ref, computed, watch } from 'vue'
import { api } from '../../lib/api.js'
import { errorMessage, refusalMessage } from '../../lib/errors.js'
import { t } from '../../lib/i18n.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import {
  BASE, DAY, DAY_MINUTES, DEFAULT_WINDOW, RANGES, rangeWindow, minuteShifts, shiftCost, warningsFor, seedShift,
  snapResize, wallTime, shiftDay, weekdayIndex, serverToday,
} from './rota.js'

const FIELDS = ['date', 'serverNow', 'window', 'roles', 'people', 'shifts', 'totals']
// A refusal the editor shows beside what it refused (the 14-hour rule, a bad time): not a toast, which would say it twice.
const EXPECTED = new Set([409, 422])

/** What the page holds of an answer: the payload and nothing else. */
function payloadOf(source) {
  const out = {}
  for (const key of FIELDS) out[key] = source[key] === undefined ? null : source[key]
  return out
}

const isPayload = (answer) => !!(answer && answer.date && Array.isArray(answer.shifts))

/**
 * State and the calls of the Rota page. `props` IS the `GET /admin/api/rota` payload the page was rendered with
 * (`Api\Rota\ListData::payload()` is the one builder: the page, every read and every write answer it).
 *
 *  - The URL holds one piece of state, `?date=`, and is trusted for nothing: the SERVER chooses what a missing or
 *    unusable day opens (today). The answer is read back (`adopt`) so the URL says what is on screen; today is the
 *    empty key. Navigation is unbounded (it is a planning tool): any well-formed day is asked for.
 *  - WHAT IS ON SCREEN is `data`, never the URL. A failed read keeps it and raises `failed` for a retry.
 *  - There is NO client clock in here: "today" is `data.date.today` / `serverToday(serverNow)`, and the editor's
 *    minutes are the grid's (minutes from the rota day's Athens midnight), not instants.
 *  - Every read carries a sequence token and a write that lands bumps it, so a slow read can never put an older day
 *    back over what a write just answered. No poll: a rota is edited, not watched.
 *  - Writes (`save`, `remove`, `resize`, `copyLastWeek`) never throw: `{ok: true}` after applying the whole refreshed
 *    day, or `{ok: false, status, fields, message}`. A 409/422 changes nothing and is NOT toasted (the editor shows
 *    it); anything else is toasted, and a 404 (the shift is already gone) also re-reads the day.
 *  - `draft` is the editor's shift: `{id: ?int, userId: ?int, roleId, in, out}` in grid minutes (`out` may run past
 *    1440). `editor` derives its cost and warnings from the draft with the pure helpers in `rota.js`.
 *  - No fetch on mount, and `useUrlState` reads `window.location` at construction, so a mount test must `replaceState`
 *    before it mounts.
 */
export function useRota(props) {
  const data = ref(payloadOf(props))
  const url = useUrlState(['date'])
  const { show } = useToast()
  const loading = ref(false)
  const failed = ref(false)
  const saving = ref(false)
  const range = ref('all')
  const draft = ref(null)

  const dateKey = computed({
    get: () => (DAY.test(url.date.value || '') ? url.date.value : null),
    set: (v) => { url.date.value = DAY.test(v || '') ? v : null },
  })

  // The day on screen, from the payload: a failed read does not move the label or the arrows.
  const shownKey = computed(() => (data.value.date && data.value.date.key) || null)
  const isToday = computed(() => !!(data.value.date && data.value.date.today))
  const today = computed(() => (data.value.serverNow ? serverToday(data.value.serverNow) : null))
  const prevKey = computed(() => (shownKey.value ? shiftDay(shownKey.value, -1) : null))
  const nextKey = computed(() => (shownKey.value ? shiftDay(shownKey.value, 1) : null))
  /** The genitive weekday of the day on screen, for «Αντιγραφή προηγούμενης {day}». */
  const weekdayGen = computed(() => (shownKey.value ? t(`rota.weekdaysGen.${weekdayIndex(shownKey.value)}`) : ''))

  const gridWindow = computed(() => data.value.window || DEFAULT_WINDOW)
  const view = computed(() => rangeWindow(range.value, gridWindow.value))
  const shifts = computed(() => (shownKey.value ? minuteShifts(data.value.shifts, shownKey.value) : []))
  const people = computed(() => data.value.people || [])
  const roles = computed(() => data.value.roles || [])
  const personById = (id) => people.value.find((p) => p.id === id) || null
  const roleById = (id) => roles.value.find((r) => r.id === id) || null
  const hasShifts = computed(() => shifts.value.length > 0)

  const query = computed(() => (dateKey.value === null ? '' : `date=${dateKey.value}`))
  let requested = null
  let seq = 0

  /** Makes the URL say what the answer on screen is for. Reading an answer back is not a new question. */
  function adopt() {
    const d = data.value.date
    dateKey.value = d && !d.today ? d.key : null
    requested = query.value
  }

  function apply(answer) {
    data.value = payloadOf(answer)
    failed.value = false
    adopt()
  }

  async function load() {
    const mine = ++seq
    const sent = query.value
    requested = sent
    loading.value = true
    try {
      const answer = await api.get(sent ? `${BASE}?${sent}` : BASE)
      if (mine !== seq || query.value !== sent) return
      apply(answer)
    } catch (e) {
      if (mine !== seq || query.value !== sent) return
      failed.value = true
      show(errorMessage(e))
    } finally {
      if (mine === seq) loading.value = false
    }
  }

  const reload = () => load()

  /** Opens a day. Today (as the server sees it) is the empty key, so a page left open rolls over without a stale link. */
  function goTo(key) {
    if (!DAY.test(key || '')) return
    draft.value = null
    dateKey.value = key === today.value ? null : key
  }
  const goPrev = () => prevKey.value && goTo(prevKey.value)
  const goNext = () => nextKey.value && goTo(nextKey.value)
  function goToday() {
    draft.value = null
    dateKey.value = null
  }

  function setRange(next) {
    if (RANGES.includes(next)) range.value = next
  }

  // ---- the editor --------------------------------------------------------------------------------------------------

  /** A click on an empty stretch of a role row (or the «+ Προσθήκη βάρδιας» button, which passes a role and a minute). */
  function openNew(roleId, clickMinute) {
    if (draft.value) return // an open editor keeps its unsaved edits: close it first
    const seeded = seedShift(roleId, clickMinute ?? 1020, view.value.endMinute)
    draft.value = { id: null, userId: null, ...seeded }
  }
  function openEdit(id) {
    const shift = shifts.value.find((x) => x.id === id)
    draft.value = shift ? { id: shift.id, userId: shift.userId, roleId: shift.roleId, in: shift.in, out: shift.out } : null
  }
  function closeEditor() {
    draft.value = null
  }
  function setDraft(patch) {
    if (draft.value) draft.value = { ...draft.value, ...patch }
  }

  /** The draft's cost and warnings, from the person's OTHER shifts that day (the draft itself excluded). */
  const editor = computed(() => {
    const d = draft.value
    if (!d) return null
    const person = d.userId === null ? null : personById(d.userId)
    const others = person ? shifts.value.filter((x) => x.userId === person.id && x.id !== d.id) : []
    const role = roleById(d.roleId)
    return {
      person,
      role,
      warnings: warningsFor(d, person, role ? role.label : '', others),
      cost: person ? shiftCost(d, person.rate, others) : null,
      nextDay: d.out <= d.in || d.out > DAY_MINUTES,
    }
  })

  // ---- the writes --------------------------------------------------------------------------------------------------

  function refusal(e) {
    const status = e && e.status
    if (!EXPECTED.has(status)) show(errorMessage(e))
    // The shift is gone (someone else removed it): what is on screen is out of date, so read it again.
    if (status === 404) load()
    return { ok: false, status: status || 0, fields: e && e.fields && typeof e.fields === 'object' ? e.fields : {}, message: refusalMessage(e) }
  }

  /** One door for the writes: the answer is the whole refreshed day, applied wholesale. */
  async function write(call) {
    saving.value = true
    let answer
    try {
      answer = await call()
    } catch (e) {
      return refusal(e)
    } finally {
      saving.value = false
    }
    if (!isPayload(answer)) return refusal(null) // a 2xx we cannot read: report it, patch nothing
    seq++
    loading.value = false
    apply(answer)
    return { ok: true }
  }

  const bodyOf = (d) => {
    const key = shownKey.value
    // An end at or before the start is the next morning: say so explicitly, as the server would roll it anyway.
    const out = d.out <= d.in ? d.out + DAY_MINUTES : d.out
    return { date: key, userId: d.userId, roleId: d.roleId, startAt: wallTime(key, d.in), endAt: wallTime(key, out) }
  }

  /** Creates or edits the draft; on success the editor closes. */
  async function save() {
    const d = draft.value
    if (!d || !shownKey.value) return { ok: false, status: 0, fields: {}, message: t('common.error.generic') }
    const result = await write(() => (d.id === null ? api.post(`${BASE}/shifts`, bodyOf(d)) : api.put(`${BASE}/shifts/${d.id}`, bodyOf(d))))
    if (result.ok) draft.value = null
    return result
  }

  /** Deletes the shift being edited (a hard delete); on success the editor closes. */
  async function remove() {
    const d = draft.value
    if (!d || d.id === null) return { ok: false, status: 0, fields: {}, message: t('common.error.generic') }
    const result = await write(() => api.delete(`${BASE}/shifts/${d.id}`))
    if (result.ok) draft.value = null
    return result
  }

  /** A drag's landing: moves ONLY the end of an existing shift (snapped, at least an hour, inside the window). */
  function resize(id, endMinute) {
    const shift = shifts.value.find((x) => x.id === id)
    if (!shift) return Promise.resolve({ ok: false, status: 404, fields: {}, message: t('common.error.generic') })
    const out = snapResize(endMinute, shift.in, gridWindow.value.endMinute)
    if (out === shift.out) return Promise.resolve({ ok: true })
    return write(() => api.put(`${BASE}/shifts/${id}`, bodyOf({ ...shift, out })))
  }

  /** Copies the same weekday of last week onto the (empty) day on screen. */
  function copyLastWeek() {
    if (!shownKey.value) return Promise.resolve({ ok: false, status: 0, fields: {}, message: t('common.error.generic') })
    const key = shownKey.value
    return write(() => api.post(`${BASE}/copy-week`, { date: key }))
  }

  adopt()
  watch(query, (next) => { if (next !== requested) load() })

  return {
    data, loading, failed, saving, range, draft, view, window: gridWindow, shifts, people, roles, hasShifts,
    shownKey, isToday, today, prevKey, nextKey, weekdayGen, personById, roleById, editor,
    goTo, goPrev, goNext, goToday, setRange, reload,
    openNew, openEdit, closeEditor, setDraft, save, remove, resize, copyLastWeek,
  }
}
