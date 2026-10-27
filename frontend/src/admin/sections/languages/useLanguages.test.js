import { describe, it, expect, vi, beforeEach } from 'vitest'
import { nextTick } from 'vue'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import { useLanguages } from './useLanguages.js'

/* ---- fixtures: the shapes the shipped PHP actually serves (LanguageRowSerializer, ListStrings) ---- */

const FULL = { interface: { done: 10, total: 10 }, items: { done: 20, total: 20 }, sections: { done: 5, total: 5 } }
const HALF = { interface: { done: 5, total: 10 }, items: { done: 10, total: 20 }, sections: { done: 0, total: 5 } }

const lang = (over = {}) => ({
  id: 1, code: 'el', locale: 'el_GR', nativeName: 'Ελληνικά', englishName: 'Greek', isActive: true, isDefault: false,
  position: 0, deletable: true, missingDefaultNames: 0, progress: FULL, ...over,
})
const greek = (over = {}) => lang({ isDefault: true, deletable: false, ...over })
const english = (over = {}) => lang({
  id: 2, code: 'en', locale: 'en_EN', nativeName: 'English', englishName: 'English', position: 1,
  progress: HALF, missingDefaultNames: 30, deletable: false, ...over,
})
const german = (over = {}) => lang({
  id: 3, code: 'de', locale: 'de_DE', nativeName: 'Deutsch', englishName: 'German', position: 2, progress: HALF, ...over,
})

const CAT = {
  de: { code: 'de', locale: 'de_DE', native: 'Deutsch', english: 'German' },
  fr: { code: 'fr', locale: 'fr_FR', native: 'Français', english: 'French' },
  it: { code: 'it', locale: 'it_IT', native: 'Italiano', english: 'Italian' },
}

/** The whole languages payload, exactly as every read AND every write answers it. */
function payload(over = {}) {
  const languages = over.languages || [greek(), english(), german()]
  return {
    languages,
    catalog: over.catalog || [CAT.fr, CAT.it],
    summary: over.summary || {
      total: languages.length,
      active: languages.filter((l) => l.isActive).length,
      defaultCode: (languages.find((l) => l.isDefault) || {}).code || null,
    },
  }
}

const str = (id, label, translations, isActive = true) => ({ id, label, isActive, translations })

function stringsPayload(over = {}) {
  return {
    strings: [str(1, 'Τραπέζι', { 2: 'Table', 3: '' }), str(2, 'Σύνολο', { 2: 'Total', 3: 'Summe' })],
    total: 2,
    page: 1,
    pages: 1,
    ...over,
  }
}

const props = (over = {}) => ({ data: payload(), strings: stringsPayload(), sourceCode: 'el', ...over })

const params = () => Object.fromEntries(new URLSearchParams(window.location.search))
const toast = () => useToast().message.value
const ids = (m) => m.languages.value.map((l) => l.id)
const row = (m, id) => m.strings.value.find((s) => s.id === id)
const fail = (status, code, message = 'Δεν γίνεται', fields = {}) => new ApiError(status, code, message, fields)
const deferred = () => {
  let resolve, reject
  const promise = new Promise((res, rej) => { resolve = res; reject = rej })
  return { promise, resolve, reject }
}
const flush = async () => { for (let i = 0; i < 5; i++) await Promise.resolve(); await nextTick() }
/** The query of the last GET, as a plain object. */
const lastQuery = () => {
  const url = api.get.mock.calls[api.get.mock.calls.length - 1][0]
  return Object.fromEntries(new URL(url, 'http://test').searchParams)
}
const lastPath = () => new URL(api.get.mock.calls[api.get.mock.calls.length - 1][0], 'http://test').pathname

/**
 * A stand-in for the languages API over `PUT /{id}` with a position: it keeps the rows, applies the write and
 * answers the whole payload the way the real endpoint does. The reorder tests need a server that reacts, not a
 * canned answer — a canned one would report an order the implementation never earned.
 */
function positionServer(rows) {
  let current = rows.map((r) => ({ ...r }))
  api.put.mockImplementation(async (url, body) => {
    const match = /\/languages\/(\d+)$/.exec(url)
    if (!match || !body || typeof body.position !== 'number') throw new Error(`unexpected PUT ${url} ${JSON.stringify(body)}`)
    const id = Number(match[1])
    current = current.map((r) => (r.id === id ? { ...r, position: body.position } : r))
    // In insertion order, never sorted: the row order on screen is the client's own doing.
    return payload({ languages: current.map((r) => ({ ...r })) })
  })
  return () => current
}

