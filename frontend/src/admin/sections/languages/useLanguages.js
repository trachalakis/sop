import { ref, computed, watch } from 'vue'
import { api } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { errorMessage, quietly } from '../../lib/errors.js'
import { moveInList } from '../../lib/list.js'
import { cellKey, scopeRows, sortLanguages, summaryText, TEXTS_TAB as TEXTS, translationLanguages } from './languages.js'

const BASE = '/admin/api'
/** The one value the strings endpoint's `only` filter takes; everything else is the whole store. */
const UNTRANSLATED = 'untranslated'
/** `LanguageInput::MAX_POSITION`: a position outside 0–999 is a 422. */
const MAX_POSITION = 999
/**
 * The fields `PUT /languages/{id}` accepts; a form sends only the ones it carries.
 *
 * `position` is among them, and nothing — here, in the API or in the database — makes a position unique. Every
 * position this section writes by itself is distinct (the server appends at `max + 1`, and moveLanguage()'s swap keeps
 * them distinct), so a free position input or a drag-and-drop that writes one row's position is the thing that can
 * manufacture the collisions swapPositions() can only partly undo. A caller wiring one owes the list a renumbering
 * pass, not a single write.
 */
const SAVE_FIELDS = ['isActive', 'name', 'position']
/** What `POST /languages` accepts: a catalogue `code`, or a free `locale` + `name`. */
const CREATE_FIELDS = ['code', 'locale', 'name']
/**
 * Refusals a control renders beside itself, so they must not also toast — and nothing else, because a refusal nobody
 * shows is a click that does nothing at all:
 *
 * - **404** is not one: the row or the string is gone, which no field can correct. It toasts, and the list it belongs
 *   to is re-read (see failed()).
 * - **403** is not one either, and its likeliest cause is `add_api_permissions_for_languages.php` not having been run
 *   for a non-webmaster role — a deploy mistake, which has to be visible on the first click rather than hidden beside
 *   a control. (`useStaff.js:12` still treats 403 as expected; recorded as a programme follow-up, not widened here.)
 * - **401** stays, because `lib/api.js` has already sent the browser to /login by the time it throws.
 */
const EXPECTED = new Set([401, 409, 422])

/** `RouteId`'s ceiling: the API refuses anything past int4, and a page is validated as an id (ListStrings). */
const MAX_PAGE = 2147483647

/**
 * A page is a positive integer within int4; anything else (absent, '', junk, 0, a negative, a fraction, 2^31) is the
 * first page. The bound is not decoration: without it a hand-edited `?page=1e21` would be sent as `page=1e+21`, be
 * refused, and be written back into the URL to be refused again on the next load.
 */
function toPage(value) {
  const n = Number(value)
  return value !== null && value !== undefined && value !== '' && Number.isInteger(n) && n > 0 && n <= MAX_PAGE ? n : 1
}

/** The filter the strings endpoint understands: `untranslated`, or everything. */
const toOnly = (value) => (value === UNTRANSLATED ? UNTRANSLATED : 'all')

/** -1 up, 1 down; BoReorder's own 'up'/'down' are taken too. 0 means "no direction", and writes nothing. */
function toDirection(value) {
  if (value === 'up' || value === -1) return -1
  if (value === 'down' || value === 1) return 1
  return 0
}

/** Only the keys the caller actually set: an empty `locale` beside a `code` would be a 422 the caller never asked for. */
function body(source, fields) {
  const out = {}
  for (const key of fields) if (source[key] !== undefined) out[key] = source[key]
  return out
}

/**
 * The two positions a swap writes: the upper row takes the lower value, the lower row the higher one.
 *
 * `languages.position` is not unique and `sortLanguages` tie-breaks on id, so two rows sharing a position cannot be
 * reordered by exchanging their positions — the exchange writes each the value it already had. A collision therefore
 * opens a gap instead, which is the only way two writes can express the new order at all.
 *
 * The limit, stated plainly: **three or more rows sharing one position cannot be reordered in two writes.** With ids
 * 1, 2, 3 all at position 5, moving 1 down (or 2 up) gives `[2, 3, 1]` where `[2, 1, 3]` was asked for, because the
 * gap at `lo + 1` carries the row past both of its neighbours, not one. Only renumbering the whole list can express
 * that, which is N writes and no endpoint takes them in one call. No sequence of ordinary actions on this screen
 * reaches such a state (see SAVE_FIELDS); the migration's `DEFAULT 0` and a hand-edited row can.
 */
