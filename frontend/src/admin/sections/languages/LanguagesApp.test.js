import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.name = 'ApiError'; this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import LanguagesApp from './LanguagesApp.vue'

/*
 * The fixtures are the API's own shapes, with two deliberate awkwardnesses:
 *
 * - the ids run AGAINST the positions (Ελληνικά 5, English 4, Deutsch 2), so a list or a column set that came out
 *   in id order would be caught rather than looking right by luck;
 * - the languages arrive in neither order, so `sortLanguages` has to be the thing that puts them in position order.
 */
const full = () => ({ interface: { done: 10, total: 10 }, items: { done: 4, total: 4 }, sections: { done: 2, total: 2 } })

const greek = () => ({
  id: 5, code: 'el', locale: 'el_GR', nativeName: 'Ελληνικά', englishName: 'Greek',
  isActive: true, isDefault: true, position: 0, deletable: false, missingDefaultNames: 0, progress: full(),
})
/** Nothing missing on the menu, so its default radio is the one the server would accept. */
const english = () => ({
  id: 4, code: 'en', locale: 'en_EN', nativeName: 'English', englishName: 'English',
  isActive: true, isDefault: false, position: 1, deletable: false, missingDefaultNames: 0,
  progress: { interface: { done: 6, total: 10 }, items: { done: 4, total: 4 }, sections: { done: 2, total: 2 } },
})
/** Five menu names missing, so its radio warns before the click — and is refused after it. */
const german = () => ({
  id: 2, code: 'de', locale: 'de_DE', nativeName: 'Deutsch', englishName: 'German',
  isActive: true, isDefault: false, position: 2, deletable: true, missingDefaultNames: 5,
  progress: { interface: { done: 0, total: 10 }, items: { done: 1, total: 4 }, sections: { done: 0, total: 2 } },
})
const portuguese = () => ({
  id: 9, code: 'pt', locale: 'pt_PT', nativeName: 'Português', englishName: 'Portuguese',
  isActive: true, isDefault: false, position: 3, deletable: true, missingDefaultNames: 5,
  progress: { interface: { done: 0, total: 10 }, items: { done: 1, total: 4 }, sections: { done: 0, total: 2 } },
})

const catalog = () => [
  { code: 'pt', locale: 'pt_PT', native: 'Português', english: 'Portuguese' },
  { code: 'fr', locale: 'fr_FR', native: 'Français', english: 'French' },
]

/** A languages answer, as every write and the read endpoint send it. */
const payload = (languages = [greek(), english(), german()], over = {}) => ({
  languages,
  catalog: catalog(),
  summary: {
    total: languages.length,
    active: languages.filter((l) => l.isActive).length,
    defaultCode: (languages.find((l) => l.isDefault) || {}).code ?? null,
    ...(over.summary || {}),
  },
  ...(over.catalog ? { catalog: over.catalog } : {}),
})

// Keyed by language id, as ListStrings::columns() sends them; `''` where there is nothing stored.
const cancel = (over = {}) => ({ id: 11, label: 'Ακύρωση', isActive: true, translations: { 4: '', 2: 'Abbrechen' }, ...over })
const save = (over = {}) => ({ id: 7, label: 'Αποθήκευση', isActive: true, translations: { 4: 'Save', 2: '' }, ...over })
const firstPage = (over = {}) => ({ strings: [cancel(), save()], total: 2, page: 1, pages: 1, ...over })

const props = (over = {}) => ({
  data: payload([german(), greek(), english()]),
  strings: firstPage(),
  sourceCode: 'el',
  ...over,
})

const fail = (status, code, message = 'msg', fields = {}) => new ApiError(status, code, message, fields)
const deferred = () => {
  let resolve, reject
  const promise = new Promise((res, rej) => { resolve = res; reject = rej })
  return { promise, resolve, reject }
}

const mounted = []
function mountApp(p = props()) {
  const w = mount(LanguagesApp, { props: p, attachTo: document.body })
  mounted.push(w)
  return w
}

const hook = (w, name) => w.find(`[data-test="${name}"]`)
// BoSegmented inside the Κείμενα toolbar is also a role="tablist" of role="tab" buttons, so the page's own tabs
// are always looked for inside .bo-tabs.
const tabs = (w) => w.findAll('.bo-tabs [role="tab"]')
const tabLabels = (w) => tabs(w).map((t) => t.find('.bo-tab__label').text())
const selected = (w) => tabs(w).map((t) => t.attributes('aria-selected'))
const clickTab = async (w, index) => { await tabs(w)[index].trigger('click'); await flushPromises() }