describe('useLanguages', () => {
  beforeEach(() => {
    // reset, not clear: a `*Once` queue a test did not consume would otherwise answer the next test's first call.
    vi.resetAllMocks()
    window.history.replaceState(null, '', '/admin/languages')
    useToast().message.value = ''
    // Any load answers something readable for the endpoint it asked, unless a test says otherwise.
    api.get.mockImplementation(async (url) => (url.startsWith('/admin/api/languages') ? payload() : stringsPayload()))
  })

  /* ---- url state ---- */

  describe('url state', () => {
    it('carries tab, q, only and page, and drops each one at its default', async () => {
      const m = useLanguages(props())
      expect(m.tab.value).toBe('languages')
      expect(m.q.value).toBe('')
      expect(m.only.value).toBe('all')
      expect(m.page.value).toBe(1)
      await nextTick()
      expect(params()).toEqual({})

      m.tab.value = 'texts'
      m.q.value = 'σαλ'
      m.only.value = 'untranslated'
      m.page.value = 3
      await nextTick()
      expect(params()).toEqual({ tab: 'texts', q: 'σαλ', only: 'untranslated', page: '3' })

      m.tab.value = 'languages'
      m.q.value = ''
      m.only.value = 'all'
      await nextTick()
      expect(params()).toEqual({})
    })

    it('reads the initial state from the url, and falls back for a value it does not know', () => {
      window.history.replaceState(null, '', '/admin/languages?tab=texts&q=table&only=untranslated&page=4')
      const m = useLanguages(props())
      expect([m.tab.value, m.q.value, m.only.value, m.page.value]).toEqual(['texts', 'table', 'untranslated', 4])

      window.history.replaceState(null, '', '/admin/languages?tab=nonsense&only=nonsense&page=0')
      const other = useLanguages(props())
      expect([other.tab.value, other.only.value, other.page.value]).toEqual(['languages', 'all', 1])

      // A page is a positive integer or nothing: 0, a negative, a fraction and a word are all the first page,
      // because `RouteId::from()` refuses each of them with a 422 and the pager must not ask for one.
      for (const junk of ['0', '-3', '2.5', 'abc', '', '2147483648', '1e21']) {
        window.history.replaceState(null, '', `/admin/languages?page=${junk}`)
        expect(useLanguages(props()).page.value).toBe(1)
      }
    })

    it('goes back to page 1 when the search or the filter changes, and refetches once for the pair', async () => {
      window.history.replaceState(null, '', '/admin/languages?tab=texts&page=3')
      const m = useLanguages(props({ strings: stringsPayload({ page: 3 }) }))
      expect(m.page.value).toBe(3)

      m.q.value = 'tab'
      await flush()
      expect(api.get).toHaveBeenCalledTimes(1)
      expect(m.page.value).toBe(1)
      expect(lastQuery()).toEqual({ q: 'tab' })
      expect(params()).toEqual({ tab: 'texts', q: 'tab' })

      m.only.value = 'untranslated'
      m.page.value = 2
      await flush()
      expect(api.get).toHaveBeenCalledTimes(2)
      expect(lastQuery()).toEqual({ q: 'tab', only: 'untranslated', page: '2' })

      m.only.value = 'all'
      await flush()
      expect(api.get).toHaveBeenCalledTimes(3)
      expect(m.page.value).toBe(1)
      expect(lastQuery()).toEqual({ q: 'tab' })
    })

    it('does not refetch when the tab changes or a filter is set to what it already holds', async () => {
      const m = useLanguages(props())
      m.tab.value = 'texts'
      m.q.value = ''
      m.only.value = 'all'
      m.page.value = 1
      await flush()
      expect(api.get).not.toHaveBeenCalled()
    })
  })

  /* ---- what the screen reads ---- */

  describe('derived state', () => {
    it('keeps the languages in position-then-id order, whatever order the payload arrives in', () => {
      const m = useLanguages(props({ data: payload({ languages: [german({ position: 5 }), english({ position: 5 }), greek()] }) }))
      expect(ids(m)).toEqual([1, 2, 3])
    })

    it('names the columns of the Κείμενα tab: the active languages in order, without the source', () => {
      const m = useLanguages(props({
        data: payload({ languages: [greek(), english({ position: 2 }), german({ position: 1, isActive: false }), lang({ id: 4, code: 'fr', locale: 'fr_FR', nativeName: 'Français', position: 3 })] }),
      }))
      expect(m.columns.value.map((l) => l.id)).toEqual([2, 4])
      expect(m.sourceCode).toBe('el')
    })

    it('builds the header line and the scope grid from the payload', () => {
      const m = useLanguages(props())
      expect(m.summaryLine.value).toBe('3 γλώσσες · Greek είναι η προεπιλογή · 3 ενεργές')
      expect(m.scope.value.map((r) => r.key)).toEqual(['interface', 'items', 'sections', 'receipt'])
      expect(m.scope.value[0].chips.map((c) => c.text)).toEqual(['10/10', '5/10', '5/10'])
    })

    it('starts from the strings the page action rendered, and asks for nothing', async () => {
      const m = useLanguages(props({ strings: stringsPayload({ total: 120, pages: 3 }) }))
      expect(m.strings.value.map((s) => s.id)).toEqual([1, 2])
      expect([m.total.value, m.page.value, m.pages.value]).toEqual([120, 1, 3])
      expect(m.pending.value).toEqual([])
      expect(m.busy.value).toBe(false)
      await flush()
      expect(api.get).not.toHaveBeenCalled()
    })

    it('asks for nothing when the props and the url agree on a page above the first', async () => {
      // The comparison is against the page the URL asks for, not against 1: a page action that honoured `?page=3`
      // has already rendered the right rows, and refetching them would be a wasted round trip on every load.
      window.history.replaceState(null, '', '/admin/languages?tab=texts&page=3')
      const m = useLanguages(props({ strings: stringsPayload({ total: 120, page: 3, pages: 3 }) }))
      await flush()

      expect(m.page.value).toBe(3)
      expect(api.get).not.toHaveBeenCalled()
    })

    it('fetches once when the rendered page is not the page the url asks for', async () => {
      // `ListStrings::payload()` echoes the page it answered, so this one disagreement between the props and the URL
      // IS detectable — and a pager pointing at a page nobody fetched is a lie that never corrects itself.
      api.get.mockResolvedValue(stringsPayload({ strings: [str(7, 'Πρώτη', { 2: 'First', 3: '' })], total: 120, page: 1, pages: 3 }))
      const m = useLanguages(props({ strings: stringsPayload({ total: 120, page: 2, pages: 3 }) }))
      await flush()

      expect(api.get).toHaveBeenCalledTimes(1)
      expect(api.get).toHaveBeenCalledWith('/admin/api/strings')
      expect(m.strings.value.map((s) => s.id)).toEqual([7])
    })

    it('fetches once when the url asks for a page the page action did not render', async () => {
      window.history.replaceState(null, '', '/admin/languages?tab=texts&page=3')
      const m = useLanguages(props())
      await flush()

      expect(api.get).toHaveBeenCalledTimes(1)
      expect(lastQuery()).toEqual({ page: '3' })
      expect(m.page.value).toBe(3)
    })
  })

  /* ---- adding ---- */

  describe('addLanguage', () => {
    it('sends only the catalogue code and takes languages, catalog and summary from the answer', async () => {
      const m = useLanguages(props({ data: payload({ languages: [greek(), english()], catalog: [CAT.de, CAT.fr, CAT.it] }) }))
      // The answer also renames a row the client already had: the whole payload replaces what is held, so the
      // rename must land too — appending the new row and patching the catalogue would miss it.
      api.post.mockResolvedValue(payload({
        languages: [greek(), english({ nativeName: 'English (UK)' }), german()],
        catalog: [CAT.fr, CAT.it],
      }))

      const result = await m.addLanguage({ code: 'de' })

      expect(api.post).toHaveBeenCalledWith('/admin/api/languages', { code: 'de' })
      expect(result).toEqual({ ok: true })
      expect(ids(m)).toEqual([1, 2, 3])
      expect(m.languages.value[1].nativeName).toBe('English (UK)')
      expect(m.catalog.value.map((c) => c.code)).toEqual(['fr', 'it'])
      expect(m.summary.value).toEqual({ total: 3, active: 3, defaultCode: 'el' })
      expect(toast()).toBe('Προστέθηκε · Deutsch')
    })

    it('sends a free locale and name, and nothing else', async () => {
      const m = useLanguages(props())
      api.post.mockResolvedValue(payload({
        languages: [greek(), english(), german(), lang({ id: 7, code: 'pt', locale: 'pt_BR', nativeName: 'Português', englishName: 'Português', position: 3 })],
      }))

      await m.addLanguage({ locale: 'pt_BR', name: 'Português' })

      expect(api.post).toHaveBeenCalledWith('/admin/api/languages', { locale: 'pt_BR', name: 'Português' })
      expect(ids(m)).toEqual([1, 2, 3, 7])
      expect(toast()).toBe('Προστέθηκε · Português')
    })

    it('falls back to what was submitted when the answer holds no row the client did not have', async () => {
      const m = useLanguages(props({ data: payload({ languages: [greek(), english()] }) }))
      api.post.mockResolvedValue(payload({ languages: [greek(), english()] }))
      await m.addLanguage({ locale: 'pt_BR', name: 'Português' })
      expect(toast()).toBe('Προστέθηκε · Português')

      api.post.mockResolvedValue(payload({ languages: [greek(), english()] }))
      await m.addLanguage('de')
      expect(toast()).toBe('Προστέθηκε · de')
    })

    it('hands a 422 back with its fields and does not toast', async () => {
      const m = useLanguages(props())
      api.post.mockRejectedValue(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { locale: 'Ο κωδικός υπάρχει ήδη' }))

      const result = await m.addLanguage({ locale: 'el_GR', name: 'Ελληνικά' })

      expect(result).toEqual({ ok: false, fields: { locale: 'Ο κωδικός υπάρχει ήδη' }, message: 'Ο κωδικός υπάρχει ήδη' })
      expect(toast()).toBe('')
      expect(ids(m)).toEqual([1, 2, 3])
      expect(m.catalog.value.map((c) => c.code)).toEqual(['fr', 'it'])
    })
  })

  /* ---- saving a row ---- */

  describe('saveLanguage', () => {
    it('sends only the fields the form carries and replaces all three keys from the answer', async () => {
      const m = useLanguages(props())
      api.put.mockResolvedValue(payload({ languages: [greek(), english(), german({ isActive: false })] }))

      const result = await m.saveLanguage({ id: 3, isActive: false })

      expect(api.put).toHaveBeenCalledWith('/admin/api/languages/3', { isActive: false })
      expect(result).toEqual({ ok: true })
      expect(m.languages.value[2].isActive).toBe(false)
      expect(m.summary.value.active).toBe(2)
      expect(m.columns.value.map((l) => l.id)).toEqual([2])
      expect(toast()).toBe('Αποθηκεύτηκε · Deutsch')
    })

    it('sends a rename as the name alone', async () => {
      const m = useLanguages(props())
      api.put.mockResolvedValue(payload({ languages: [greek(), english(), german({ nativeName: 'Deutsch (AT)' })] }))

      await m.saveLanguage({ id: 3, name: 'Deutsch (AT)' })

      expect(api.put).toHaveBeenCalledWith('/admin/api/languages/3', { name: 'Deutsch (AT)' })
      expect(toast()).toBe('Αποθηκεύτηκε · Deutsch (AT)')
    })

    it('sends nothing for a form with no id, in a refusal\u2019s shape', async () => {
      const m = useLanguages(props())
      expect(await m.saveLanguage({ isActive: false })).toEqual({ ok: false, fields: {}, message: '' })
      expect(await m.saveLanguage()).toEqual({ ok: false, fields: {}, message: '' })
      expect(api.put).not.toHaveBeenCalled()
    })

    it('hands a 409 back without a toast and changes nothing', async () => {
      const m = useLanguages(props())
      api.put.mockRejectedValue(fail(409, 'conflict', 'Η προεπιλεγμένη γλώσσα μένει ενεργή'))

      const result = await m.saveLanguage({ id: 1, isActive: false })

      expect(result).toEqual({ ok: false, fields: {}, message: 'Η προεπιλεγμένη γλώσσα μένει ενεργή' })
      expect(toast()).toBe('')
      expect(m.languages.value[0].isActive).toBe(true)
    })
  })

  /* ---- the default radio ---- */

  describe('setDefault', () => {
    it('replaces the whole list, so exactly one row is the default and the summary follows', async () => {
      const m = useLanguages(props())
      api.put.mockResolvedValue(payload({ languages: [greek({ isDefault: false, deletable: true }), english({ isDefault: true }), german()] }))

      const result = await m.setDefault(2)

      expect(api.put).toHaveBeenCalledWith('/admin/api/languages/2/default')
      expect(result).toEqual({ ok: true })
      expect(m.languages.value.filter((l) => l.isDefault).map((l) => l.id)).toEqual([2])
      expect(m.summary.value.defaultCode).toBe('en')
      expect(m.summaryLine.value).toBe('3 γλώσσες · English είναι η προεπιλογή · 3 ενεργές')
      expect(toast()).toBe('Προεπιλογή · English')
    })

    it('hands the missing-names 409 back for the row to render, without a toast', async () => {
      const m = useLanguages(props())
      api.put.mockRejectedValue(fail(409, 'conflict', 'Λείπει το όνομα σε 30 προϊόντα ή κατηγορίες'))

      const result = await m.setDefault(2)

      expect(result).toEqual({ ok: false, fields: {}, message: 'Λείπει το όνομα σε 30 προϊόντα ή κατηγορίες' })
      expect(toast()).toBe('')
      // A refusal the row renders itself is not a reason to go behind its back to the server.
      expect(api.get).not.toHaveBeenCalled()
      expect(m.languages.value.filter((l) => l.isDefault).map((l) => l.id)).toEqual([1])
    })

    /**
     * Two writes in flight, answering in the other order — the ordinary keyboard path, because the default radio is
     * a real radio group and an arrow key checks the next one immediately, firing `change` at every stop.
     *
     * Nothing used to order these two against each other: `payloadSeq`/`listSeq` order the reads and `cellSeq`
     * orders one cell's translations, so the payload that happened to arrive LAST won. That is the screen naming a
     * default the server does not hold, with no symptom until a reload — and §1.8 is the whole point of the screen.
     */
    it('drops a write answer a newer write has overtaken, so the screen cannot name a default the server no longer holds', async () => {
      const m = useLanguages(props())
      const slow = deferred()
      const fast = deferred()
      api.put.mockReturnValueOnce(slow.promise).mockReturnValueOnce(fast.promise)

      // Deutsch first, then English: English is the last thing the owner asked for, and — the session file being
      // locked for the whole request — the last thing the server hears.
      const german_ = m.setDefault(3)
      const english_ = m.setDefault(2)

      // The newer write answers first...
      fast.resolve(payload({ languages: [greek({ isDefault: false, deletable: true }), english({ isDefault: true }), german()] }))
      expect(await english_).toEqual({ ok: true })
      // ...and the older one lands afterwards, carrying the state the server held before English's write.
      slow.resolve(payload({ languages: [greek({ isDefault: false, deletable: true }), english(), german({ isDefault: true })] }))
      expect(await german_).toEqual({ ok: true })

      expect(m.languages.value.filter((l) => l.isDefault).map((l) => l.id)).toEqual([2])
      expect(m.summary.value.defaultCode).toBe('en')
      expect(m.summaryLine.value).toBe('3 γλώσσες · English είναι η προεπιλογή · 3 ενεργές')
      // And the overtaken write says nothing: its toast would name Deutsch over a screen that reads English.
      expect(toast()).toBe('Προεπιλογή · English')
    })

    /**
     * The mirror case, and the one the first token broke: the newer write is **refused**.
     *
     * A 409 moves nothing, so there is nothing to show in the older answer's place — and no 404, so `failed()`
     * does not re-read either. Dropping on "a newer write was SENT" therefore threw away the only account anyone
     * had of a write the server accepted, and left the screen naming the OLD default with no symptom until a
     * reload: the §1.8 defect the token exists to prevent, in the mirror. It is the ordinary path, because the
     * rows the radio is clicked on are the very rows whose `missingDefaultNames` warning says the write is a 409.
     */
    it('lands an accepted write whose newer neighbour was refused, because a refusal moved nothing', async () => {
      const m = useLanguages(props())
      const accepted = deferred()
      const refused = deferred()
      api.put.mockReturnValueOnce(accepted.promise).mockReturnValueOnce(refused.promise)

      const german_ = m.setDefault(3) // sent first, and the server takes it
      const english_ = m.setDefault(2) // sent second: 30 menu items have no English name, so it is a 409

      refused.reject(fail(409, 'conflict', 'Λείπει το όνομα σε 30 προϊόντα ή κατηγορίες'))
      expect(await english_).toEqual({ ok: false, fields: {}, message: 'Λείπει το όνομα σε 30 προϊόντα ή κατηγορίες' })
      accepted.resolve(payload({ languages: [greek({ isDefault: false, deletable: true }), english(), german({ isDefault: true })] }))
      expect(await german_).toEqual({ ok: true })

      expect(m.languages.value.filter((l) => l.isDefault).map((l) => l.id)).toEqual([3])
      expect(m.summary.value.defaultCode).toBe('de')
      expect(m.summaryLine.value).toBe('3 γλώσσες · German είναι η προεπιλογή · 3 ενεργές')
      expect(toast()).toBe('Προεπιλογή · Deutsch')
      // Nothing had to be re-read to get there: the answer the server sent was on the screen's own doorstep.
      expect(api.get).not.toHaveBeenCalled()
    })
  })

  /* ---- removing ---- */

  describe('removeLanguage', () => {
    it('drops the row from the answer, gives the catalogue entry back and names the row it removed', async () => {
      const m = useLanguages(props())
      api.delete.mockResolvedValue(payload({ languages: [greek(), english()], catalog: [CAT.de, CAT.fr, CAT.it] }))

      const result = await m.removeLanguage(3)

      expect(api.delete).toHaveBeenCalledWith('/admin/api/languages/3')
      expect(result).toEqual({ ok: true })
      expect(ids(m)).toEqual([1, 2])
      expect(m.catalog.value.map((c) => c.code)).toEqual(['de', 'fr', 'it'])
      expect(m.summary.value.total).toBe(2)
      expect(toast()).toBe('Αφαιρέθηκε · Deutsch')
    })

    it('hands a 409 back without a toast and keeps the row', async () => {
      const m = useLanguages(props())
      api.delete.mockRejectedValue(fail(409, 'conflict', 'Η γλώσσα έχει μεταφράσεις — απενεργοποιήστε την'))

      const result = await m.removeLanguage(3)

      expect(result).toEqual({ ok: false, fields: {}, message: 'Η γλώσσα έχει μεταφράσεις — απενεργοποιήστε την' })
      expect(toast()).toBe('')
      expect(ids(m)).toEqual([1, 2, 3])
    })
  })

  /* ---- reordering ---- */

  describe('moveLanguage', () => {
    it('really moves a row whose position collides with its neighbour, where one write cannot', async () => {
      // Both at position 5, and the moved row has the larger id: `position` is not unique and sortLanguages
      // tie-breaks on id, so a single PUT of the moved row's new position writes the position it already has.
      const rows = [greek({ position: 0 }), english({ position: 5 }), german({ position: 5 })]
      const server = positionServer(rows)
      const m = useLanguages(props({ data: payload({ languages: rows }) }))
      expect(ids(m)).toEqual([1, 2, 3])

      const result = await m.moveLanguage(3, 'up')

      expect(result).toEqual({ ok: true })
      expect(api.put).toHaveBeenCalledTimes(2)
      expect(api.put.mock.calls.map((c) => c[0])).toEqual(['/admin/api/languages/3', '/admin/api/languages/2'])
      expect(api.put.mock.calls.map((c) => c[1])).toEqual([{ position: 5 }, { position: 6 }])
      expect(server().map((r) => [r.id, r.position])).toEqual([[1, 0], [2, 6], [3, 5]])
      expect(ids(m)).toEqual([1, 3, 2])
      expect(toast()).toBe('')
    })

    it('swaps the two positions when they differ, in either direction', async () => {
      const rows = [greek({ position: 0 }), english({ position: 1 }), german({ position: 2 })]
      positionServer(rows)
      const m = useLanguages(props({ data: payload({ languages: rows }) }))

      await m.moveLanguage(3, 'up')
      expect(api.put.mock.calls.map((c) => [c[0], c[1].position])).toEqual([['/admin/api/languages/3', 1], ['/admin/api/languages/2', 2]])
      expect(ids(m)).toEqual([1, 3, 2])

      await m.moveLanguage(3, 'down')
      expect(ids(m)).toEqual([1, 2, 3])

      await m.moveLanguage(1, 1)
      expect(ids(m)).toEqual([2, 1, 3])
      await m.moveLanguage(1, -1)
      expect(ids(m)).toEqual([1, 2, 3])
    })

    it('writes nothing at the ends of the list, for an unknown row or for a direction it cannot read', async () => {
      const rows = [greek({ position: 0 }), english({ position: 1 }), german({ position: 2 })]
      positionServer(rows)
      const m = useLanguages(props({ data: payload({ languages: rows }) }))

      // A write that was never sent answers in a refusal's shape, with nothing to say.
      const nothing = { ok: false, fields: {}, message: '' }
      expect(await m.moveLanguage(1, 'up')).toEqual(nothing)
      expect(await m.moveLanguage(3, 'down')).toEqual(nothing)
      expect(await m.moveLanguage(99, 'up')).toEqual(nothing)
      expect(await m.moveLanguage(3, 0)).toEqual(nothing)
      expect(api.put).not.toHaveBeenCalled()
      expect(ids(m)).toEqual([1, 2, 3])
    })

    it('keeps what the server last said when the second write is refused, and reports the refusal', async () => {
      const rows = [greek({ position: 0 }), english({ position: 1 }), german({ position: 2 })]
      api.put
        .mockResolvedValueOnce(payload({ languages: [greek({ position: 0 }), english({ position: 1 }), german({ position: 1 })] }))
        .mockRejectedValueOnce(fail(409, 'conflict', 'Η θέση δεν είναι διαθέσιμη'))
      const m = useLanguages(props({ data: payload({ languages: rows }) }))

      const result = await m.moveLanguage(3, 'up')

      expect(result).toEqual({ ok: false, fields: {}, message: 'Η θέση δεν είναι διαθέσιμη' })
      expect(api.put).toHaveBeenCalledTimes(2)
      // The first answer landed: the list shows the positions the server last reported.
      expect(m.languages.value.map((l) => l.position)).toEqual([0, 1, 1])
      expect(toast()).toBe('')
    })

    it('ignores a second click while a write is out', async () => {
      const rows = [greek({ position: 0 }), english({ position: 1 }), german({ position: 2 })]
      const held = deferred()
      api.put.mockReturnValueOnce(held.promise)
      const m = useLanguages(props({ data: payload({ languages: rows }) }))

      const first = m.moveLanguage(3, 'up')
      await flush()
      expect(m.busy.value).toBe(true)
      expect(await m.moveLanguage(3, 'up')).toEqual({ ok: false, fields: {}, message: '' })
      expect(api.put).toHaveBeenCalledTimes(1)

      api.put.mockResolvedValue(payload({ languages: [greek({ position: 0 }), english({ position: 2 }), german({ position: 1 })] }))
      held.resolve(payload({ languages: rows }))
      await first
      expect(ids(m)).toEqual([1, 3, 2])
      expect(m.busy.value).toBe(false)
    })
  })

  /* ---- the Κείμενα inputs ---- */

  describe('setTranslation', () => {
    it('patches the one cell from the answer, silently, and leaves its neighbours and the other rows alone', async () => {
      const m = useLanguages(props())
      api.put.mockResolvedValue({ string: str(1, 'Τραπέζι', { 2: 'Table', 3: 'Tisch' }) })

      const result = await m.setTranslation(1, 3, 'Tisch')

      expect(api.put).toHaveBeenCalledWith('/admin/api/strings/1', { languageId: 3, translation: 'Tisch' })
      expect(result).toEqual({ ok: true })
      expect(row(m, 1).translations).toEqual({ 2: 'Table', 3: 'Tisch' })
      expect(row(m, 2).translations).toEqual({ 2: 'Total', 3: 'Summe' })
      expect(m.strings.value.map((s) => s.id)).toEqual([1, 2])
      // Autosave must not toast, which is why there is no `languages.toast.translated` key.
      expect(toast()).toBe('')
    })

    it('reads a cleared cell back as empty, not as missing', async () => {
      const m = useLanguages(props())
      api.put.mockResolvedValue({ string: str(2, 'Σύνολο', { 2: 'Total', 3: '' }) })

      await m.setTranslation(2, 3, '')

      expect(api.put).toHaveBeenCalledWith('/admin/api/strings/2', { languageId: 3, translation: '' })
      expect(row(m, 2).translations[3]).toBe('')
      expect(Object.keys(row(m, 2).translations)).toEqual(['2', '3'])
    })

    it('marks the cell as pending while the write is out and releases it afterwards', async () => {
      const m = useLanguages(props())
      const held = deferred()
      api.put.mockReturnValueOnce(held.promise)

      const saving = m.setTranslation(1, 3, 'Tisch')
      await flush()
      expect(m.pending.value).toEqual(['1:3'])

      held.resolve({ string: str(1, 'Τραπέζι', { 2: 'Table', 3: 'Tisch' }) })
      await saving
      expect(m.pending.value).toEqual([])
    })

    it('releases the cell and keeps it as it was when the write is refused', async () => {
      const m = useLanguages(props())
      api.put.mockRejectedValue(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { translation: 'Η μετάφραση πρέπει να είναι κείμενο έως 2000 χαρακτήρες' }))

      const result = await m.setTranslation(1, 3, 'x'.repeat(2001))

      expect(result).toEqual({
        ok: false,
        fields: { translation: 'Η μετάφραση πρέπει να είναι κείμενο έως 2000 χαρακτήρες' },
        message: 'Η μετάφραση πρέπει να είναι κείμενο έως 2000 χαρακτήρες',
      })
      expect(toast()).toBe('')
      expect(row(m, 1).translations[3]).toBe('')
      expect(m.pending.value).toEqual([])
    })

    it('discards an answer that a later write to the same cell has already overtaken', async () => {
      const m = useLanguages(props())
      const first = deferred()
      const second = deferred()
      api.put.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise)

      const a = m.setTranslation(1, 3, 'Tisch')
      const b = m.setTranslation(1, 3, 'Tischlein')
      expect(m.pending.value).toEqual(['1:3', '1:3'])

      second.resolve({ string: str(1, 'Τραπέζι', { 2: 'Table', 3: 'Tischlein' }) })
      await b
      // One answer releases one occurrence: the other write is still out, and the cell is still working.
      expect(m.pending.value).toEqual(['1:3'])

      first.resolve({ string: str(1, 'Τραπέζι', { 2: 'Table', 3: 'Tisch' }) })
      await a

      expect(row(m, 1).translations[3]).toBe('Tischlein')
      expect(m.pending.value).toEqual([])
    })

    it('patches nothing for a row the page no longer holds', async () => {
      const m = useLanguages(props())
      api.put.mockResolvedValue({ string: str(99, 'Αλλού', { 2: 'Elsewhere', 3: '' }) })

      expect(await m.setTranslation(99, 3, 'Elsewhere')).toEqual({ ok: true })
      expect(m.strings.value.map((s) => s.id)).toEqual([1, 2])
    })

    it('toasts a failure no field can explain', async () => {
      const m = useLanguages(props())
      api.put.mockRejectedValue(fail(500, 'error', 'Κάτι πήγε στραβά. Δοκιμάστε ξανά.'))

      expect(await m.setTranslation(1, 3, 'Tisch')).toMatchObject({ ok: false })
      expect(toast()).toBe('Κάτι πήγε στραβά. Δοκιμάστε ξανά.')
    })
  })

  /* ---- paging and filtering ---- */

  describe('loadStrings', () => {
    it('asks for the current filters and swaps the page in', async () => {
      window.history.replaceState(null, '', '/admin/languages?tab=texts&q=tab&only=untranslated&page=2')
      const m = useLanguages(props())
      api.get.mockResolvedValue(stringsPayload({ strings: [str(5, 'Σύνολο', { 2: 'Total', 3: '' })], total: 51, page: 2, pages: 2 }))

      await m.loadStrings()

      expect(lastPath()).toBe('/admin/api/strings')
      expect(lastQuery()).toEqual({ q: 'tab', only: 'untranslated', page: '2' })
      expect(m.strings.value.map((s) => s.id)).toEqual([5])
      expect([m.total.value, m.pages.value]).toEqual([51, 2])
      expect(m.loading.value).toBe(false)
    })

    it('sends no empty parameters at all when nothing is filtered', async () => {
      const m = useLanguages(props())
      await m.loadStrings()
      expect(api.get).toHaveBeenCalledWith('/admin/api/strings')
    })

    it('discards a slow page that lands after a newer one', async () => {
      const m = useLanguages(props())
      const slow = deferred()
      const fast = deferred()
      api.get.mockReturnValueOnce(slow.promise).mockReturnValueOnce(fast.promise)

      const first = m.loadStrings()
      const second = m.loadStrings()

      fast.resolve(stringsPayload({ strings: [str(9, 'Νέο', { 2: 'New', 3: '' })], total: 1, page: 1, pages: 1 }))
      await second
      expect(m.strings.value.map((s) => s.id)).toEqual([9])

      // The older request answers last; its rows are the ones the owner no longer asked for.
      slow.resolve(stringsPayload({ strings: [str(1, 'Παλιό', { 2: 'Old', 3: '' })], total: 99, page: 3, pages: 9 }))
      await first

      expect(m.strings.value.map((s) => s.id)).toEqual([9])
      expect([m.total.value, m.pages.value]).toEqual([1, 1])
      expect(m.loading.value).toBe(false)
    })

    it('stays loading while a newer page is still out', async () => {
      const m = useLanguages(props())
      const slow = deferred()
      const held = deferred()
      api.get.mockReturnValueOnce(slow.promise).mockReturnValueOnce(held.promise)

      const first = m.loadStrings()
      const second = m.loadStrings()

      slow.resolve(stringsPayload({ strings: [str(1, 'Παλιό', { 2: 'Old', 3: '' })], total: 99, page: 3, pages: 9 }))
      await first
      // The stale answer must not take the spinner down: the page the owner is waiting for has not arrived.
      expect(m.loading.value).toBe(true)

      held.resolve(stringsPayload({ strings: [str(9, 'Νέο', { 2: 'New', 3: '' })], total: 1, page: 1, pages: 1 }))
      await second
      expect(m.loading.value).toBe(false)
      expect(m.strings.value.map((s) => s.id)).toEqual([9])
    })

    it('keeps the rows it has and toasts when the fetch fails', async () => {
      const m = useLanguages(props())
      api.get.mockRejectedValue(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { page: 'Η σελίδα πρέπει να είναι ακέραιος από 1 και πάνω' }))

      await m.loadStrings()

      expect(m.strings.value.map((s) => s.id)).toEqual([1, 2])
      expect(toast()).toBe('Η σελίδα πρέπει να είναι ακέραιος από 1 και πάνω')
      expect(m.loading.value).toBe(false)
    })

    it('reports an answer it cannot read and keeps the rows', async () => {
      const m = useLanguages(props())
      api.get.mockResolvedValue({ nope: true })

      await m.loadStrings()

      expect(m.strings.value.map((s) => s.id)).toEqual([1, 2])
      expect(toast()).toBe('Κάτι πήγε στραβά. Δοκιμάστε ξανά.')
    })
  })

  /* ---- keeping the two tabs in step ---- */

  describe('what a write makes stale', () => {
    it('reloads the Κείμενα rows when a language becomes active, because their cells are keyed by the old columns', async () => {
      // `ListStrings::targetLanguageIds()` builds `translations` for the languages active when it ran, so a column
      // that appears afterwards has no key in any row: the inputs would render blank for a language that may already
      // hold translations, and a blur on one of those would clear a real one.
      const m = useLanguages(props({ data: payload({ languages: [greek(), english(), german({ isActive: false })] }) }))
      expect(m.columns.value.map((l) => l.id)).toEqual([2])
      api.put.mockResolvedValue(payload({ languages: [greek(), english(), german()] }))
      api.get.mockResolvedValue(stringsPayload({ strings: [str(1, 'Τραπέζι', { 2: 'Table', 3: 'Tisch' })], total: 1 }))

      await m.saveLanguage({ id: 3, isActive: true })
      await flush()

      expect(m.columns.value.map((l) => l.id)).toEqual([2, 3])
      expect(api.get).toHaveBeenCalledWith('/admin/api/strings')
      expect(row(m, 1).translations).toEqual({ 2: 'Table', 3: 'Tisch' })
    })

    it('reloads them when a language is added, and when one is removed', async () => {
      const m = useLanguages(props({ data: payload({ languages: [greek(), english()] }) }))
      api.post.mockResolvedValue(payload({ languages: [greek(), english(), german()] }))
      await m.addLanguage({ code: 'de' })
      await flush()
      expect(api.get).toHaveBeenCalledTimes(1)

      api.delete.mockResolvedValue(payload({ languages: [greek(), english()] }))
      await m.removeLanguage(3)
      await flush()
      expect(api.get).toHaveBeenCalledTimes(2)
    })

    it('leaves them alone when nothing about the columns changed', async () => {
      const m = useLanguages(props())
      api.put.mockResolvedValue(payload({ languages: [greek(), english(), german({ nativeName: 'Deutsch (AT)' })] }))
      await m.saveLanguage({ id: 3, name: 'Deutsch (AT)' })
      await flush()
      expect(api.get).not.toHaveBeenCalled()

      // A reorder changes the column ORDER, which the editor takes from `columns`; the cells keep their keys.
      positionServer([greek({ position: 0 }), english({ position: 1 }), german({ position: 2 })])
      await m.moveLanguage(3, 'up')
      await flush()
      expect(api.get).not.toHaveBeenCalled()
    })

    it('re-reads the payload when the owner goes back to the Γλώσσες tab after typing a translation', async () => {
      // A translation moves `progress.interface` and the summary, which only the languages payload knows. The bars
      // are on the other tab, so the re-read waits for the owner to look at them rather than following every blur.
      window.history.replaceState(null, '', '/admin/languages?tab=texts')
      const m = useLanguages(props())
      api.put.mockResolvedValue({ string: str(1, 'Τραπέζι', { 2: 'Table', 3: 'Tisch' }) })
      await m.setTranslation(1, 3, 'Tisch')
      expect(api.get).not.toHaveBeenCalled()

      api.get.mockResolvedValue(payload({ languages: [greek(), english({ progress: { ...HALF, interface: { done: 6, total: 10 } } }), german()] }))
      m.tab.value = 'languages'
      await flush()

      expect(api.get).toHaveBeenCalledWith('/admin/api/languages')
      expect(m.languages.value[1].progress.interface).toEqual({ done: 6, total: 10 })

      // Nothing typed since: going back and forth does not ask again. The two switches are a tick apart, because
      // setting them in one tick leaves `tab` where it started and the watcher never runs at all.
      m.tab.value = 'texts'
      await flush()
      m.tab.value = 'languages'
      await flush()
      expect(api.get).toHaveBeenCalledTimes(1)
    })

    it('re-reads when the answer lands after the owner has already switched tab — the blur-then-click path', async () => {
      // Clicking the Γλώσσες tab is what blurs the input, so the switch happens first and the watcher sees nothing to
      // do; the answer arrives on a tab that is already showing the bars this write moved.
      window.history.replaceState(null, '', '/admin/languages?tab=texts')
      const m = useLanguages(props())
      const held = deferred()
      api.put.mockReturnValueOnce(held.promise)

      const saving = m.setTranslation(1, 3, 'Tisch')
      m.tab.value = 'languages'
      await flush()
      expect(api.get).not.toHaveBeenCalled()

      api.get.mockResolvedValue(payload({ languages: [greek(), english({ progress: { ...HALF, interface: { done: 6, total: 10 } } }), german()] }))
      held.resolve({ string: str(1, 'Τραπέζι', { 2: 'Table', 3: 'Tisch' }) })
      await saving
      await flush()

      expect(api.get).toHaveBeenCalledWith('/admin/api/languages')
      expect(m.languages.value[1].progress.interface).toEqual({ done: 6, total: 10 })

      // The flag was consumed, not left behind for a switch that has nothing to fetch (a tick apart, or `tab` never
      // changes and the watcher never runs).
      m.tab.value = 'texts'
      await flush()
      m.tab.value = 'languages'
      await flush()
      expect(api.get).toHaveBeenCalledTimes(1)
    })

    it('does not re-read when a refused translation answers on the Γλώσσες tab', async () => {
      window.history.replaceState(null, '', '/admin/languages?tab=texts')
      const m = useLanguages(props())
      const held = deferred()
      api.put.mockReturnValueOnce(held.promise)

      const saving = m.setTranslation(1, 3, 'x')
      m.tab.value = 'languages'
      held.reject(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { translation: 'Πολύ μεγάλο' }))
      await saving
      await flush()

      expect(api.get).not.toHaveBeenCalled()
    })

    it('does not let a re-read started on the tab switch undo a write made while it was out', async () => {
      window.history.replaceState(null, '', '/admin/languages?tab=texts')
      const m = useLanguages(props())
      api.put.mockResolvedValueOnce({ string: str(1, 'Τραπέζι', { 2: 'Table', 3: 'Tisch' }) })
      await m.setTranslation(1, 3, 'Tisch')

      const slow = deferred()
      api.get.mockReturnValueOnce(slow.promise)
      m.tab.value = 'languages'
      await flush()

      // The owner renames a row while the re-read is still out; its answer is the older truth.
      api.put.mockResolvedValueOnce(payload({ languages: [greek(), english(), german({ nativeName: 'Deutsch (AT)' })] }))
      await m.saveLanguage({ id: 3, name: 'Deutsch (AT)' })
      slow.resolve(payload())
      await flush()

      expect(m.languages.value[2].nativeName).toBe('Deutsch (AT)')
    })

    it('does not re-read after a refused translation', async () => {
      window.history.replaceState(null, '', '/admin/languages?tab=texts')
      const m = useLanguages(props())
      api.put.mockRejectedValue(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { translation: 'Πολύ μεγάλο' }))

      await m.setTranslation(1, 3, 'x')
      m.tab.value = 'languages'
      await flush()

      expect(api.get).not.toHaveBeenCalled()
    })
  })

  /* ---- what is gone on the server ---- */

  describe('a 404', () => {
    it('toasts and re-reads the whole payload, so the row that is gone leaves the screen', async () => {
      const m = useLanguages(props())
      api.delete.mockRejectedValue(fail(404, 'not_found', 'Η γλώσσα δεν βρέθηκε'))
      api.get.mockImplementation(async (url) =>
        url.startsWith('/admin/api/languages') ? payload({ languages: [greek(), english()], catalog: [CAT.de, CAT.fr, CAT.it] }) : stringsPayload()
      )

      const result = await m.removeLanguage(3)

      expect(result).toMatchObject({ ok: false, message: 'Η γλώσσα δεν βρέθηκε' })
      expect(toast()).toBe('Η γλώσσα δεν βρέθηκε')
      expect(ids(m)).toEqual([1, 2])
      expect(m.catalog.value.map((c) => c.code)).toEqual(['de', 'fr', 'it'])
      // German is gone, so the Κείμενα columns moved with it and those rows are stale too: both lists are re-read.
      await flush()
      expect(api.get.mock.calls.map((c) => c[0])).toEqual(['/admin/api/languages', '/admin/api/strings'])
      expect(m.columns.value.map((l) => l.id)).toEqual([2])
    })

    it('re-reads after a save, a default switch and a reorder too', async () => {
      const m = useLanguages(props())
      api.put.mockRejectedValue(fail(404, 'not_found', 'Η γλώσσα δεν βρέθηκε'))
      api.get.mockImplementation(async (url) =>
        url.startsWith('/admin/api/languages') ? payload({ languages: [greek(), english()] }) : stringsPayload()
      )

      expect(await m.saveLanguage({ id: 3, isActive: false })).toMatchObject({ ok: false })
      expect(ids(m)).toEqual([1, 2])
      expect(await m.setDefault(3)).toMatchObject({ ok: false })
      expect(await m.moveLanguage(2, 'up')).toMatchObject({ ok: false })
      await flush()
      expect(api.get.mock.calls.filter((c) => c[0] === '/admin/api/languages')).toHaveLength(3)
    })

    it('re-reads the strings when the string is the thing that is gone', async () => {
      const m = useLanguages(props())
      api.put.mockRejectedValue(fail(404, 'not_found', 'Το κείμενο δεν βρέθηκε'))
      api.get.mockResolvedValue(stringsPayload({ strings: [str(2, 'Σύνολο', { 2: 'Total', 3: 'Summe' })], total: 1 }))

      const result = await m.setTranslation(1, 3, 'Tisch')

      expect(result).toMatchObject({ ok: false, message: 'Το κείμενο δεν βρέθηκε' })
      expect(toast()).toBe('Το κείμενο δεν βρέθηκε')
      expect(api.get).toHaveBeenCalledWith('/admin/api/strings')
      expect(m.strings.value.map((s) => s.id)).toEqual([2])
      expect(m.pending.value).toEqual([])
    })

    it('keeps what it has when the re-read fails too', async () => {
      const m = useLanguages(props())
      api.delete.mockRejectedValue(fail(404, 'not_found', 'Η γλώσσα δεν βρέθηκε'))
      api.get.mockRejectedValue(fail(500, 'error', 'Κάτι πήγε στραβά. Δοκιμάστε ξανά.'))

      expect(await m.removeLanguage(3)).toMatchObject({ ok: false })
      expect(ids(m)).toEqual([1, 2, 3])
      // The write's own refusal is the message on screen; the background re-read does not shout over it.
      expect(toast()).toBe('Η γλώσσα δεν βρέθηκε')
    })
  })

  /* ---- the contract every write keeps ---- */

  describe('every write', () => {
    it('resolves rather than throwing, and toasts what no field can explain', async () => {
      const m = useLanguages(props())
      const boom = () => Promise.reject(new Error('boom'))
      api.post.mockImplementation(boom)
      api.put.mockImplementation(boom)
      api.delete.mockImplementation(boom)

      const results = [
        await m.addLanguage({ code: 'fr' }),
        await m.saveLanguage({ id: 3, isActive: false }),
        await m.setDefault(2),
        await m.removeLanguage(3),
        await m.moveLanguage(3, 'up'),
        await m.setTranslation(1, 3, 'Tisch'),
      ]

      for (const result of results) expect(result.ok).toBe(false)
      expect(toast()).toBe('boom')
      expect(ids(m)).toEqual([1, 2, 3])
      expect(row(m, 1).translations[3]).toBe('')
      expect(m.pending.value).toEqual([])
      expect(m.busy.value).toBe(false)
    })

    it('toasts a 403, because the likeliest cause is the permissions migration not having been run', async () => {
      const m = useLanguages(props())
      api.put.mockRejectedValue(fail(403, 'forbidden', 'Δεν έχετε δικαίωμα'))

      const result = await m.saveLanguage({ id: 3, isActive: false })

      expect(result).toMatchObject({ ok: false, message: 'Δεν έχετε δικαίωμα' })
      expect(toast()).toBe('Δεν έχετε δικαίωμα')
    })

    it('reports a 2xx whose body it cannot read, and patches nothing', async () => {
      const m = useLanguages(props())
      api.post.mockResolvedValue({ languages: [] })

      const result = await m.addLanguage({ code: 'fr' })

      expect(result).toMatchObject({ ok: false })
      expect(toast()).toBe('Κάτι πήγε στραβά. Δοκιμάστε ξανά.')
      expect(ids(m)).toEqual([1, 2, 3])
    })
  })
})
