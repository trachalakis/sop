import { describe, it, expect } from 'vitest'
import el from '../../messages/el.js'
import {
  sortLanguages, isSourceLanguage, translationLanguages, progressPercent, progressText, progressTone, summaryText, filterCatalog, scopeRows,
  cellKey, TEXTS_TAB,
} from './languages.js'

// progress as the API sends it: [done, total] for each of the three kinds.
const progress = (interfaceKind, items, sections) => ({
  interface: { done: interfaceKind[0], total: interfaceKind[1] },
  items: { done: items[0], total: items[1] },
  sections: { done: sections[0], total: sections[1] },
})
const FULL = progress([10, 10], [20, 20], [5, 5])

const language = (over) => ({
  id: 1, code: 'xx', locale: 'xx_XX', nativeName: 'Native', englishName: 'English name', isActive: true, isDefault: false, position: 0,
  deletable: false, missingDefaultNames: 0, progress: FULL, ...over,
})

describe('sortLanguages', () => {
  it('orders by position, whatever the ids', () => {
    const sorted = sortLanguages([language({ id: 1, position: 2 }), language({ id: 2, position: 0 }), language({ id: 3, position: 1 })])
    expect(sorted.map((l) => l.id)).toEqual([2, 3, 1])
  })

  it('breaks a tie on position by id', () => {
    const sorted = sortLanguages([language({ id: 9, position: 1 }), language({ id: 4, position: 1 }), language({ id: 6, position: 1 })])
    expect(sorted.map((l) => l.id)).toEqual([4, 6, 9])
  })

  it('returns a copy and leaves its argument alone', () => {
    const input = [language({ id: 2, position: 1 }), language({ id: 1, position: 0 })]
    const sorted = sortLanguages(input)
    expect(input.map((l) => l.id)).toEqual([2, 1])
    expect(sorted).not.toBe(input)
  })

  it('is empty for an empty list', () => {
    expect(sortLanguages([])).toEqual([])
  })
})

describe('isSourceLanguage', () => {
  it('compares the two-letter code, so every Greek locale is the source', () => {
    expect(isSourceLanguage(language({ code: 'el', locale: 'el_GR' }), 'el')).toBe(true)
    expect(isSourceLanguage(language({ code: 'el', locale: 'el_CY' }), 'el')).toBe(true)
    expect(isSourceLanguage(language({ code: 'en', locale: 'en_EN' }), 'el')).toBe(false)
  })

  it('does not take a locale for a code', () => {
    expect(isSourceLanguage(language({ code: 'en', locale: 'el' }), 'el')).toBe(false)
  })

  it('is false when there is no source to compare against', () => {
    expect(isSourceLanguage(language({ code: undefined }), undefined)).toBe(false)
    expect(isSourceLanguage(language({ code: '' }), '')).toBe(false)
    expect(isSourceLanguage(null, 'el')).toBe(false)
  })
})

describe('translationLanguages', () => {
  const rows = [
    language({ id: 7, code: 'en', position: 3 }),
    language({ id: 55, code: 'el', locale: 'el_CY', position: 4 }),
    language({ id: 900, code: 'de', position: 0 }),
    language({ id: 40, code: 'fr', position: 2, isActive: false }),
    language({ id: 3, code: 'it', position: 5 }),
    language({ id: 1, code: 'el', locale: 'el_GR', position: 1 }),
  ]

  it('is the active languages without the source, in position order', () => {
    expect(translationLanguages(rows, 'el').map((l) => l.id)).toEqual([900, 7, 3])
  })

  it('is the order of the payload, not the order the browser gives the keys of a translations object', () => {
    // The premise: an integer-like key is re-sorted ascending on parse, so the keys say nothing about the columns.
    expect(Object.keys(JSON.parse('{"900":"a","3":"b","7":"c"}'))).toEqual(['3', '7', '900'])
    expect(translationLanguages(rows, 'el').map((l) => l.id)).not.toEqual([3, 7, 900])
  })

  it('is empty when only the source is active, and for no languages at all', () => {
    expect(translationLanguages([language({ id: 1, code: 'el' })], 'el')).toEqual([])
    expect(translationLanguages([], 'el')).toEqual([])
  })
})

