import { t, plural } from '../../lib/i18n.js'
import { normalize } from '../../lib/text.js'

/** The three things the API counts per language, in the order every line and every chip lists them. */
const KINDS = Object.freeze(['interface', 'items', 'sections'])

/**
 * The URL value of the Κείμενα tab (the copy key is `languages.tabs.strings`; this spelling is the spec's query
 * parameter). One constant, because the composable writes it into the URL and the page decides which tab body to
 * mount by comparing against it: two copies that drift leave a tab that cannot be left.
 */
export const TEXTS_TAB = 'texts'

/**
 * What a cell of the Κείμενα grid goes by, everywhere: the composable's `pending` and `cellSeq`, the page's
 * `stringErrors`, and the editor's lookup of both.
 *
 * One function and not three literals. Each of the three built this string for itself, and nothing compares the
 * formats — so a drift in any one of them would not throw and no test would name it: the inputs would simply stop
 * going pending and the refusals would stop rendering, which is the silent-failure shape this screen has paid for
 * more than once.
 */
export const cellKey = (stringId, languageId) => `${stringId}:${languageId}`

/**
 * Position, then id, so the list never reshuffles. Returns a copy.
 *
 * THE COLUMN ORDER OF THE Κείμενα TAB COMES FROM HERE, never from iterating a string's `translations` object. That
 * object is keyed by language id, and an integer-like key is re-sorted ascending by the JSON parser
 * (`JSON.parse('{"900":"a","1":"b"}')` yields `['1', '900']`), so its key order carries no information at all, and the
 * API's own ORDER BY cannot be observed through it. Ask the languages payload which columns there are and in what
 * order, then look each cell up by id.
 */
export function sortLanguages(languages) {
  return [...languages].sort((a, b) => a.position - b.position || a.id - b.id)
}

/**
 * Whether the texts are written in this language. By the two-letter `code`, not the `locale`: el_GR and el_CY are both
 * Greek, and the API treats both as the source (it has nothing to translate into them).
 */
export function isSourceLanguage(language, sourceCode) {
  return Boolean(sourceCode) && Boolean(language) && language.code === sourceCode
}

/** The columns of the Κείμενα tab: the active languages in the back office's order, without the source (it has no input). */
export function translationLanguages(languages, sourceCode) {
  return sortLanguages(languages).filter((l) => l.isActive && !isSourceLanguage(l, sourceCode))
}

/**
 * done / total over the three kinds. "Complete" is a count, never the rounded percentage: 996 of 1000 rounds to 100%
 * and still has four texts missing, so a rounded 100 must not read as finished. An incomplete language therefore tops
 * out at 99%, and one with nothing to translate is complete.
 *
 * A progress missing one of the kinds throws, on purpose: the API always sends all three, and a `0/0` fallback here would
 * paint a malformed row green and complete.
 */
function measure(progress) {
  const done = KINDS.reduce((n, kind) => n + progress[kind].done, 0)
  const total = KINDS.reduce((n, kind) => n + progress[kind].total, 0)
  const missing = Math.max(0, total - done)
  const complete = missing === 0
  const percent = complete ? 100 : Math.min(99, Math.round((done / total) * 100))
  return { done, total, missing, complete, percent }
}

/** The whole-number percentage the bar and its label show. */
export function progressPercent(progress) {
  return measure(progress).percent
}

/** "Ολοκληρωμένη · 12 κείμενα", or "8 από 12 κείμενα λείπουν · διεπαφή 4/8" naming the kinds that still have gaps. */
export function progressText(progress) {
  const { total, missing, complete } = measure(progress)
  if (complete) return plural('languages.progress.complete', total)
  const parts = KINDS.filter((kind) => progress[kind].done < progress[kind].total).map((kind) =>
    t(`languages.progress.parts.${kind}`, { done: progress[kind].done, total: progress[kind].total })
  )
  return t('languages.progress.withParts', { missing: plural('languages.progress.missing', missing, { total }), parts: parts.join(', ') })
}

/** 'good' when complete, 'warn' from 70% (as displayed), 'bad' below. */
export function progressTone(progress) {
  const { complete, percent } = measure(progress)
  if (complete) return 'good'
  return percent >= 70 ? 'warn' : 'bad'
}

/**
 * The default row is the one flagged, which is also where the API's `defaultCode` comes from; a code in capitals
 * stands in when the rows do not hold it. `defaultCode` is the full locale (it has to be: `pt_PT` and `pt_BR` share
 * a two-letter code and §1.7 makes the row the identity), so the stand-in takes the language part of it rather than
 * rendering `EL_GR` where a name belongs.
 */
function defaultName(summary, languages) {
  if (!summary.defaultCode) return ''
  const row = languages.find((l) => l.isDefault)
  return (row && row.englishName) || summary.defaultCode.split('_')[0].toUpperCase()
}

/** "3 γλώσσες · Greek είναι η προεπιλογή · 2 ενεργές". The default's name needs the rows; without a default the middle part goes. */
export function summaryText(summary, languages = []) {
  const { total = 0, active = 0 } = summary || {}
  const name = defaultName(summary || {}, languages)
  return t(name ? 'languages.summary.line' : 'languages.summary.lineNoDefault', {
    languages: plural('languages.summary.languages', total),
    active: plural('languages.summary.active', active),
    name,
  })
}

/**
 * The catalogue entries a search matches: the native name or the English name (accents and case folded, as every
 * section's search does), or the whole code or locale. A code is matched whole, never as a fragment: "el" is a
 * piece of "Nederlands", and typing it should find Greek, not Dutch.
 */
export function filterCatalog(catalog, q) {
  const needle = normalize(q)
  if (needle === '') return [...catalog]
  return catalog.filter(
    (c) => normalize(c.native).includes(needle) || normalize(c.english).includes(needle) || normalize(c.code) === needle || normalize(c.locale) === needle
  )
}

const chip = (language, text, tone) => ({ id: language.id, code: language.code, text, tone, title: `${language.englishName}: ${text}` })

/**
 * The "what gets translated" grid: one row per surface, one chip per active language. The first three read each
 * language's own progress; the receipt wording is not stored as translatable strings yet, so its chips say so rather
 * than showing a count that would be zero by construction.
 */
export function scopeRows(languages) {
  const active = sortLanguages(languages).filter((l) => l.isActive)
  const row = (key, chips) => ({ key, name: t(`languages.scope.rows.${key}.name`), who: t(`languages.scope.rows.${key}.who`), chips })
  return [
    ...KINDS.map((kind) =>
      row(
        kind,
        active.map((l) => {
          const { done, total } = l.progress[kind]
          return chip(l, `${done}/${total}`, done >= total ? 'good' : 'warn')
        })
      )
    ),
    row('receipt', active.map((l) => chip(l, t('languages.scope.notYet'), 'muted'))),
  ]
}