function swapPositions(upper, lower) {
  const lo = Math.min(upper.position, lower.position)
  let hi = Math.max(upper.position, lower.position)
  if (lo !== hi) return [lo, hi]
  hi = Math.min(lo + 1, MAX_POSITION)
  // The pair sits on the ceiling: make room underneath instead of above it.
  return hi === lo ? [Math.max(0, hi - 1), hi] : [lo, hi]
}

/**
 * State and API calls for the Languages page.
 * props = { data: {languages, catalog, summary}, strings: {strings, total, page, pages}, sourceCode }.
 *
 * Two rules decide where every value comes from:
 *
 * - **Every language write answers the whole payload, and all three keys are replaced from it.** A create spends a
 *   catalogue entry, a delete gives one back, a default switch moves `summary.defaultCode`, and a deactivation moves
 *   `summary.active` — patching the list alone is exactly how the catalogue and the summary drift from the server.
 * - **`loadStrings()` is the only call that refetches a page of the store.** Paging and filtering are the server's
 *   decisions (it folds accents, counts the matches and pages them), so they cannot be patched locally; it carries a
 *   sequence token so a slow page cannot land over a newer one. The one exception to "the answer is the whole truth"
 *   is `setTranslation`, because `PUT /strings/{id}` answers `{string}` — one row, which is patched in by id.
 *
 * Both lists are also re-read where local state stops being true at all, which is not patching and not paging:
 * `loadStrings()` when the active languages change (the rows are keyed by the columns that were active when they were
 * fetched) and after a 404 on a string; `loadLanguages()` after a 404 on a language, and on the way back to the
 * Γλώσσες tab once a translation has moved a progress bar that only the payload knows.
 *
 * Every write resolves `{ok: true}` or `{ok: false, fields, message}` and never throws. A refusal a control can
 * render (422 fields, 409 message) does not toast; anything unexpected does.
 */