describe('progress', () => {
  const none = progress([0, 10], [0, 20], [0, 5])
  const interfaceOnly = progress([4, 10], [20, 20], [5, 5])
  const itemsOnly = progress([10, 10], [15, 20], [5, 5])
  const sectionsOnly = progress([10, 10], [20, 20], [1, 5])

  it('a language at 0% is bad, names every kind, and says everything is missing', () => {
    expect(progressPercent(none)).toBe(0)
    expect(progressTone(none)).toBe('bad')
    expect(progressText(none)).toBe('35 από 35 κείμενα λείπουν · διεπαφή 0/10, προϊόντα 0/20, κατηγορίες 0/5')
  })

  it('a language at 100% is good, and the text counts the texts', () => {
    expect(progressPercent(FULL)).toBe(100)
    expect(progressTone(FULL)).toBe('good')
    expect(progressText(FULL)).toBe('Ολοκληρωμένη · 35 κείμενα')
  })

  it('names only the kind that has gaps, one test per kind', () => {
    expect(progressText(interfaceOnly)).toBe('6 από 35 κείμενα λείπουν · διεπαφή 4/10')
    expect(progressText(itemsOnly)).toBe('5 από 35 κείμενα λείπουν · προϊόντα 15/20')
    expect(progressText(sectionsOnly)).toBe('4 από 35 κείμενα λείπουν · κατηγορίες 1/5')
  })

  it('lists the kinds in one fixed order when several have gaps', () => {
    expect(progressText(progress([1, 2], [3, 4], [5, 6]))).toBe('3 από 12 κείμενα λείπουν · διεπαφή 1/2, προϊόντα 3/4, κατηγορίες 5/6')
  })

  it('weighs every text the same: the percentage is over the sum, not an average of the kinds', () => {
    expect(progressPercent(progress([10, 10], [0, 90], [0, 0]))).toBe(10)
  })

  it('reads one text in the singular', () => {
    expect(progressText(progress([39, 40], [0, 0], [0, 0]))).toBe('1 από 40 κείμενα λείπει · διεπαφή 39/40')
    expect(progressText(progress([1, 1], [0, 0], [0, 0]))).toBe('Ολοκληρωμένη · 1 κείμενο')
  })

  it('a language with nothing to translate is complete, not a division by zero', () => {
    const empty = progress([0, 0], [0, 0], [0, 0])
    expect(progressPercent(empty)).toBe(100)
    expect(progressTone(empty)).toBe('good')
    expect(progressText(empty)).toBe('Ολοκληρωμένη · 0 κείμενα')
  })

  it('never calls a language complete because the percentage rounded up to 100', () => {
    const almost = progress([996, 1000], [0, 0], [0, 0])
    expect(progressPercent(almost)).toBe(99)
    expect(progressTone(almost)).toBe('warn')
    expect(progressText(almost)).toBe('4 από 1000 κείμενα λείπουν · διεπαφή 996/1000')
  })

  it('tones: 70% and above warns, below is bad', () => {
    expect(progressTone(progress([70, 100], [0, 0], [0, 0]))).toBe('warn')
    expect(progressTone(progress([69, 100], [0, 0], [0, 0]))).toBe('bad')
    expect(progressTone(progress([99, 100], [0, 0], [0, 0]))).toBe('warn')
  })

  it('tones follow the percentage as displayed: 69.5% shows 70 and warns', () => {
    const shown = progress([695, 1000], [0, 0], [0, 0])
    expect(progressPercent(shown)).toBe(70)
    expect(progressTone(shown)).toBe('warn')
    const below = progress([694, 1000], [0, 0], [0, 0])
    expect(progressPercent(below)).toBe(69)
    expect(progressTone(below)).toBe('bad')
  })
})

