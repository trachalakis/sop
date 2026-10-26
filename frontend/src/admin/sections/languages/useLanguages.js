import { ref, computed, watch } from 'vue'
import { api } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { errorMessage, quietly } from '../../lib/errors.js'
import { moveInList } from '../../lib/list.js'
import { scopeRows, sortLanguages, summaryText, translationLanguages } from './languages.js'

const BASE = '/admin/api'
/** The URL value of the Κείμενα tab (the copy key is `languages.tabs.strings`; the query parameter is the spec's). */
const TEXTS = 'texts'
/** The one value the strings endpoint's `only` filter takes; everything else is the whole store. */
const UNTRANSLATED = 'untranslated'
/** `LanguageInput::MAX_POSITION`: a position outside 0–999 is a 422. */
const MAX_POSITION = 999
/** The fields `PUT /languages/{id}` accepts; a form sends only the ones it carries. */
const SAVE_FIELDS = ['isActive', 'name', 'position']
/** What `POST /languages` accepts: a catalogue `code`, or a free `locale` + `name`. */
const CREATE_FIELDS = ['code', 'locale', 'name']
/**
 * Refusals a control renders beside itself, so they must not also toast. A 404 is NOT one of them: it means the row
 * or the string is gone on the server, which no field can correct, and the control that asked has nothing to show.
 */
const EXPECTED = new Set([401, 403, 409, 422])

/** A page is a positive integer; anything else (absent, '', junk, 0) is the first page. */
function toPage(value) {
  const n = Number(value)
  return value !== null && value !== undefined && value !== '' && Number.isInteger(n) && n > 0 ? n : 1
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
 * - **`loadStrings()` is the only call that refetches.** Paging and filtering are the server's decisions (it folds
 *   accents, counts the matches and pages them), so they cannot be patched locally; it carries a sequence token so a
 *   slow page cannot land over a newer one. The one exception to "the answer is the whole truth" is
 *   `setTranslation`, because `PUT /strings/{id}` answers `{string}` — one row, which is patched in by id.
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
  const loading = ref(false)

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
   * What a write that did not go through hands back. `always` is for a failure with nowhere to be rendered, and an
   * unexpected status (a network failure, a 5xx, a 404) toasts, because no field of the form explains it.
   */
  function refusal(e, always = false) {
    if (always || !EXPECTED.has(e && e.status)) show(errorMessage(e))
    return { ok: false, fields: e && e.fields && typeof e.fields === 'object' ? e.fields : {}, message: errorMessage(e) }
  }

  /**
   * Swaps a write's answer in: the languages, the catalogue and the summary together, never one of the three.
   * Returns false for an answer that is not the payload, so the caller reports it rather than blanking the screen.
   * The rows are sorted here too, so `languages` is in display order whatever order they arrived in.
   */
  function apply(answer) {
    if (!answer || !Array.isArray(answer.languages) || !Array.isArray(answer.catalog) || !answer.summary) return false
    languages.value = sortLanguages(answer.languages)
    catalog.value = answer.catalog
    summary.value = answer.summary
    return true
  }

  const byId = (id) => languages.value.find((l) => l.id === id) || null
  /** What the toasts call a language: the name the owner typed or picked, as the row shows it. */
  const nameOf = (row) => (row ? row.nativeName || row.englishName || row.code || '' : '')

  /* ---- the strings list: the only refetch on the page ---- */

  // Bumped by every load, so an older page that answers late is dropped instead of landing over a newer one.
  let listSeq = 0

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
    loading.value = true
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
      if (seq === listSeq) loading.value = false
    }
  }

  // One fetch per change, however many of the three move together; the tab is not among them (switching tabs asks
  // the server nothing, and the page action rendered the first page).
  watch([q, only, page], () => { quietly(loadStrings()) })

  /* ---- languages ---- */

  /** Adds a catalogue language (`{code}`) or a free one (`{locale, name}`); a bare string is read as the code. */
  async function addLanguage(input) {
    const held = new Set(languages.value.map((l) => l.id))
    let answer
    try {
      answer = await run(() => api.post(`${BASE}/languages`, body(typeof input === 'string' ? { code: input } : input || {}, CREATE_FIELDS)))
    } catch (e) {
      return refusal(e)
    }
    if (!apply(answer)) return refusal(null)
    // The answer is the whole list, so the row that was added is the one whose id is new.
    show(t('languages.toast.added', { name: nameOf(languages.value.find((l) => !held.has(l.id))) }))
    return { ok: true }
  }

  /** Saves `isActive`, `name` and/or `position` of one row. `form` carries the id and the fields that changed. */
  async function saveLanguage(form) {
    const row = form || {}
    if (row.id === null || row.id === undefined) return declined()
    const before = byId(row.id)
    let answer
    try {
      answer = await run(() => api.put(`${BASE}/languages/${row.id}`, body(row, SAVE_FIELDS)))
    } catch (e) {
      return refusal(e, e && e.status === 404)
    }
    if (!apply(answer)) return refusal(null)
    show(t('languages.toast.saved', { name: nameOf(byId(row.id) || before) }))
    return { ok: true }
  }

  /** Makes the row the default. Refused (409) for an inactive language, or one missing a mandatory menu name. */
  async function setDefault(id) {
    const before = byId(id)
    let answer
    try {
      answer = await run(() => api.put(`${BASE}/languages/${id}/default`))
    } catch (e) {
      return refusal(e, e && e.status === 404)
    }
    if (!apply(answer)) return refusal(null)
    show(t('languages.toast.defaultSet', { name: nameOf(byId(id) || before) }))
    return { ok: true }
  }

  /** Removes a row. Refused (409) for the default, or for a language that holds any translation. */
  async function removeLanguage(id) {
    // Read before the write: the answer no longer carries the row, so this is the only place its name is known.
    const victim = byId(id)
    let answer
    try {
      answer = await run(() => api.delete(`${BASE}/languages/${id}`))
    } catch (e) {
      return refusal(e, e && e.status === 404)
    }
    if (!apply(answer)) return refusal(null)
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
    try {
      apply(await run(() => api.put(`${BASE}/languages/${upper.id}`, { position: lo })))
      answer = await run(() => api.put(`${BASE}/languages/${lower.id}`, { position: hi }))
    } catch (e) {
      return refusal(e, e && e.status === 404)
    }
    if (!apply(answer)) return refusal(null)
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
    const key = `${stringId}:${languageId}`
    const seq = (cellSeq.get(key) || 0) + 1
    cellSeq.set(key, seq)
    pending.value = [...pending.value, key]
    try {
      const answer = await run(() => api.put(`${BASE}/strings/${stringId}`, { languageId, translation: text }))
      if (!answer || !answer.string) return refusal(null)
      // A newer blur on this very cell has already answered; this text is the older one.
      if (cellSeq.get(key) !== seq) return { ok: true }
      strings.value = strings.value.map((s) => (s.id === answer.string.id ? answer.string : s))
      return { ok: true }
    } catch (e) {
      return refusal(e, e && e.status === 404)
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