export function useLanguages(props) {
  const data = props.data || {}
  const first = props.strings || {}

  const languages = ref(sortLanguages(data.languages || []))
  const catalog = ref([...(data.catalog || [])])
  const summary = ref(data.summary || { total: 0, active: 0, defaultCode: null })
  // The two-letter code the labels are written in (LanguageApiSupport::SOURCE_CODE). The page action must send it:
  // without it the Κείμενα tab would render a column for the source language, whose every write is a 422.
  const sourceCode = props.sourceCode ?? null

  const strings = ref([...(first.strings || [])])
  const total = ref(first.total ?? 0)
  const pages = ref(first.pages ?? 1)
  /** The cells whose write is out, as "<stringId>:<languageId>"; the editor shows each as working. */
  const pending = ref([])
  /**
   * How many reads are out — BOTH reads, counted rather than flagged.
   *
   * Counted, because a superseded page of strings must not take the flag down while the page the owner is waiting
   * for is still out (each read clears only its own count). Both reads, because `loadLanguages()` is the progress
   * re-read, and the table whose bars it is refetching is the one that has to say so: a flag that only covered
   * `loadStrings()` would leave the Γλώσσες table announcing nothing at all.
   */
  const reads = ref(0)
  const loading = computed(() => reads.value > 0)

  const url = useUrlState(['tab', 'q', 'only', 'page'])
  const { show } = useToast()
  const inFlight = ref(0)
  const busy = computed(() => inFlight.value > 0)

  const tab = computed({
    get: () => (url.tab.value === TEXTS ? TEXTS : 'languages'),
    set: (v) => { url.tab.value = v === TEXTS ? TEXTS : null },
  })
  const page = computed({
    get: () => toPage(url.page.value),
    set: (v) => { const n = toPage(v); url.page.value = n === 1 ? null : String(n) },
  })
  // A new search or a new filter is a new result set, so the pager goes back to the first page. Both are written in
  // one tick with the value they narrow, which the watcher below collapses into a single fetch.
  const q = computed({
    get: () => url.q.value ?? '',
    set: (v) => {
      const next = v === null || v === undefined ? '' : String(v)
      if (next !== (url.q.value ?? '')) page.value = 1
      url.q.value = next === '' ? null : next
    },
  })
  const only = computed({
    get: () => toOnly(url.only.value),
    set: (v) => {
      const next = toOnly(v)
      if (next !== toOnly(url.only.value)) page.value = 1
      url.only.value = next === UNTRANSLATED ? UNTRANSLATED : null
    },
  })

  /** The columns of the Κείμενα tab, in the back office's own order — never the key order of a `translations` object. */
  const columns = computed(() => translationLanguages(languages.value, sourceCode))
  const summaryLine = computed(() => summaryText(summary.value, languages.value))
  const scope = computed(() => scopeRows(languages.value))

  /**
   * A write that was never sent: at the end of the list, for a row that is not there, for a form with no id, or
   * while another write is out. The shape is a refusal's, so a caller can read `message` without first asking
   * whether anything was attempted.
   */
  const declined = () => ({ ok: false, fields: {}, message: '' })

  async function run(fn) {
    inFlight.value++
    try { return await fn() } finally { inFlight.value-- }
  }

  /**
   * What a write that did not go through hands back. A status EXPECTED does not list has nowhere to be rendered, so it
   * toasts; `always` is for a read whose own caller is not a control at all. There is no second mechanism: a caller
   * does not get to decide that a 404 or a 403 is quiet, because the one place that decides is EXPECTED.
   */
  function refusal(e, always = false) {
    if (always || !EXPECTED.has(e && e.status)) show(errorMessage(e))
    return { ok: false, fields: e && e.fields && typeof e.fields === 'object' ? e.fields : {}, message: errorMessage(e) }
  }

  /**
   * A failed write, with the recovery a 404 needs. A 404 means the screen is describing something the server no longer
   * has, and clicking again would only say so again, so the list it belongs to is re-read: `GET` answers the whole
   * payload, so nothing is invented and nothing drifts. The refusal is still handed back (and has already toasted).
   */
  async function failed(e, reread) {
    const result = refusal(e)
    if (e && e.status === 404) await reread()
    return result
  }

  // The two sequence counters, declared before apply() because it bumps one of them. Each is bumped by every read
  // of its list and by everything that lands newer state over it, so a slow answer is dropped instead of reverting.
  let payloadSeq = 0
  let listSeq = 0
  /**
   * The language writes' own two counters: a token per write as it is SENT, and the token of the newest write whose
   * payload has actually LANDED.
   *
   * Nothing else here orders these four writes against each other. `payloadSeq` and `listSeq` order the two reads
   * and `cellSeq` orders one cell's translations; two language writes in flight were applied in the order their
   * answers happened to arrive. The default radio is a native radio group on purpose (arrow keys walk the column,
   * and every stop fires `change`), so two `/default` PUTs in flight is the ordinary keyboard path, not a race —
   * and the loser was the screen, which could name a default the server does not hold, with no symptom until a
   * reload. §1.8 is the whole point of this screen.
   *
   * **Landed, not merely sent, and the distinction is the whole correctness of it.** Dropping an answer because a
   * newer write had been *sent* throws away a payload the server accepted whenever that newer write is **refused**
   * — and a refusal moves nothing, so there is nothing to show in its place and no 404 to make `failed()` re-read.
   * On this install that is the ordinary path, not a race: the rows the radio is clicked on are exactly the rows
   * whose `missingDefaultNames` warning says the write will be a 409. An older answer is therefore dropped only
   * once a newer payload is actually on screen, which it can only be behind.
   *
   * **Coupling worth naming:** where two writes BOTH succeed, the screen ends on the newest-sent write's payload,
   * which is the server's state as long as the server took the writes in the order they were sent. It does,
   * near enough: `public/index.php` calls `session_start()` and never closes the session early, so PHP holds the
   * session file's lock for the whole request and the two writes cannot interleave. The lock guarantees
   * serialisation rather than the order it is acquired in, so two PUTs sent a moment apart could still be taken
   * the other way round — and then the screen is one write behind until a reload. Closing that would take a
   * re-read once nothing is in flight, which is a GET on every arrow-key walk down the column; it is a follow-up
   * rather than a silent assumption.
   */
  let writeSeq = 0
  let appliedWrite = 0
  /** A token for a write about to be sent. Taken immediately before the call, never before a write may be declined. */
  const nextWrite = () => ++writeSeq
  /** Whether this write's payload is the one on screen: `apply()` landed it, and nothing newer has landed since. */
  const onScreen = (token) => token === appliedWrite
  // A saved translation moved `progress.interface` and the summary, and only the payload knows the new numbers. The
  // bars are on the other tab, so the re-read waits for the owner to go and look at them (the tab watcher below).
  let progressStale = false

  /**
   * What `strings[].translations` is keyed by. `ListStrings::targetLanguageIds()` builds those keys from the languages
   * that were active when the page was fetched, so the moment this set changes every row on the Κείμενα tab is stale:
   * a newly activated language renders a column of blank inputs although it may already hold translations, and a blur
   * on one of those blanks would send `''` and delete a real one. The order is not part of it — the editor takes the
   * order from `columns`, and the cells keep their keys through a reorder.
   */
  const columnKey = () => columns.value.map((l) => l.id).sort((a, b) => a - b).join(',')

  /**
   * Swaps a write's answer in: the languages, the catalogue and the summary together, never one of the three.
   * Returns false for an answer that is not the payload, so the caller reports it rather than blanking the screen.
   * The rows are sorted here too, so `languages` is in display order whatever order they arrived in.
   *
   * `token` is the write's own generation (`nextWrite()`), and an answer older than the payload already on screen
   * is **dropped here** rather than applied: this is the one place a payload lands, so no caller can forget to
   * ask. A dropped answer is still a true answer — the write happened, and a newer one has since overwritten what
   * it did — so it returns true and the caller reports nothing. An answer that is merely *overtaken in flight* is
   * NOT dropped: until a newer payload has landed, this is the only account of the server anyone has. A read
   * passes no token: it has `payloadSeq` for the same job, and it must not claim a write's place here.
   */
  function apply(answer, token = null) {
    if (!answer || !Array.isArray(answer.languages) || !Array.isArray(answer.catalog) || !answer.summary) return false
    if (token !== null && token < appliedWrite) return true
    if (token !== null) appliedWrite = token
    // Whatever lands here is newer than any payload read still out, so those are invalidated: a re-read started on a
    // tab switch must not come back a moment later and undo the write the owner made while waiting for it.
    payloadSeq++
    const columnsBefore = columnKey()
    languages.value = sortLanguages(answer.languages)
    catalog.value = answer.catalog
    summary.value = answer.summary
    // Here rather than in the four writes: this is the one place a payload lands, so no later caller can forget it.
    if (columnKey() !== columnsBefore) quietly(loadStrings())
    return true
  }

  const byId = (id) => languages.value.find((l) => l.id === id) || null
  /** What the toasts call a language: the name the owner typed or picked, as the row shows it. */
  const nameOf = (row) => (row ? row.nativeName || row.englishName || row.code || '' : '')

  /* ---- the two reads ---- */

  /**
   * Re-reads the whole languages payload: the list, the catalogue and the summary, which is exactly what a write
   * answers. Silent either way — every caller has already said what prompted it (a toasted 404) or asked for nothing
   * to be said (the tab switch) — and a failure leaves the screen with what it had.
   */
  async function loadLanguages() {
    const seq = ++payloadSeq
    reads.value++
    try {
      const answer = await api.get(`${BASE}/languages`)
      if (seq !== payloadSeq) return
      apply(answer)
    } catch (e) {
      // The bars stay as they were; the next write or reload corrects them.
    } finally {
      reads.value--
    }
  }

  /* ---- the strings list ---- */

  /**
   * One page of the Κείμενα tab for the filters as they stand. Resolves when it has settled; never throws.
   *
   * A failure always toasts, even a 422: the only way to send an invalid `q`, `only` or `page` from here is a
   * hand-edited URL, and the tab has no field to put the message under. The rows on screen are kept.
   */
  async function loadStrings() {
    const seq = ++listSeq
    const query = new URLSearchParams()
    if (q.value !== '') query.set('q', q.value)
    if (only.value === UNTRANSLATED) query.set('only', UNTRANSLATED)
    if (page.value !== 1) query.set('page', String(page.value))
    const qs = query.toString()
    reads.value++
    try {
      const answer = await api.get(`${BASE}/strings${qs === '' ? '' : `?${qs}`}`)
      if (seq !== listSeq) return
      if (!answer || !Array.isArray(answer.strings)) {
        refusal(null, true)
        return
      }
      strings.value = answer.strings
      total.value = answer.total ?? answer.strings.length
      // `page` is echoed back as asked for, never clamped, so a page past the end stays what the owner asked for and
      // the tab can say that nothing matches.
      pages.value = answer.pages ?? 1
    } catch (e) {
      if (seq !== listSeq) return
      refusal(e, true)
    } finally {
      reads.value--
    }
  }

  // One fetch per change, however many of the three move together; the tab is not among them (a filter is the only
  // thing that changes which rows there are).
  watch([q, only, page], () => { quietly(loadStrings()) })

  /**
   * Re-reads the payload the progress bars and the summary are drawn from, if a translation has moved them. Called on
   * the way to the Γλώσσες tab and by setTranslation when its answer lands with that tab already on screen.
   */
  function refreshProgress() {
    if (!progressStale) return
    progressStale = false
    quietly(loadLanguages())
  }

  // Back to the Γλώσσες tab after typing: the progress bars and the summary are what that typing moved.
  watch(tab, (next) => { if (next === 'languages') refreshProgress() })

  // The page action renders the first page for the URL it was asked for, and ListStrings echoes WHICH page that was.
  // `q` and `only` are not echoed, so this is the one disagreement between the props and the URL that can be seen —
  // and left alone it is a pager pointing at a page nobody fetched, which nothing would ever correct.
  if (toPage(first.page) !== page.value) quietly(loadStrings())

  /* ---- languages ---- */

  /** Adds a catalogue language (`{code}`) or a free one (`{locale, name}`); a bare string is read as the code. */
  async function addLanguage(input) {
    const held = new Set(languages.value.map((l) => l.id))
    const sent = body(typeof input === 'string' ? { code: input } : input || {}, CREATE_FIELDS)
    const token = nextWrite()
    let answer
    try {
      answer = await run(() => api.post(`${BASE}/languages`, sent))
    } catch (e) {
      return failed(e, loadLanguages)
    }
    if (!apply(answer, token)) return refusal(null)
    // A newer payload has landed over this one: it owns the screen, and its own write said what it did. Reading
    // the list for the row this write added would name a row from a payload that is not on screen.
    if (!onScreen(token)) return { ok: true }
    // The answer is the whole list, so the row that was added is the one whose id is new. An answer that names no new
    // row (a list the client already had) leaves the toast nameless, so what was submitted stands in for it.
    const created = languages.value.find((l) => !held.has(l.id))
    show(t('languages.toast.added', { name: nameOf(created) || sent.name || sent.code || sent.locale || '' }))
    return { ok: true }
  }

  /** Saves `isActive`, `name` and/or `position` of one row. `form` carries the id and the fields that changed. */
  async function saveLanguage(form) {
    const row = form || {}
    if (row.id === null || row.id === undefined) return declined()
    const before = byId(row.id)
    const token = nextWrite()
    let answer
    try {
      answer = await run(() => api.put(`${BASE}/languages/${row.id}`, body(row, SAVE_FIELDS)))
    } catch (e) {
      return failed(e, loadLanguages)
    }
    if (!apply(answer, token)) return refusal(null)
    // A newer payload has landed over this one: its own toast is the one that names what the screen now shows.
    if (!onScreen(token)) return { ok: true }
    show(t('languages.toast.saved', { name: nameOf(byId(row.id) || before) }))
    return { ok: true }
  }

  /** Makes the row the default. Refused (409) for an inactive language, or one missing a mandatory menu name. */
  async function setDefault(id) {
    const before = byId(id)
    const token = nextWrite()
    let answer
    try {
      answer = await run(() => api.put(`${BASE}/languages/${id}/default`))
    } catch (e) {
      return failed(e, loadLanguages)
    }
    if (!apply(answer, token)) return refusal(null)
    // A newer radio click has already landed — which is one arrow key away — so this payload was dropped, and
    // naming this row would be the toast and the screen disagreeing about which language the bill prints in.
    if (!onScreen(token)) return { ok: true }
    show(t('languages.toast.defaultSet', { name: nameOf(byId(id) || before) }))
    return { ok: true }
  }

  /** Removes a row. Refused (409) for the default, or for a language that holds any translation. */
  async function removeLanguage(id) {
    // Read before the write: the answer no longer carries the row, so this is the only place its name is known.
    const victim = byId(id)
    const token = nextWrite()
    let answer
    try {
      answer = await run(() => api.delete(`${BASE}/languages/${id}`))
    } catch (e) {
      return failed(e, loadLanguages)
    }
    if (!apply(answer, token)) return refusal(null)
    // A newer payload has landed over this one: it owns the screen, and its own write said what it did.
    if (!onScreen(token)) return { ok: true }
    show(t('languages.toast.removed', { name: nameOf(victim) }))
    return { ok: true }
  }

  /**
   * Moves a row one place, as two writes: each of the pair is given its new position. There is no bulk reorder
   * endpoint here, and one write cannot do it — see swapPositions().
   *
   * Both answers are the whole payload, so the second one is the authority; if the first lands and the second is
   * refused, the list still shows what the server last said, and the refusal is handed back. Nothing is moved
   * optimistically, so there is nothing to roll back. The upper row is written first because in the colliding case
   * its write is the one that changes nothing, which leaves the smaller mess behind a failed second write.
   */
  async function moveLanguage(id, direction) {
    if (busy.value) return declined()
    const dir = toDirection(direction)
    const ordered = languages.value
    const index = ordered.findIndex((l) => l.id === id)
    if (dir === 0 || index === -1 || moveInList(ordered, index, dir) === ordered) return declined()
    const moved = ordered[index]
    const other = ordered[index + dir]
    const upper = dir < 0 ? moved : other
    const lower = dir < 0 ? other : moved
    const [lo, hi] = swapPositions(upper, lower)
    let answer
    let second
    try {
      const firstToken = nextWrite()
      apply(await run(() => api.put(`${BASE}/languages/${upper.id}`, { position: lo })), firstToken)
      second = nextWrite()
      answer = await run(() => api.put(`${BASE}/languages/${lower.id}`, { position: hi }))
    } catch (e) {
      return failed(e, loadLanguages)
    }
    // No toast either way, so there is nothing to suppress for a stale answer: apply() has already dropped it.
    if (!apply(answer, second)) return refusal(null)
    return { ok: true }
  }

  /* ---- translations ---- */

  // The latest write out for each cell, so an answer a later blur has overtaken cannot put the older text back.
  const cellSeq = new Map()

  /**
   * Saves one input of the Κείμενα tab. `''` clears the translation (the server deletes the row and answers `''`,
   * so a cleared cell reads empty and not undefined).
   *
   * Silent on success: autosave must not toast. The answer is `{string}` — one row, patched in by id, which is why
   * this is the one write that does not replace a list. A row the page no longer holds is not inserted: it is not on
   * screen, and the next load will bring it with everything else.
   */
  async function setTranslation(stringId, languageId, text) {
    const key = cellKey(stringId, languageId)
    const seq = (cellSeq.get(key) || 0) + 1
    cellSeq.set(key, seq)
    pending.value = [...pending.value, key]
    try {
      const answer = await run(() => api.put(`${BASE}/strings/${stringId}`, { languageId, translation: text }))
      if (!answer || !answer.string) return refusal(null)
      // A newer blur on this very cell has already answered; this text is the older one.
      if (cellSeq.get(key) !== seq) return { ok: true }
      strings.value = strings.value.map((s) => (s.id === answer.string.id ? answer.string : s))
      progressStale = true
      // The ordinary way out of a cell is to click the other tab, which is what blurs the input: the switch — and the
      // watcher with it — has already happened by the time this answer lands, so the bars in front of the owner would
      // stay stale until the next trip to Κείμενα and back. Refresh them here instead.
      if (tab.value === 'languages') refreshProgress()
      return { ok: true }
    } catch (e) {
      return failed(e, loadStrings)
    } finally {
      if (cellSeq.get(key) === seq) cellSeq.delete(key)
      // One occurrence, not every one: the same cell can have two writes out.
      const at = pending.value.indexOf(key)
      if (at !== -1) pending.value = pending.value.filter((_, i) => i !== at)
    }
  }

  return {
    tab, q, only, page,
    languages, catalog, summary, sourceCode, columns, summaryLine, scope,
    strings, total, pages, pending, loading, busy,
    addLanguage, saveLanguage, setDefault, removeLanguage, moveLanguage, setTranslation, loadStrings,
  }
}