describe('a progress missing one of its kinds', () => {
  it('throws instead of reading as complete: the API always sends all three, and a 0/0 fallback would hide a bad row', () => {
    const broken = { interface: { done: 1, total: 2 }, items: { done: 1, total: 2 } }
    expect(() => progressPercent(broken)).toThrow()
    expect(() => progressText(broken)).toThrow()
    expect(() => progressTone(broken)).toThrow()
    expect(() => scopeRows([language({ progress: broken })])).toThrow()
  })
})

describe('summaryText', () => {
  const rows = [
    language({ id: 1, code: 'el', locale: 'el_GR', englishName: 'Greek', isDefault: true }),
    language({ id: 2, code: 'en', locale: 'en_EN', englishName: 'English' }),
    language({ id: 3, code: 'de', locale: 'de_DE', englishName: 'German', isActive: false }),
  ]

  it('counts the languages and the active ones and names the default', () => {
    expect(summaryText({ total: 3, active: 2, defaultCode: 'el' }, rows)).toBe('3 γλώσσες · Greek είναι η προεπιλογή · 2 ενεργές')
  })

  it('finds the default among rows that share a code by the flag, not by the first match', () => {
    const twoGreek = [
      language({ id: 1, code: 'el', locale: 'el_CY', englishName: 'Greek (Cyprus)' }),
      language({ id: 2, code: 'el', locale: 'el_GR', englishName: 'Greek', isDefault: true }),
    ]
    expect(summaryText({ total: 2, active: 2, defaultCode: 'el' }, twoGreek)).toBe('2 γλώσσες · Greek είναι η προεπιλογή · 2 ενεργές')
  })

  it('reads one language in the singular', () => {
    expect(summaryText({ total: 1, active: 1, defaultCode: 'el' }, rows)).toBe('1 γλώσσα · Greek είναι η προεπιλογή · 1 ενεργή')
  })

  it('falls back to the code in capitals when the rows do not hold the default', () => {
    const noneFlagged = rows.map((l) => ({ ...l, isDefault: false }))
    // The API sends the full locale, so the stand-in has to take its language part: `PT`, never `PT_BR`.
    expect(summaryText({ total: 2, active: 2, defaultCode: 'pt_BR' }, noneFlagged)).toBe('2 γλώσσες · PT είναι η προεπιλογή · 2 ενεργές')
    expect(summaryText({ total: 2, active: 2, defaultCode: 'el' }, noneFlagged)).toBe('2 γλώσσες · EL είναι η προεπιλογή · 2 ενεργές')
    expect(summaryText({ total: 2, active: 2, defaultCode: 'pt' })).toBe('2 γλώσσες · PT είναι η προεπιλογή · 2 ενεργές')
  })

  it('does not print an empty name when the default row has no English name', () => {
    const blank = [language({ id: 1, code: 'el', englishName: '', isDefault: true })]
    expect(summaryText({ total: 1, active: 1, defaultCode: 'el' }, blank)).toBe('1 γλώσσα · EL είναι η προεπιλογή · 1 ενεργή')
  })

  it('leaves the default out when there is none, and reads zero', () => {
    expect(summaryText({ total: 0, active: 0, defaultCode: null }, [])).toBe('0 γλώσσες · 0 ενεργές')
    expect(summaryText({ total: 3, active: 3, defaultCode: null }, rows)).toBe('3 γλώσσες · 3 ενεργές')
  })
})