const table = (w) => w.find('.bo-table--languages')
const nativeNames = (w) => w.findAll('.bo-table--languages [data-test="native"]').map((n) => n.text())
const row = (w, id) => w.find(`[data-test="row-${id}"]`)
const inRow = (w, id, name) => w.find(`[data-test="row-${id}"] [data-test="${name}"]`)
const grid = (w) => w.find('[data-test="grid"]')
const columnCodes = (w) => w.findAll('[data-test^="head-code-"]').map((n) => n.text())
const cellInput = (w, stringId, languageId) => w.find(`[data-test="input-${stringId}-${languageId}"]`)
const cellError = (w, stringId, languageId) => w.find(`[data-test="error-${stringId}-${languageId}"]`)
const params = () => Object.fromEntries(new URLSearchParams(window.location.search))
const toast = () => useToast().message.value

/** Types into a cell and leaves it, which is what saves it. */
async function type(w, stringId, languageId, text) {
  const input = cellInput(w, stringId, languageId)
  await input.setValue(text)
  await input.trigger('blur')
  await flushPromises()
}

async function openAdd(w) {
  await hook(w, 'add').trigger('click')
  await flushPromises()
}

async function removeRow(w, id) {
  await inRow(w, id, 'remove').trigger('click')
  await w.find(`[data-test="band-${id}"] .bo-confirm__actions .bo-btn--danger`).trigger('click')
  await flushPromises()
}

