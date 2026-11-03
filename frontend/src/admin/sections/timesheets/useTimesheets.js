import { ref, computed, watch } from 'vue'
import { api } from '../../lib/api.js'
import { errorMessage, refusalMessage } from '../../lib/errors.js'
import { t } from '../../lib/i18n.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { shiftMonth } from './timesheets.js'

const BASE = '/admin/api/timesheets'
const FIELDS = ['person', 'roster', 'month', 'kpis', 'days', 'issues', 'serverNow']
const MONTH = /^\d{4}-(0[1-9]|1[0-2])$/
// A refusal the dialog shows beside what it refused (the overlap, the 16-hour rule): not a toast, which would say it twice.
const EXPECTED = new Set([409, 422])

function toId(value) {
  const n = Number(value)
  return value !== null && value !== undefined && value !== '' && Number.isInteger(n) && n > 0 ? n : null
}

/** What the page holds of an answer: the payload and nothing else (a write answers it with `result` and `entryId` too). */
function payloadOf(source) {
  const out = {}
  for (const key of FIELDS) out[key] = source[key] === undefined ? null : source[key]
  return out
}

/**
 * State and the calls of the Timesheets page. `props` IS the `GET /admin/api/timesheets` payload the page was rendered
 * with (`Api\Timesheets\ListTimesheet::payload()` is the one builder: the page, the read and every write answer it).
 *
 * The URL holds two pieces of state, `person` and `month`, and is trusted for neither: it hands back a string, a
 * garbled one is no question, and the SERVER chooses what a missing or unusable one opens (the first rostered person,
 * the current month). So the answer is read back (`adopt`) and the URL is made to say what is on screen: a write that
 * lands in another month moves the page there, with no second read. The current month is the empty `month`.
 *
 *  - WHAT IS ON SCREEN is `data`, never the URL: after a failed read the URL names a month the figures are not for, so
 *    headings and the month buttons are read off `data.month`, and `failed` raises a retry.
 *  - Every read carries a sequence token; a write that lands also bumps it, so a read that was already in flight can not
 *    put older figures back over what the write just answered.
 *  - Writes (`addEntry`, `editEntry`, `deleteEntry`) never throw: `{ok: true, entryId}` after applying the whole refreshed
 *    month, or `{ok: false, status, fields, message}`. A 409 or 422 changes nothing and is NOT toasted (the dialog shows
 *    it); anything else is toasted, and a 404 (the entry is already gone) also re-reads the month.
 *  - `dialog` is what the affordances open (`{mode: 'edit', scanId}` or `{mode: 'add', date}`); the edit dialog draws it.
 *  - No fetch on mount, and `useUrlState` reads `window.location` at construction, so a mount test must `replaceState`
 *    before it mounts.
 */