describe('filterCatalog', () => {
  // Entries as the API sends them: native/english, not nativeName/englishName. Codes that appear in no name, so each
  // way of matching can be told apart.
  const catalog = [
    { code: 'xa', locale: 'xa_XA', native: 'Αλφα', english: 'Alpha' },
    { code: 'xb', locale: 'xb_XB', native: 'Čeština', english: 'Bravo' },
    { code: 'zq', locale: 'zq_ZQ', native: 'Foo', english: 'Charlie' },
    { code: 'zr', locale: 'zr_ZR', native: 'Bar', english: 'Charlie Two' },
  ]

  it('returns the whole catalogue for an empty or blank search', () => {
    expect(filterCatalog(catalog, '')).toEqual(catalog)
    expect(filterCatalog(catalog, '   ')).toEqual(catalog)
    expect(filterCatalog(catalog, undefined)).toEqual(catalog)
  })

  it('hands back a copy even when it filters nothing, so sorting the result cannot reorder the payload', () => {
    const result = filterCatalog(catalog, '')
    expect(result).not.toBe(catalog)
    result.reverse()
    expect(catalog.map((c) => c.code)).toEqual(['xa', 'xb', 'zq', 'zr'])
  })

  it('matches the native name, folding accents and case', () => {
    expect(filterCatalog(catalog, 'αλφα').map((c) => c.code)).toEqual(['xa'])
    expect(filterCatalog(catalog, 'ΑΛΦΑ').map((c) => c.code)).toEqual(['xa'])
    expect(filterCatalog(catalog, 'cestina').map((c) => c.code)).toEqual(['xb'])
  })

  it('matches the English name, and a fragment of it', () => {
    expect(filterCatalog(catalog, 'bravo').map((c) => c.code)).toEqual(['xb'])
    expect(filterCatalog(catalog, 'charl').map((c) => c.code)).toEqual(['zq', 'zr'])
  })

  it('matches the code, in any case', () => {
    expect(filterCatalog(catalog, 'zq').map((c) => c.code)).toEqual(['zq'])
    expect(filterCatalog(catalog, 'ZQ').map((c) => c.code)).toEqual(['zq'])
  })

  it('matches the whole locale too', () => {
    expect(filterCatalog(catalog, 'zr_ZR').map((c) => c.code)).toEqual(['zr'])
  })

  it('does not list a language for a fragment of its code', () => {
    expect(filterCatalog(catalog, 'z')).toEqual([])
    expect(filterCatalog(catalog, 'zr_Z')).toEqual([])
  })

  it('is empty when nothing matches, and for an empty catalogue', () => {
    expect(filterCatalog(catalog, 'nothing like this')).toEqual([])
    expect(filterCatalog([], 'alpha')).toEqual([])
    expect(filterCatalog([], '')).toEqual([])
  })
})