describe('LanguagesApp', () => {
  let errors
  let warns
  beforeEach(() => {
    vi.clearAllMocks()
    vi.useFakeTimers()
    errors = vi.spyOn(console, 'error').mockImplementation(() => {})
    warns = vi.spyOn(console, 'warn').mockImplementation(() => {})
    document.body.innerHTML = ''
    window.history.replaceState(null, '', '/admin/languages')
    useToast().message.value = ''
    // A read the page did not ask for must not blow up the test it happens in; every test that cares asserts the calls.
    api.get.mockImplementation((url) =>
      Promise.resolve(String(url).startsWith('/admin/api/strings') ? firstPage() : payload())
    )
  })

  afterEach(() => {
    while (mounted.length > 0) mounted.pop().unmount()
    expect(errors).not.toHaveBeenCalled()
    expect(warns).not.toHaveBeenCalled()
    vi.useRealTimers()
    vi.restoreAllMocks()
    document.body.innerHTML = ''
  })

  describe('the first screen', () => {
    it('renders the header, the summary line, the add button and the two tabs', () => {
      const w = mountApp()

      expect(w.find('.bo-header__title').text()).toBe('Γλώσσες')
      expect(w.find('.bo-header__summary').text()).toBe('3 γλώσσες · Greek είναι η προεπιλογή · 3 ενεργές')
      expect(hook(w, 'add').text()).toBe('Προσθήκη γλώσσας')
      expect(tabLabels(w)).toEqual(['Γλώσσες', 'Κείμενα'])
      expect(selected(w)).toEqual(['true', 'false'])
    })

    it('puts the rows in position order, whatever order the payload arrived in', () => {
      const w = mountApp()

      expect(nativeNames(w)).toEqual(['Ελληνικά', 'English', 'Deutsch'])
    })

    it('mounts the Γλώσσες tab only: no string grid and no add dialog until they are asked for', () => {
      const w = mountApp()

      expect(table(w).exists()).toBe(true)
      expect(w.find('.bo-scope').exists()).toBe(true)
      expect(grid(w).exists()).toBe(false)
      expect(w.find('.bo-modal').exists()).toBe(false)
      expect(api.get).not.toHaveBeenCalled()
    })

    it('hands the source language down, so the Greek row is the source and gets no column of its own', async () => {
      const w = mountApp()

      expect(inRow(w, 5, 'source').text()).toBe('Γλώσσα κειμένων')
      expect(row(w, 4).find('[data-test="source"]').exists()).toBe(false)

      await clickTab(w, 1)
      // Position order, not id order: English (id 4, position 1) before Deutsch (id 2, position 2).
      expect(columnCodes(w)).toEqual(['en', 'de'])
    })

    it('opens on the Κείμενα tab when the URL names it, and mounts no language table', () => {
      window.history.replaceState(null, '', '/admin/languages?tab=texts')
      const w = mountApp()

      expect(selected(w)).toEqual(['false', 'true'])
      expect(grid(w).exists()).toBe(true)
      expect(table(w).exists()).toBe(false)
      expect(api.get).not.toHaveBeenCalled()
    })
  })

  describe('the tabs', () => {
    it('shows the first page of the store from its props, without fetching it again', async () => {
      const w = mountApp()
      await clickTab(w, 1)

      expect(grid(w).exists()).toBe(true)
      expect(table(w).exists()).toBe(false)
      expect(w.findAll('[data-test^="row-"] [data-test="label"]').map((n) => n.text())).toEqual(['Ακύρωση', 'Αποθήκευση'])
      expect(hook(w, 'count').text()).toBe('2 κείμενα')
      expect(cellInput(w, 11, 2).element.value).toBe('Abbrechen')
      // The page action already rendered this page for this URL; a GET here would be a second trip for the same rows.
      expect(api.get).not.toHaveBeenCalled()
      expect(params()).toEqual({ tab: 'texts' })
    })

    it('goes back, and the language table comes back with it', async () => {
      const w = mountApp()
      await clickTab(w, 1)
      await clickTab(w, 0)

      expect(table(w).exists()).toBe(true)
      expect(grid(w).exists()).toBe(false)
      expect(params()).toEqual({})
    })

    it('re-reads the progress bars on the way back, once a translation has moved them', async () => {
      const w = mountApp()
      await clickTab(w, 1)
      api.put.mockResolvedValueOnce({ string: cancel({ translations: { 4: 'Cancel', 2: 'Abbrechen' } }) })
      await type(w, 11, 4, 'Cancel')
      expect(api.get).not.toHaveBeenCalled() // the bars are not on screen yet

      await clickTab(w, 0)

      expect(api.get).toHaveBeenCalledTimes(1)
      expect(api.get).toHaveBeenCalledWith('/admin/api/languages')
    })

    /**
     * The bars are the one thing on this screen a read changes, and `busy` counts writes only — so the table that
     * is showing stale bars has to say so itself.
     */
    it('says the language table is busy while the progress bars are being re-read', async () => {
      const w = mountApp()
      await clickTab(w, 1)
      api.put.mockResolvedValueOnce({ string: cancel({ translations: { 4: 'Cancel', 2: 'Abbrechen' } }) })
      await type(w, 11, 4, 'Cancel')
      const held = deferred()
      api.get.mockReturnValueOnce(held.promise)

      await clickTab(w, 0)

      expect(table(w).attributes('aria-busy')).toBe('true')
      held.resolve(payload())
      await flushPromises()
      expect(table(w).attributes('aria-busy')).toBe('false')
    })
  })

  describe('adding a language', () => {
    it('lists the catalogue, adds the picked language and closes', async () => {
      const w = mountApp()
      await openAdd(w)
      expect(w.findAll('[data-test^="pick-"]').map((b) => b.attributes('data-test'))).toEqual(['pick-pt', 'pick-fr'])

      api.post.mockResolvedValueOnce(payload([greek(), english(), german(), portuguese()]))
      await hook(w, 'pick-pt').trigger('click')
      await flushPromises()

      expect(api.post).toHaveBeenCalledWith('/admin/api/languages', { code: 'pt' })
      expect(nativeNames(w)).toEqual(['Ελληνικά', 'English', 'Deutsch', 'Português'])
      expect(w.find('.bo-modal').exists()).toBe(false)
      expect(toast()).toBe('Προστέθηκε · Português')
      // A new active language is a new column, so the rows the editor holds are stale and the store is re-read.
      expect(api.get).toHaveBeenCalledWith('/admin/api/strings')
    })

    it('keeps the dialog open on a refusal and shows it under the row that was clicked', async () => {
      const w = mountApp()
      await openAdd(w)
      api.post.mockRejectedValueOnce(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { code: 'Άγνωστος κωδικός' }))

      await hook(w, 'pick-pt').trigger('click')
      await flushPromises()

      expect(w.find('.bo-modal').exists()).toBe(true)
      expect(hook(w, 'pick-error-pt').text()).toBe('Άγνωστος κωδικός')
      expect(toast()).toBe('')
    })

    it('shows a second, identical refusal too: the first is cleared before the next call goes out', async () => {
      const w = mountApp()
      await openAdd(w)
      api.post.mockRejectedValueOnce(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { code: 'Άγνωστος κωδικός' }))
      await hook(w, 'pick-pt').trigger('click')
      await flushPromises()
      expect(hook(w, 'pick-error-pt').exists()).toBe(true)

      const pending = deferred()
      api.post.mockReturnValueOnce(pending.promise)
      await hook(w, 'pick-pt').trigger('click')
      await flushPromises()
      // While the second request is out the first answer must be gone: that is what makes the next identical text a change.
      expect(hook(w, 'pick-error-pt').exists()).toBe(false)

      pending.reject(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { code: 'Άγνωστος κωδικός' }))
      await flushPromises()
      expect(hook(w, 'pick-error-pt').text()).toBe('Άγνωστος κωδικός')
    })

    it('does not greet a reopened dialog with the last refusal', async () => {
      const w = mountApp()
      await openAdd(w)
      api.post.mockRejectedValueOnce(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { code: 'Άγνωστος κωδικός' }))
      await hook(w, 'pick-pt').trigger('click')
      await flushPromises()

      await hook(w, 'close').trigger('click')
      await openAdd(w)

      expect(hook(w, 'pick-error-pt').exists()).toBe(false)
      expect(hook(w, 'dialog-error').exists()).toBe(false)
    })
  })

  describe('the default radio', () => {
    it('warns before the click where the menu names are missing', () => {
      const w = mountApp()

      expect(inRow(w, 2, 'missing-names').text()).toBe('Λείπει το όνομα σε 5 προϊόντα ή κατηγορίες — συμπληρώστε τα πριν την ορίσετε προεπιλογή')
      expect(row(w, 4).find('[data-test="missing-names"]').exists()).toBe(false)
    })

    it('moves the default when the server accepts it', async () => {
      const w = mountApp()
      const moved = [greek(), { ...english(), isDefault: true }, german()]
      moved[0].isDefault = false
      api.put.mockResolvedValueOnce(payload(moved))

      await inRow(w, 4, 'default').trigger('change')
      await flushPromises()

      expect(api.put).toHaveBeenCalledWith('/admin/api/languages/4/default')
      expect(inRow(w, 4, 'default').element.checked).toBe(true)
      expect(inRow(w, 5, 'default').element.checked).toBe(false)
      expect(toast()).toBe('Προεπιλογή · English')
      expect(w.find('.bo-error').exists()).toBe(false)
    })

    it('shows the 409 in the row that asked for it, and nowhere else', async () => {
      const w = mountApp()
      api.put.mockRejectedValueOnce(fail(409, 'conflict', 'Λείπει το όνομα σε 5 προϊόντα'))

      await inRow(w, 2, 'default').trigger('change')
      await flushPromises()

      expect(inRow(w, 2, 'default-refusal').text()).toBe('Λείπει το όνομα σε 5 προϊόντα')
      expect(row(w, 4).find('[data-test="default-refusal"]').exists()).toBe(false)
      // The dot stays on the language that is still the default, and the 409 does not toast — it is on screen.
      expect(inRow(w, 5, 'default').element.checked).toBe(true)
      expect(inRow(w, 2, 'default').element.checked).toBe(false)
      expect(toast()).toBe('')
    })

    it('shows a second, identical 409 too', async () => {
      const w = mountApp()
      api.put.mockRejectedValueOnce(fail(409, 'conflict', 'Λείπει το όνομα σε 5 προϊόντα'))
      await inRow(w, 2, 'default').trigger('change')
      await flushPromises()
      expect(inRow(w, 2, 'default-refusal').exists()).toBe(true)

      const pending = deferred()
      api.put.mockReturnValueOnce(pending.promise)
      await inRow(w, 2, 'default').trigger('change')
      await flushPromises()
      expect(inRow(w, 2, 'default-refusal').exists()).toBe(false)

      pending.reject(fail(409, 'conflict', 'Λείπει το όνομα σε 5 προϊόντα'))
      await flushPromises()
      expect(inRow(w, 2, 'default-refusal').text()).toBe('Λείπει το όνομα σε 5 προϊόντα')
    })

    it('drops the refusal when the next write is a different one', async () => {
      const w = mountApp()
      api.put.mockRejectedValueOnce(fail(409, 'conflict', 'Λείπει το όνομα σε 5 προϊόντα'))
      await inRow(w, 2, 'default').trigger('change')
      await flushPromises()

      api.put.mockResolvedValueOnce(payload([greek(), english(), { ...german(), isActive: false }]))
      await inRow(w, 2, 'active').trigger('click')
      await flushPromises()

      expect(row(w, 2).find('[data-test="default-refusal"]').exists()).toBe(false)
    })
  })

  describe('the active switch', () => {
    it('saves the new state and reports it', async () => {
      const w = mountApp()
      api.put.mockResolvedValueOnce(payload([greek(), english(), { ...german(), isActive: false }]))

      await inRow(w, 2, 'active').trigger('click')
      await flushPromises()

      expect(api.put).toHaveBeenCalledWith('/admin/api/languages/2', { isActive: false })
      expect(inRow(w, 2, 'active').attributes('aria-checked')).toBe('false')
      expect(toast()).toBe('Αποθηκεύτηκε · Deutsch')
      // Deactivating removes a column, so the rows the editor holds are stale.
      expect(api.get).toHaveBeenCalledWith('/admin/api/strings')
    })

    it('shows a refusal under the switch that asked for it', async () => {
      const w = mountApp()
      api.put.mockRejectedValueOnce(fail(409, 'conflict', 'Η προεπιλεγμένη γλώσσα μένει ενεργή'))

      await inRow(w, 2, 'active').trigger('click')
      await flushPromises()

      expect(inRow(w, 2, 'active-refusal').text()).toBe('Η προεπιλεγμένη γλώσσα μένει ενεργή')
      expect(row(w, 4).find('[data-test="active-refusal"]').exists()).toBe(false)
      expect(toast()).toBe('')
    })
  })

  describe('removing a language', () => {
    it('asks first, then deletes', async () => {
      const w = mountApp()
      api.delete.mockResolvedValueOnce(payload([greek(), english()]))

      await removeRow(w, 2)

      expect(api.delete).toHaveBeenCalledWith('/admin/api/languages/2')
      expect(nativeNames(w)).toEqual(['Ελληνικά', 'English'])
      expect(toast()).toBe('Αφαιρέθηκε · Deutsch')
    })

    it('shows the 409 in that row’s band', async () => {
      const w = mountApp()
      api.delete.mockRejectedValueOnce(fail(409, 'conflict', 'Έχει μεταφράσεις'))

      await removeRow(w, 2)

      // The band is a sibling of the row, not a cell inside it.
      expect(w.find('[data-test="band-2"] [data-test="remove-refusal"]').text()).toBe('Έχει μεταφράσεις')
      expect(nativeNames(w)).toEqual(['Ελληνικά', 'English', 'Deutsch'])
      expect(toast()).toBe('')
    })
  })

  describe('reordering', () => {
    it('writes both positions and takes the new order from the answer', async () => {
      const w = mountApp()
      const reordered = [greek(), { ...german(), position: 1 }, { ...english(), position: 2 }]
      api.put.mockResolvedValueOnce(payload(reordered)).mockResolvedValueOnce(payload(reordered))

      await row(w, 2).find('.bo-reorder__btn').trigger('click') // ▲ on Deutsch
      await flushPromises()

      expect(api.put.mock.calls.map((c) => [c[0], c[1]])).toEqual([
        ['/admin/api/languages/2', { position: 1 }],
        ['/admin/api/languages/4', { position: 2 }],
      ])
      expect(nativeNames(w)).toEqual(['Ελληνικά', 'Deutsch', 'English'])
    })

    it('toasts a refused move, because no arrow can render a message', async () => {
      const w = mountApp()
      api.put.mockRejectedValueOnce(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { position: 'Η σειρά πρέπει να είναι 0–999' }))

      await row(w, 2).find('.bo-reorder__btn').trigger('click')
      await flushPromises()

      expect(toast()).toBe('Η σειρά πρέπει να είναι 0–999')
      expect(nativeNames(w)).toEqual(['Ελληνικά', 'English', 'Deutsch'])
      expect(w.find('.bo-error').exists()).toBe(false)
    })

    /**
     * Why `onMove` only speaks when the answer carries a message: the one move the composable declines without one
     * is a move with nowhere to go, and the ends of the list have no arrow to click in the first place.
     */
    it('offers no arrow at the ends, so a declined move has nothing to say', async () => {
      const w = mountApp()

      expect(row(w, 5).findAll('.bo-reorder__btn')[0].attributes('disabled')).toBeDefined() // ▲ on the first row
      expect(row(w, 2).findAll('.bo-reorder__btn')[1].attributes('disabled')).toBeDefined() // ▼ on the last
      await row(w, 2).findAll('.bo-reorder__btn')[1].trigger('click')
      await flushPromises()

      expect(api.put).not.toHaveBeenCalled()
      expect(toast()).toBe('')
    })
  })

  describe('the Κείμενα tab', () => {
    const open = async (w) => { await clickTab(w, 1) }

    it('saves a cell on blur and patches that cell from the answer', async () => {
      const w = mountApp()
      await open(w)
      api.put.mockResolvedValueOnce({ string: cancel({ translations: { 4: 'Cancel', 2: 'Abbrechen' } }) })

      await type(w, 11, 4, 'Cancel')

      expect(api.put).toHaveBeenCalledWith('/admin/api/strings/11', { languageId: 4, translation: 'Cancel' })
      expect(cellInput(w, 11, 4).element.value).toBe('Cancel')
      expect(cellError(w, 11, 4).exists()).toBe(false)
      // Autosave is silent on success, the way the Recipes quantities are.
      expect(toast()).toBe('')
    })

    it('marks only the cell whose write is out', async () => {
      const w = mountApp()
      await open(w)
      const pending = deferred()
      api.put.mockReturnValueOnce(pending.promise)

      await type(w, 11, 4, 'Cancel')

      expect(cellInput(w, 11, 4).attributes('readonly')).toBeDefined()
      expect(cellInput(w, 7, 4).attributes('readonly')).toBeUndefined()
      expect(cellInput(w, 11, 2).attributes('readonly')).toBeUndefined()

      pending.resolve({ string: cancel({ translations: { 4: 'Cancel', 2: 'Abbrechen' } }) })
      await flushPromises()
      expect(cellInput(w, 11, 4).attributes('readonly')).toBeUndefined()
    })

    it('renders a 422 against its own cell and against no other', async () => {
      const w = mountApp()
      await open(w)
      api.put.mockRejectedValueOnce(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { translation: 'Έως 2000 χαρακτήρες' }))

      await type(w, 11, 4, 'Cancel')

      expect(cellError(w, 11, 4).text()).toBe('Έως 2000 χαρακτήρες')
      // The key is the cell, not the string and not the language: both neighbours stay clean.
      expect(cellError(w, 11, 2).exists()).toBe(false)
      expect(cellError(w, 7, 4).exists()).toBe(false)
      // The owner's text stays in front of them, with the message beside it.
      expect(cellInput(w, 11, 4).element.value).toBe('Cancel')
      expect(toast()).toBe('')
    })

    /**
     * Both fields at once, which is what `SetTranslation` sends when the language is stale AND the text too long.
     * `errorMessage()` would pick `languageId` (PHP inserts it first); the cell shows the field it actually holds.
     */
    it('prefers the translation field over languageId when the server sends both', async () => {
      const w = mountApp()
      await open(w)
      api.put.mockRejectedValueOnce(fail(422, 'validation', 'Μη έγκυρα στοιχεία', {
        languageId: 'Διαλέξτε μια ενεργή γλώσσα',
        translation: 'Έως 2000 χαρακτήρες',
      }))

      await type(w, 11, 4, 'Cancel')

      expect(cellError(w, 11, 4).text()).toBe('Έως 2000 χαρακτήρες')
    })

    it('collapses the languageId refusal onto the cell too, since that field has no box of its own', async () => {
      const w = mountApp()
      await open(w)
      api.put.mockRejectedValueOnce(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { languageId: 'Διαλέξτε μια ενεργή γλώσσα' }))

      await type(w, 11, 4, 'Cancel')

      expect(cellError(w, 11, 4).text()).toBe('Διαλέξτε μια ενεργή γλώσσα')
    })

    it('keeps one cell’s refusal when another cell is refused', async () => {
      const w = mountApp()
      await open(w)
      api.put.mockRejectedValueOnce(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { translation: 'Έως 2000 χαρακτήρες' }))
      await type(w, 11, 4, 'Cancel')

      api.put.mockRejectedValueOnce(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { translation: 'Κάτι άλλο' }))
      await type(w, 7, 2, 'Speichern')

      expect(cellError(w, 7, 2).text()).toBe('Κάτι άλλο')
      expect(cellError(w, 11, 4).text()).toBe('Έως 2000 χαρακτήρες')
    })

    it('drops a cell’s refusal when that cell saves, and keeps the other one', async () => {
      const w = mountApp()
      await open(w)
      api.put.mockRejectedValueOnce(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { translation: 'Έως 2000 χαρακτήρες' }))
      await type(w, 11, 4, 'Cancel')
      api.put.mockRejectedValueOnce(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { translation: 'Κάτι άλλο' }))
      await type(w, 7, 2, 'Speichern')

      api.put.mockResolvedValueOnce({ string: cancel({ translations: { 4: 'Cancel it', 2: 'Abbrechen' } }) })
      await type(w, 11, 4, 'Cancel it')

      expect(cellError(w, 11, 4).exists()).toBe(false)
      expect(cellError(w, 7, 2).text()).toBe('Κάτι άλλο')
    })

    it('shows a second, identical 422 on the same cell', async () => {
      const w = mountApp()
      await open(w)
      const refusal = () => fail(422, 'validation', 'Μη έγκυρα στοιχεία', { translation: 'Έως 2000 χαρακτήρες' })
      api.put.mockRejectedValueOnce(refusal())
      await type(w, 11, 4, 'Cancel')
      expect(cellError(w, 11, 4).exists()).toBe(true)

      const pending = deferred()
      api.put.mockReturnValueOnce(pending.promise)
      await type(w, 11, 4, 'Cancel again')
      expect(cellError(w, 11, 4).exists()).toBe(false)

      pending.reject(refusal())
      await flushPromises()
      expect(cellError(w, 11, 4).text()).toBe('Έως 2000 χαρακτήρες')
    })

    it('re-reads the store when the filter changes, and says so in the URL', async () => {
      const w = mountApp()
      await open(w)
      api.get.mockResolvedValueOnce({ strings: [cancel()], total: 1, page: 1, pages: 1 })

      await w.findAll('[data-test="filters"] .bo-segmented__btn')[1].trigger('click')
      await flushPromises()

      expect(api.get).toHaveBeenCalledWith('/admin/api/strings?only=untranslated')
      expect(params()).toEqual({ tab: 'texts', only: 'untranslated' })
      expect(w.findAll('[data-test^="row-"] [data-test="label"]').map((n) => n.text())).toEqual(['Ακύρωση'])
    })

    it('re-reads the store for a search, and the search survives in the URL', async () => {
      const w = mountApp()
      await open(w)
      api.get.mockResolvedValueOnce({ strings: [save()], total: 1, page: 1, pages: 1 })

      await hook(w, 'search').setValue('Αποθ')
      await flushPromises()

      expect(api.get).toHaveBeenCalledWith('/admin/api/strings?q=%CE%91%CF%80%CE%BF%CE%B8')
      expect(params()).toEqual({ tab: 'texts', q: 'Αποθ' })
    })

    it('says there is nothing to translate into when no language is active but the source', async () => {
      window.history.replaceState(null, '', '/admin/languages?tab=texts')
      const w = mountApp(props({ data: payload([greek()]), strings: firstPage({ strings: [], total: 0 }) }))

      expect(hook(w, 'no-languages').text()).toBe('Δεν υπάρχει ενεργή γλώσσα για μετάφραση. Προσθέστε ή ενεργοποιήστε μία στις Γλώσσες.')
      expect(grid(w).exists()).toBe(false)
    })

    it('tells assistive technology while the store is being re-read, not only while a write is out', async () => {
      const w = mountApp()
      await clickTab(w, 1)
      expect(grid(w).attributes('aria-busy')).toBe('false')

      const reading = deferred()
      api.get.mockReturnValueOnce(reading.promise)
      await w.findAll('[data-test="filters"] .bo-segmented__btn')[1].trigger('click')
      await flushPromises()

      // `busy` counts writes only — `loadStrings` does not go through the composable's `run()` — so a filter change
      // on the tab whose whole job is filtering would otherwise announce nothing and show stale rows in silence.
      expect(grid(w).attributes('aria-busy')).toBe('true')

      reading.resolve({ strings: [cancel()], total: 1, page: 1, pages: 1 })
      await flushPromises()
      expect(grid(w).attributes('aria-busy')).toBe('false')
    })

    it('says the page is gone rather than that the store is empty', () => {
      window.history.replaceState(null, '', '/admin/languages?tab=texts&page=40')
      const w = mountApp(props({ strings: { strings: [], total: 69, page: 40, pages: 2 } }))

      // The honest half of serving an out-of-range page as asked for: "there are no texts yet" under a pager
      // reading "page 40 of 2" is a lie about a store that holds 69 of them.
      expect(hook(w, 'empty').text()).toBe('Αυτή η σελίδα δεν υπάρχει πια. Γυρίστε στην προηγούμενη.')
      expect(hook(w, 'page').text()).toBe('Σελίδα 40 από 2')
    })

    it('carries the page the URL asked for into the pager', async () => {
      window.history.replaceState(null, '', '/admin/languages?tab=texts&page=3')
      const w = mountApp(props({ strings: firstPage({ page: 3, pages: 4 }) }))
      await flushPromises()

      expect(hook(w, 'page').text()).toBe('Σελίδα 3 από 4')
      // The props already answer for page 3, so nothing is fetched to find that out.
      expect(api.get).not.toHaveBeenCalled()

      api.get.mockResolvedValueOnce({ strings: [save()], total: 200, page: 4, pages: 4 })
      await hook(w, 'next').trigger('click')
      await flushPromises()

      expect(api.get).toHaveBeenCalledWith('/admin/api/strings?page=4')
      expect(params()).toEqual({ tab: 'texts', page: '4' })
    })
  })

  /**
   * A tab change unmounts the tab it leaves, and with it every bit of state that tab owned — `StringEditor`'s
   * drafts above all. The two refusal maps live up here and would otherwise outlive the controls and the values
   * they describe.
   */
  describe('leaving a tab', () => {
    it('toasts a translation refusal whose cell is gone: the tab click IS the blur that sent the write', async () => {
      const w = mountApp()
      await clickTab(w, 1)
      const answer = deferred()
      api.put.mockReturnValueOnce(answer.promise)
      const input = cellInput(w, 11, 4)
      await input.setValue('Cancel')
      input.trigger('blur') // leaving the field is what saves it...
      await clickTab(w, 0) // ...and this is the click that did it
      expect(grid(w).exists()).toBe(false)

      answer.reject(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { translation: 'Έως 2000 χαρακτήρες' }))
      await flushPromises()

      // No control is mounted to carry it, which is the one case a refusal may toast (as for the reorder arrows).
      expect(toast()).toBe('Έως 2000 χαρακτήρες')
      // And nothing is left behind to render against a value the owner never typed.
      await clickTab(w, 1)
      expect(cellError(w, 11, 4).exists()).toBe(false)
      expect(cellInput(w, 11, 4).element.value).toBe('')
    })

    /** The round trip, which a bare `tab !== TEXTS` check at answer time would wave through. */
    it('toasts it after a round trip too: the tab is back, but the grid that typed it is not', async () => {
      const w = mountApp()
      await clickTab(w, 1)
      const answer = deferred()
      api.put.mockReturnValueOnce(answer.promise)
      const input = cellInput(w, 11, 4)
      await input.setValue('Cancel')
      input.trigger('blur')
      await clickTab(w, 0)
      await clickTab(w, 1) // back on the tab, with the write still out and a fresh, empty grid

      answer.reject(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { translation: 'Έως 2000 χαρακτήρες' }))
      await flushPromises()

      expect(toast()).toBe('Έως 2000 χαρακτήρες')
      expect(cellError(w, 11, 4).exists()).toBe(false)
      expect(cellInput(w, 11, 4).element.value).toBe('')
    })

    it('drops a translation refusal the owner did see, because its text went with the grid', async () => {
      const w = mountApp()
      await clickTab(w, 1)
      api.put.mockRejectedValueOnce(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { translation: 'Έως 2000 χαρακτήρες' }))
      await type(w, 11, 4, 'Cancel')
      expect(cellError(w, 11, 4).text()).toBe('Έως 2000 χαρακτήρες')
      expect(cellInput(w, 11, 4).element.value).toBe('Cancel')

      await clickTab(w, 0)
      await clickTab(w, 1)

      // The draft died with the grid, so the cell is the server's again — and a red sentence over the server's
      // value would be pointing at something that was never refused.
      expect(cellInput(w, 11, 4).element.value).toBe('')
      expect(cellError(w, 11, 4).exists()).toBe(false)
    })

    it('does not greet the owner with a language refusal after a trip to Κείμενα', async () => {
      const w = mountApp()
      api.put.mockRejectedValueOnce(fail(409, 'conflict', 'Λείπει το όνομα σε 5 προϊόντα'))
      await inRow(w, 2, 'default').trigger('change')
      await flushPromises()
      expect(inRow(w, 2, 'default-refusal').exists()).toBe(true)

      await clickTab(w, 1)
      await clickTab(w, 0)

      expect(row(w, 2).find('[data-test="default-refusal"]').exists()).toBe(false)
    })
  })

  /**
   * The same thing a tab click does, done by the three controls that stay on the tab: each of them is reached by
   * LEAVING a cell, which is what sends the write, and each refetches the page under the answer. 69 strings over a
   * PAGE_SIZE of 50 is the live store, so the pager is on screen on day one.
   */
  describe('leaving a cell by moving the grid under it', () => {
    const paged = () => props({ strings: firstPage({ total: 69, pages: 2 }) })

    it('toasts a refusal whose cell the pager moved away: the Επόμενη click IS the blur that sent the write', async () => {
      const w = mountApp(paged())
      await clickTab(w, 1)
      const answer = deferred()
      api.put.mockReturnValueOnce(answer.promise)
      // Page 2 holds the other string, so the cell that was typed into is not on it.
      api.get.mockResolvedValueOnce({ strings: [save()], total: 69, page: 2, pages: 2 })
      const input = cellInput(w, 11, 4)
      await input.setValue('Cancel')
      input.trigger('blur') // leaving the field is what saves it...
      await hook(w, 'next').trigger('click') // ...and this is the click that did it
      await flushPromises()
      expect(hook(w, 'page').text()).toBe('Σελίδα 2 από 2')
      expect(cellInput(w, 11, 4).exists()).toBe(false)

      answer.reject(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { translation: 'Έως 2000 χαρακτήρες' }))
      await flushPromises()

      // Nothing on page 2 could render it, so it is said out loud rather than lost.
      expect(toast()).toBe('Έως 2000 χαρακτήρες')
      expect(w.findAll('[data-test^="error-"]')).toHaveLength(0)

      // And back on page 1 there is no red sentence beside a stored value nobody refused.
      api.get.mockResolvedValueOnce(firstPage({ total: 69, pages: 2 }))
      await hook(w, 'prev').trigger('click')
      await flushPromises()
      expect(cellInput(w, 11, 4).element.value).toBe('')
      expect(cellError(w, 11, 4).exists()).toBe(false)
    })

    it('toasts one whose rows the search box replaced, for the same reason', async () => {
      const w = mountApp(paged())
      await clickTab(w, 1)
      const answer = deferred()
      api.put.mockReturnValueOnce(answer.promise)
      api.get.mockResolvedValueOnce({ strings: [], total: 0, page: 1, pages: 1 })
      const input = cellInput(w, 11, 4)
      await input.setValue('Cancel')
      input.trigger('blur')
      await hook(w, 'search').setValue('ωωω') // the click into the search box blurred the cell
      await flushPromises()
      expect(cellInput(w, 11, 4).exists()).toBe(false)

      answer.reject(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { translation: 'Έως 2000 χαρακτήρες' }))
      await flushPromises()

      expect(toast()).toBe('Έως 2000 χαρακτήρες')
      expect(w.findAll('[data-test^="error-"]')).toHaveLength(0)
    })

    /**
     * The other half of the same rule, and the reason the check is per cell rather than per view: a search that
     * still matches the row keeps it on screen, and `StringEditor`'s reconcile keeps the draft of a cell nothing
     * changed — which is exactly what a refusal leaves behind. The message belongs under that input, not in a
     * toast that fades while the owner is looking at the field it is about.
     */
    it('renders the refusal in place when the new result still holds the cell that asked', async () => {
      const w = mountApp(paged())
      await clickTab(w, 1)
      const answer = deferred()
      api.put.mockReturnValueOnce(answer.promise)
      // One row back, and it is the row that was typed into.
      api.get.mockResolvedValueOnce({ strings: [cancel()], total: 1, page: 1, pages: 1 })
      const input = cellInput(w, 11, 4)
      await input.setValue('Cancel')
      input.trigger('blur')
      await hook(w, 'search').setValue('Ακύ') // the click into the search box is what blurred the cell
      await flushPromises()
      expect(hook(w, 'count').text()).toBe('1 κείμενο')
      // The draft survived the refetch, so the owner's own text is still in the field.
      expect(cellInput(w, 11, 4).element.value).toBe('Cancel')

      answer.reject(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { translation: 'Έως 2000 χαρακτήρες' }))
      await flushPromises()

      expect(cellError(w, 11, 4).text()).toBe('Έως 2000 χαρακτήρες')
      expect(cellInput(w, 11, 4).element.value).toBe('Cancel')
      expect(toast()).toBe('')
    })
  })
})