export function useTimesheets(props) {
  const data = ref(payloadOf(props))
  const url = useUrlState(['person', 'month'])
  const { show } = useToast()
  const loading = ref(false)
  const failed = ref(false)
  const onlyFlagged = ref(false)
  const dialog = ref(null)

  const personId = computed({
    get: () => toId(url.person.value),
    set: (v) => { url.person.value = toId(v) === null ? null : String(v) },
  })
  const monthKey = computed({
    get: () => (MONTH.test(url.month.value || '') ? url.month.value : null),
    set: (v) => { url.month.value = MONTH.test(v || '') ? v : null },
  })

  const query = computed(() => {
    const q = new URLSearchParams()
    if (personId.value !== null) q.set('person', String(personId.value))
    if (monthKey.value !== null) q.set('month', monthKey.value)
    return q.toString()
  })

  // The month on screen, for the buttons: the payload's, so a failed read does not move them.
  const shownMonth = computed(() => (data.value.month && data.value.month.key) || null)
  const range = computed(() => (data.value.month && Array.isArray(data.value.month.range) ? data.value.month.range : null))
  const canPrev = computed(() => shownMonth.value !== null && range.value !== null && shownMonth.value > range.value[0])
  const canNext = computed(() => shownMonth.value !== null && range.value !== null && shownMonth.value < range.value[1])
  const prevMonth = computed(() => (canPrev.value ? shiftMonth(shownMonth.value, -1) : null))
  const nextMonth = computed(() => (canNext.value ? shiftMonth(shownMonth.value, 1) : null))

  // The query the latest read was made for, or the answer last adopted. A change that leaves it as it was asks nothing.
  let requested = null
  let seq = 0

  /** Makes the URL say what the answer on screen is for. Reading an answer back is not a new question. */
  function adopt() {
    const d = data.value
    personId.value = d.person ? d.person.id : null
    // The current month is the default, so it needs no key.
    monthKey.value = d.month && !d.month.current ? d.month.key : null
    requested = query.value
  }

  async function load() {
    const mine = ++seq
    const sent = query.value
    requested = sent
    loading.value = true
    try {
      const answer = await api.get(sent ? `${BASE}?${sent}` : BASE)
      // Superseded by a newer read or a write, or the question was changed meanwhile: not wanted any more.
      if (mine !== seq || query.value !== sent) return
      data.value = payloadOf(answer)
      failed.value = false
      adopt()
    } catch (e) {
      if (mine !== seq || query.value !== sent) return
      failed.value = true
      show(errorMessage(e))
    } finally {
      if (mine === seq) loading.value = false
    }
  }

  /** The same question again: a retry after a failure, or a refresh of figures that have moved on. */
  function reload() {
    return load()
  }

  function pick(id) {
    if (toId(id) === null) return
    onlyFlagged.value = false
    dialog.value = null
    personId.value = id
  }

  function goToMonth(key) {
    if (!MONTH.test(key || '')) return
    dialog.value = null
    // Whichever month the server calls current is the empty key.
    monthKey.value = range.value && key === range.value[1] ? null : key
  }

  function openEdit(scanId) {
    dialog.value = { mode: 'edit', scanId }
  }
  function openAdd(date) {
    dialog.value = { mode: 'add', date }
  }
  function closeDialog() {
    dialog.value = null
  }

  function refusal(e) {
    const status = e && e.status
    if (!EXPECTED.has(status)) show(errorMessage(e))
    // The entry (or the person) is gone: what is on screen is out of date, so read it again.
    if (status === 404) load()
    return { ok: false, status: status || 0, fields: e && e.fields && typeof e.fields === 'object' ? e.fields : {}, message: refusalMessage(e) }
  }

  /** One door for the three writes: the answer is the whole refreshed month, applied wholesale. */
  async function write(call) {
    let answer
    try {
      answer = await call()
    } catch (e) {
      return refusal(e)
    }
    if (!answer || !answer.month || !Array.isArray(answer.days)) return refusal(null) // a 2xx we cannot read: report it, patch nothing
    seq++
    loading.value = false
    failed.value = false
    data.value = payloadOf(answer)
    adopt()
    return { ok: true, entryId: answer.entryId ?? null }
  }

  /** `{checkIn, checkOut|null}`, full ISO datetimes. Adds for the person on screen. */
  function addEntry(body) {
    const person = data.value.person
    if (!person) return Promise.resolve({ ok: false, status: 0, fields: {}, message: t('common.error.generic') })
    return write(() => api.post(`${BASE}/${person.id}/entries`, body))
  }
  const editEntry = (scanId, body) => write(() => api.put(`${BASE}/entries/${scanId}`, body))
  const deleteEntry = (scanId) => write(() => api.delete(`${BASE}/entries/${scanId}`))

  adopt()
  watch(query, (next) => { if (next !== requested) load() })

  return {
    data, personId, onlyFlagged, dialog, loading, failed, canPrev, canNext, prevMonth, nextMonth,
    pick, goToMonth, reload, openEdit, openAdd, closeDialog, addEntry, editEntry, deleteEntry,
  }
}