describe('scopeRows', () => {
  const rows = [
    // Position order is el, en, de; id order is de, en, el, so sorting by either one is told apart from the other.
    language({ id: 40, code: 'fr', englishName: 'French', position: 4, isActive: false, progress: progress([0, 8], [0, 9], [0, 4]) }),
    language({ id: 10, code: 'de', englishName: 'German', position: 3, progress: FULL }),
    language({ id: 20, code: 'en', englishName: 'English', position: 2, progress: progress([3, 8], [5, 9], [2, 4]) }),
    language({ id: 30, code: 'el', locale: 'el_GR', englishName: 'Greek', position: 1, isDefault: true, progress: progress([8, 8], [9, 9], [0, 4]) }),
  ]
  const grid = scopeRows(rows)
  const chipsOf = (key) => grid.find((r) => r.key === key).chips

  it('has the four surfaces in the design order', () => {
    expect(grid.map((r) => r.key)).toEqual(['interface', 'items', 'sections', 'receipt'])
    expect(grid.map((r) => r.name)).toEqual([
      'Διεπαφή εφαρμογής', 'Ονόματα προϊόντων μενού', 'Κατηγορίες', 'Κείμενα λογαριασμών, αποδείξεων και μηνυμάτων κρατήσεων',
    ])
  })

  it('says who translates each surface, and that the receipt wording is fixed for now', () => {
    expect(grid.map((r) => r.who)).toEqual([
      'Κουμπιά, οθόνες, μηνύματα · τα μεταφράζετε στα Κείμενα',
      'Τα μεταφράζετε στα Μενού · εμφανίζονται στους πελάτες στους λογαριασμούς και στο QR μενού',
      'Τα μεταφράζετε στα Μενού',
      'Σταθερά κείμενα · δεν είναι ακόμη μεταφράσιμα',
    ])
  })

  it('has one chip per active language, in the back office order and without the inactive one', () => {
    for (const row of grid) expect(row.chips.map((c) => c.code)).toEqual(['el', 'en', 'de'])
    expect(chipsOf('items').map((c) => c.id)).toEqual([30, 20, 10])
  })

  it('reads each language its own count for each kind', () => {
    expect(chipsOf('interface').map((c) => c.text)).toEqual(['8/8', '3/8', '10/10'])
    expect(chipsOf('items').map((c) => c.text)).toEqual(['9/9', '5/9', '20/20'])
    expect(chipsOf('sections').map((c) => c.text)).toEqual(['0/4', '2/4', '5/5'])
  })

  it('tones a chip good when that kind is complete and warn when it is not', () => {
    expect(chipsOf('interface').map((c) => c.tone)).toEqual(['good', 'warn', 'good'])
    expect(chipsOf('sections').map((c) => c.tone)).toEqual(['warn', 'warn', 'good'])
  })

  it('titles a chip with the English name and the count', () => {
    expect(chipsOf('items')[1].title).toBe('English: 5/9')
  })

  it('marks receipt wording as not yet translatable for every language, whatever its progress', () => {
    expect(chipsOf('receipt').map((c) => c.text)).toEqual(['δεν μεταφράζεται ακόμη', 'δεν μεταφράζεται ακόμη', 'δεν μεταφράζεται ακόμη'])
    expect(chipsOf('receipt').map((c) => c.tone)).toEqual(['muted', 'muted', 'muted'])
  })

  it('keeps two rows that share a code apart by id', () => {
    const two = scopeRows([language({ id: 1, code: 'el', locale: 'el_GR' }), language({ id: 2, code: 'el', locale: 'el_CY', position: 1 })])
    expect(two[0].chips.map((c) => c.id)).toEqual([1, 2])
  })

  it('has the rows and no chips for no languages', () => {
    const empty = scopeRows([])
    expect(empty.map((r) => r.key)).toEqual(['interface', 'items', 'sections', 'receipt'])
    expect(empty.every((r) => r.chips.length === 0)).toBe(true)
  })
})

describe('the copy the later tasks call', () => {
  it('has the four toasts, each with the placeholder its caller fills, and none for a saved translation (it saves silently)', () => {
    expect(Object.keys(el.languages.toast).sort()).toEqual(['added', 'defaultSet', 'removed', 'saved'])
    for (const key of ['added', 'saved', 'removed', 'defaultSet']) expect(el.languages.toast[key]).toContain('{name}')
  })

  it('says beside the default radio that changing the default translates nothing', () => {
    expect(el.languages.list.defaultNote).toContain('δεν μεταφράζει τίποτα')
  })

  it('has both forms of every plural the helpers and components use', () => {
    const plurals = [
      el.languages.summary.languages, el.languages.summary.active, el.languages.progress.complete, el.languages.progress.missing,
      el.languages.list.missingNames, el.languages.strings.count,
    ]
    for (const forms of plurals) {
      expect(typeof forms.one).toBe('string')
      expect(typeof forms.other).toBe('string')
    }
  })
})

/**
 * The two values the composable, the page and the editor all have to spell the same way. They are here so that the
 * format is named ONCE: the literals in `useLanguages.test.js` (`pending` reads `'1:3'`) and in
 * `StringEditor.test.js` (`pending: ['41:12']`, `errors: { '41:12': … }`) are each a consumer's own copy of it, and
 * a change to this helper that did not match them would red those two files rather than silently stopping every
 * pending mark and every refusal from rendering.
 */
describe('the values the three files share', () => {
  it('keys a cell by string id, a colon and language id', () => {
    expect(cellKey(1, 3)).toBe('1:3')
    expect(cellKey(41, 12)).toBe('41:12')
    // Two different cells never collide, which a separator-less key would: 1:23 and 12:3.
    expect(cellKey(1, 23)).not.toBe(cellKey(12, 3))
  })

  it('names the Κείμενα tab as the spec\'s query parameter spells it', () => {
    expect(TEXTS_TAB).toBe('texts')
  })
})
