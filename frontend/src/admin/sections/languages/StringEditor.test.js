import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import StringEditor from './StringEditor.vue'

/**
 * The real shapes (§1.4): `LanguageRow` for the columns, `StringRow` for the rows.
 *
 * Every language carries the same three progress totals — the editor reads none of them, and a fixture where each
 * had its own would invite a column to be identified by a number that happens to be unique.
 */
const progress = { interface: { done: 1, total: 2 }, items: { done: 1, total: 2 }, sections: { done: 1, total: 2 } }
const language = (over) => ({
  code: '', locale: '', nativeName: '', englishName: '', isActive: true, isDefault: false,
  position: 0, deletable: true, missingDefaultNames: 0, progress, ...over,
})

/** Greek: the source — the labels are already written in it, so it gets no column. */
const el = language({ id: 7, code: 'el', locale: 'el_GR', nativeName: 'Ελληνικά', englishName: 'Greek', isDefault: true, position: 0 })
/** German, French, English: the three columns, at positions 1, 2, 3 with ids 12, 5, 3 — ids strictly DESCENDING. */
const de = language({ id: 12, code: 'de', locale: 'de_DE', nativeName: 'Deutsch', englishName: 'German', position: 1 })
const fr = language({ id: 5, code: 'fr', locale: 'fr_FR', nativeName: 'Français', englishName: 'French', position: 2 })
const en = language({ id: 3, code: 'en', locale: 'en_EN', nativeName: 'English', englishName: 'English', position: 3 })
/**
 * Italian: inactive, and it holds a translation on every row — no column, and none of its text on screen.
 * Named `italian` and not `it`: `it` is the test function, and shadowing it hands the sort a language with no
 * position at all, which is how this fixture first reported the column order as the array's own.
 */
const italian = language({ id: 20, code: 'it', locale: 'it_IT', nativeName: 'Italiano', englishName: 'Italian', isActive: false, position: 4 })

const languages = [en, italian, de, el, fr]

/** A translated cell (de), an empty one (fr) and another translated one (en). */
const save = { id: 41, label: 'Αποθήκευση', isActive: true, translations: { 12: 'Speichern', 5: '', 3: 'Save', 20: 'Salva' } }
/** Nothing typed anywhere yet: the row ruling 4 is about. */
const table = { id: 8, label: 'Τραπέζι', isActive: true, translations: { 12: '', 5: '', 3: '', 20: '' } }
/** Retired, and its translations are real text that must survive on screen. */
const retired = { id: 60, label: 'Παλιό κείμενο', isActive: false, translations: { 12: 'Alt', 5: 'Vieux', 3: 'Old', 20: 'Vecchio' } }

// Ids 41, 8, 60: not sorted, and not the order any sort would produce. The server decided this order (retired last).
const strings = [save, table, retired]

const mountEditor = (over = {}) =>
  mount(StringEditor, {
    props: { strings, languages, sourceCode: 'el', total: 137, page: 1, pages: 3, q: '', only: '', busy: false, pending: [], errors: {}, ...over },
  })

const hook = (w, name) => w.find(`[data-test="${name}"]`)
const input = (w, stringId, languageId) => hook(w, `input-${stringId}-${languageId}`)
const rowIds = (w) => w.findAll('[data-test^="row-"]').map((r) => r.attributes('data-test'))
/** How many times a sentence is on the screen, whatever hook it renders under. */
const occurrences = (w, text) => w.text().split(text).length - 1

const blur = async (w, stringId, languageId, text) => {
  const field = input(w, stringId, languageId)
  if (text !== undefined) await field.setValue(text)
  await field.trigger('blur')
  return field
}

describe('StringEditor', () => {
  it('heads the label column and one column per non-source active language, in the back office order', () => {
    const w = mountEditor()
    expect(hook(w, 'head-label').text()).toBe('Κείμενο')
    // Positions 1, 2, 3 — ids 12, 5, 3. A column order taken from a `translations` object's keys would read 3, 5, 12.
    expect(w.findAll('[data-test^="head-code"]').map((s) => s.text())).toEqual(['de', 'fr', 'en'])
    expect(w.findAll('[data-test^="head-name"]').map((s) => s.text())).toEqual(['Deutsch', 'Français', 'English'])
  })

  it('gives the source language and an inactive language no column at all', () => {
    const w = mountEditor()
    expect(w.findAll('[data-test^="head-code"]').map((s) => s.text())).not.toContain('el')
    expect(w.findAll('[data-test^="head-code"]').map((s) => s.text())).not.toContain('it')
    // Not `w.text()`: the source note says the word Ελληνικά, and a search of the whole screen would find it there.
    expect(w.findAll('[data-test^="head-name"]').map((s) => s.text())).not.toContain('Ελληνικά')
    expect(w.text()).not.toContain('Italiano')
    // Italian holds 'Salva' on every row, and nothing on screen may be showing it.
    expect(w.text()).not.toContain('Salva')
    expect(input(w, 41, 20).exists()).toBe(false)
    expect(input(w, 41, 7).exists()).toBe(false)
    expect(w.findAll('[data-test^="input-"]')).toHaveLength(9)
  })

  it('lists one row per string in the order the server sent them, with the label on the left', () => {
    const w = mountEditor()
    expect(rowIds(w)).toEqual(['row-41', 'row-8', 'row-60'])
    expect(w.findAll('[data-test="label"]').map((s) => s.text())).toEqual(['Αποθήκευση', 'Τραπέζι', 'Παλιό κείμενο'])
    // The same rows in another order are listed in that other order: the paging and the sort are the server's.
    expect(rowIds(mountEditor({ strings: [retired, save, table] }))).toEqual(['row-60', 'row-41', 'row-8'])
  })

  it('fills each input from its own language, looked up by id and never by column position', () => {
    const w = mountEditor()
    expect(input(w, 41, 12).element.value).toBe('Speichern')
    expect(input(w, 41, 5).element.value).toBe('')
    expect(input(w, 41, 3).element.value).toBe('Save')
    expect(input(w, 60, 12).element.value).toBe('Alt')
    expect(input(w, 60, 5).element.value).toBe('Vieux')
    expect(input(w, 60, 3).element.value).toBe('Old')
    expect(input(w, 8, 12).element.value).toBe('')
  })

  it('names each input with its language and its label', () => {
    const w = mountEditor()
    expect(input(w, 8, 12).attributes('aria-label')).toBe('Deutsch · Τραπέζι')
    expect(input(w, 41, 3).attributes('aria-label')).toBe('English · Αποθήκευση')
  })

  it('emits translate once, with the trimmed text, for the cell that was typed into', async () => {
    const w = mountEditor()
    await blur(w, 8, 12, '  Tisch  ')
    expect(w.emitted('translate')).toEqual([[{ stringId: 8, languageId: 12, text: 'Tisch' }]])
    // And the field now shows what was sent, not the whitespace around it.
    expect(input(w, 8, 12).element.value).toBe('Tisch')
  })

  it('emits an empty text for a cleared translation, which is how a translation is deleted', async () => {
    const w = mountEditor()
    await blur(w, 41, 12, '')
    expect(w.emitted('translate')).toEqual([[{ stringId: 41, languageId: 12, text: '' }]])
  })

  it('emits nothing when a value has not changed — the blank cell that would delete a real translation', async () => {
    const w = mountEditor()
    // Every cell in the grid, blurred without being touched: the page may not have caught up, and an empty cell
    // that emitted '' would delete the translation the owner cannot yet see.
    for (const row of [41, 8, 60]) for (const id of [12, 5, 3]) await blur(w, row, id)
    expect(w.emitted('translate')).toBeUndefined()
    // Retyping what is already stored, and the same text with whitespace around it, are both unchanged.
    await blur(w, 41, 12, 'Speichern')
    await blur(w, 41, 12, '  Speichern  ')
    await blur(w, 8, 5, '   ')
    expect(w.emitted('translate')).toBeUndefined()
    // And the field is left showing exactly what is stored, not the whitespace that was typed around it.
    expect(input(w, 41, 12).element.value).toBe('Speichern')
    expect(input(w, 8, 5).element.value).toBe('')
  })

  /*
   * The lifecycle this tab is actually about: an answer landing while the owner is still typing. Vue force-patches
   * the `value` DOM property on EVERY re-render of an input — `patchProp` is called when `next !== prev || key ===
   * 'value'`, and `patchDOMProp` then assigns `el.value` — so a cell with no draft of its own is overwritten by
   * any re-render at all: a `pending` change, an `errors` change, a row patched in next door.
   */
  it('keeps what is being typed when the cell next door gets its answer', async () => {
    const w = mountEditor()
    const field = input(w, 8, 12)
    field.element.value = 'Tisch'
    await field.trigger('input')

    // The sibling's write goes out and lands: two re-renders, and a new `strings` array with one row replaced.
    await w.setProps({ pending: ['41:5'] })
    await w.setProps({ pending: [], strings: [{ ...save, translations: { ...save.translations, 5: 'Enregistrer' } }, table, retired] })

    expect(input(w, 8, 12).element.value).toBe('Tisch')
    await blur(w, 8, 12)
    expect(w.emitted('translate')).toEqual([[{ stringId: 8, languageId: 12, text: 'Tisch' }]])
  })

  it('shows the text it sent for as long as the write is out, and keeps it when the write is refused', async () => {
    const w = mountEditor()
    await blur(w, 41, 12, 'Sichern')
    expect(w.emitted('translate')).toEqual([[{ stringId: 41, languageId: 12, text: 'Sichern' }]])

    // The write is out: the field must not flash back to the stored text for the duration of its own save.
    await w.setProps({ pending: ['41:12'] })
    expect(input(w, 41, 12).element.value).toBe('Sichern')

    // Refused: the owner's text stays in front of them, which is the only thing the message beside it can be about.
    await w.setProps({ pending: [], errors: { '41:12': 'Η μετάφραση είναι πολύ μεγάλη' } })
    expect(input(w, 41, 12).element.value).toBe('Sichern')
    expect(hook(w, 'cell-41-12').find('[data-test="error-41-12"]').exists()).toBe(true)
  })

  /*
   * Ruling 4's own scenario, now from the draft's side. A cell can read blank because the rows were fetched for the
   * column set that was active then; the owner types into that blank and clears it; the reload Task 10 starts lands
   * with the real translation. A draft that only died when the stored text MATCHED it would hide that arrival and
   * then delete it on the next blur — so a draft must also die when the stored text MOVES away from where the
   * draft started.
   */
  it('hands the cell back when the stored text moves under an empty draft', async () => {
    const w = mountEditor()
    const field = input(w, 8, 5)
    expect(field.element.value).toBe('')
    field.element.value = 'Tab'
    await field.trigger('input')
    field.element.value = ''
    await field.trigger('input')

    await w.setProps({ strings: [save, { ...table, translations: { ...table.translations, 5: 'Table' } }, retired] })
    expect(input(w, 8, 5).element.value).toBe('Table')
    // And the blank is gone, so the blur that follows cannot send '' over it.
    await blur(w, 8, 5)
    expect(w.emitted('translate')).toBeUndefined()
  })

  it('hands the cell back when a newly activated column brings the reload that fills it', async () => {
    // French inactive to begin with: two columns, and this page of rows was fetched for those two.
    const w = mountEditor({ languages: [en, italian, de, el, { ...fr, isActive: false }] })
    expect(w.findAll('[data-test^="head-code"]').map((c) => c.text())).toEqual(['de', 'en'])
    const field = input(w, 8, 12)
    field.element.value = 'Tisc'
    await field.trigger('input')
    field.element.value = ''
    await field.trigger('input')

    // French is activated; the composable re-reads the page because the column set changed.
    await w.setProps({
      languages,
      strings: [save, { ...table, translations: { ...table.translations, 12: 'Tisch' } }, retired],
    })
    expect(input(w, 8, 12).element.value).toBe('Tisch')
    await blur(w, 8, 12)
    expect(w.emitted('translate')).toBeUndefined()
  })

  it('keeps a refused text over a reload that changed nothing, so its message still has something to point at', async () => {
    const w = mountEditor()
    await blur(w, 41, 12, 'Sichern')
    await w.setProps({ errors: { '41:12': 'Η μετάφραση είναι πολύ μεγάλη' } })
    // A new array, the same stored values: the server has not moved, so the owner's text is still theirs.
    await w.setProps({ strings: [{ ...save }, { ...table }, { ...retired }] })
    expect(input(w, 41, 12).element.value).toBe('Sichern')
  })

  it('does not send a refused text a second time on a bare blur, and still sends the next edit', async () => {
    const w = mountEditor()
    await blur(w, 41, 12, 'Sichern')
    await w.setProps({ errors: { '41:12': 'Η μετάφραση είναι πολύ μεγάλη' } })

    // Focus and leave, nothing typed: the server has already answered this text, and the stored value may have
    // moved since — re-sending it would overwrite that on a tab-through.
    await blur(w, 41, 12)
    await blur(w, 41, 12)
    expect(w.emitted('translate')).toHaveLength(1)

    // A further edit is a new thing to say, and it is sent.
    await blur(w, 41, 12, 'Sichern!')
    expect(w.emitted('translate')).toHaveLength(2)
    expect(w.emitted('translate')[1]).toEqual([{ stringId: 41, languageId: 12, text: 'Sichern!' }])
  })

  it('hands the cell back to the server once the write has landed', async () => {
    const w = mountEditor()
    await blur(w, 8, 12, 'Tisch')
    const saved = { ...table, translations: { ...table.translations, 12: 'Tisch' } }
    await w.setProps({ strings: [save, saved, retired] })
    expect(input(w, 8, 12).element.value).toBe('Tisch')

    // The typing is no longer owed to anyone, so a later answer — another tab, a re-read — is shown as it arrives.
    await w.setProps({ strings: [save, { ...table, translations: { ...table.translations, 12: 'Tafel' } }, retired] })
    expect(input(w, 8, 12).element.value).toBe('Tafel')
  })

  it('leaves unsaved typing behind with the page it was typed on', async () => {
    const w = mountEditor()
    const field = input(w, 8, 12)
    field.element.value = 'Tisch'
    await field.trigger('input')
    // A page away and back: the row is a different row of the store now, and nothing was ever sent for it.
    await w.setProps({ strings: [save] })
    await w.setProps({ strings })
    expect(input(w, 8, 12).element.value).toBe('')
  })

  it('refuses a pending cell at the keyboard rather than swallowing what is typed into it', () => {
    const w = mountEditor({ pending: ['41:5'] })
    const cell = input(w, 41, 5)
    // readonly, never disabled: it keeps focus and stays in the tab order, and the refusal is visible as it is typed.
    expect(cell.attributes('readonly')).toBeDefined()
    expect(cell.element.readOnly).toBe(true)
    expect(cell.element.disabled).toBe(false)
    expect(input(w, 8, 5).element.readOnly).toBe(false)
  })

  it('shows a pending cell as working, aria-disabled but not disabled, and ignores what is typed into it', async () => {
    const w = mountEditor({ pending: ['41:5'] })
    const cell = input(w, 41, 5)
    expect(cell.attributes('aria-disabled')).toBe('true')
    expect(cell.attributes('aria-busy')).toBe('true')
    // NOT disabled: a disabled input drops focus, and the owner loses their place in the grid they are typing across.
    expect(cell.attributes('disabled')).toBeUndefined()
    expect(cell.element.disabled).toBe(false)
    expect(hook(w, 'cell-41-5').classes()).toContain('is-pending')

    await blur(w, 41, 5, 'Enregistrer')
    expect(w.emitted('translate')).toBeUndefined()
  })

  it('leaves every other cell alone while one is pending', async () => {
    const w = mountEditor({ pending: ['41:5'] })
    expect(input(w, 41, 12).attributes('aria-disabled')).toBeUndefined()
    expect(input(w, 8, 5).attributes('aria-disabled')).toBeUndefined()
    expect(w.findAll('.is-pending')).toHaveLength(1)
    await blur(w, 8, 5, 'Table')
    expect(w.emitted('translate')).toEqual([[{ stringId: 8, languageId: 5, text: 'Table' }]])
  })

  it('renders a field error against that one cell, and nowhere else', () => {
    const message = 'Η μετάφραση είναι πολύ μεγάλη'
    const w = mountEditor({ errors: { '8:12': message } })
    const cell = hook(w, 'cell-8-12')
    // Inside its own cell, not merely somewhere on the page: a refusal rendered away from its control is a refusal
    // nobody reads, and every other assertion here holds just as well for a block above the table head.
    const error = cell.find('[data-test="error-8-12"]')
    expect(error.exists()).toBe(true)
    expect(error.text()).toBe(message)
    expect(cell.classes()).toContain('is-error')
    expect(input(w, 8, 12).attributes('aria-invalid')).toBe('true')
    expect(input(w, 8, 12).attributes('aria-describedby')).toBe(error.attributes('id'))
    // Once on the screen, under the control that caused it — not under the table, and not on the row's other cells.
    expect(occurrences(w, message)).toBe(1)
    expect(w.findAll('[data-test^="error-"]')).toHaveLength(1)
    expect(input(w, 8, 5).attributes('aria-invalid')).toBe('false')
    expect(input(w, 8, 5).attributes('aria-describedby')).toBeUndefined()
    expect(input(w, 41, 12).attributes('aria-invalid')).toBe('false')
  })

  it('mutes a retired string and says nothing uses it, with its translations intact and editable', async () => {
    const w = mountEditor()
    const row = hook(w, 'row-60')
    expect(row.classes()).toContain('is-retired')
    expect(row.find('[data-test="retired"]').text()).toBe('Δεν χρησιμοποιείται πια σε καμία οθόνη')
    expect(occurrences(w, 'Δεν χρησιμοποιείται πια σε καμία οθόνη')).toBe(1)
    expect(hook(w, 'row-41').classes()).not.toContain('is-retired')
    expect(hook(w, 'row-41').find('[data-test="retired"]').exists()).toBe(false)
    // Its text is still there and still saves: a retired string can come back, and the typing survives with it.
    expect(input(w, 60, 5).element.value).toBe('Vieux')
    expect(input(w, 60, 5).attributes('aria-disabled')).toBeUndefined()
    await blur(w, 60, 5, 'Ancien')
    expect(w.emitted('translate')).toEqual([[{ stringId: 60, languageId: 5, text: 'Ancien' }]])
  })

  it('emits the filter the API accepts, and marks the one in force', async () => {
    const w = mountEditor()
    const buttons = w.findAll('[data-test="filters"] button')
    expect(buttons.map((b) => b.text())).toEqual(['Όλα', 'Χωρίς μετάφραση'])
    expect(buttons[0].attributes('aria-selected')).toBe('true')

    await buttons[1].trigger('click')
    await buttons[0].trigger('click')
    // Ruling 5, pinned here: `''`, `all` and `untranslated` are the only values the API answers, and these are the
    // two this component can emit. (A `toContain` over the legal set on top of this could never fail — any value
    // that broke it broke the toEqual first.)
    expect(w.emitted('update:only')).toEqual([['untranslated'], ['all']])

    const filtered = mountEditor({ only: 'untranslated' })
    const marked = filtered.findAll('[data-test="filters"] button')
    expect(marked[1].attributes('aria-selected')).toBe('true')
    expect(marked[0].attributes('aria-selected')).toBe('false')
  })

  it('emits the search as it is typed, and shows what was searched for', async () => {
    const w = mountEditor({ q: 'σαλ' })
    const field = hook(w, 'search')
    expect(field.element.value).toBe('σαλ')
    // `input` alone, never setValue(): that helper fires `change` as well (for `v-model.lazy`), so a component
    // that only listened for `change` — a search that waits for the field to be left — would pass unnoticed.
    field.element.value = 'σαλάτα'
    await field.trigger('input')
    expect(w.emitted('update:q')).toEqual([['σαλάτα']])
  })

  it('counts the whole result, not the rows on this page', () => {
    // 137 matches, 3 rows on screen: a count taken from `strings.length` would read "3 κείμενα".
    expect(hook(mountEditor(), 'count').text()).toBe('137 κείμενα')
    expect(hook(mountEditor({ total: 1, strings: [save] }), 'count').text()).toBe('1 κείμενο')
  })

  it('pages with the page it is asking for, and never past either end', async () => {
    const w = mountEditor({ page: 2, pages: 5 })
    expect(hook(w, 'page').text()).toBe('Σελίδα 2 από 5')
    await hook(w, 'prev').trigger('click')
    await hook(w, 'next').trigger('click')
    expect(w.emitted('update:page')).toEqual([[1], [3]])

    const first = mountEditor({ page: 1, pages: 5 })
    expect(hook(first, 'prev').attributes('disabled')).toBeDefined()
    await hook(first, 'prev').trigger('click')
    expect(first.emitted('update:page')).toBeUndefined()

    const last = mountEditor({ page: 5, pages: 5 })
    expect(hook(last, 'next').attributes('disabled')).toBeDefined()
    await hook(last, 'next').trigger('click')
    expect(last.emitted('update:page')).toBeUndefined()
  })

  it('hides the pager when everything fits on one page', () => {
    expect(hook(mountEditor({ page: 1, pages: 1 }), 'page').exists()).toBe(false)
  })

  it('says what the empty result is empty of', () => {
    const empty = (over) => hook(mountEditor({ strings: [], total: 0, ...over }), 'empty').text()
    expect(empty()).toBe('Δεν υπάρχουν κείμενα ακόμη.')
    expect(empty({ only: 'untranslated' })).toBe('Όλα τα κείμενα έχουν μετάφραση.')
    // The search is the narrower answer: it names what was typed, and it is what the owner changed last.
    expect(empty({ q: 'ωωω' })).toBe('Δεν βρέθηκε τίποτα για «ωωω».')
    expect(empty({ q: 'ωωω', only: 'untranslated' })).toBe('Δεν βρέθηκε τίποτα για «ωωω».')
    expect(mountEditor({ strings: [], total: 0 }).findAll('[data-test^="row-"]')).toHaveLength(0)
  })

  /**
   * A page past the end is empty although the store is not, and the page action serves one as asked for rather
   * than clamping it, so this is reachable from a hand-edited `?page=`. It answers before the search and before
   * the filter because it is the one true thing about the result: there may well be matches, one page back.
   */
  it('says the page is gone, not that there is nothing to translate', () => {
    const empty = (over) => hook(mountEditor({ strings: [], total: 69, page: 40, pages: 2, ...over }), 'empty').text()
    expect(empty()).toBe('Αυτή η σελίδα δεν υπάρχει πια. Γυρίστε στην προηγούμενη.')
    expect(empty({ q: 'ωωω' })).toBe('Αυτή η σελίδα δεν υπάρχει πια. Γυρίστε στην προηγούμενη.')
    expect(empty({ only: 'untranslated' })).toBe('Αυτή η σελίδα δεν υπάρχει πια. Γυρίστε στην προηγούμενη.')
    // The last page itself is not gone, however empty a filter has left it.
    expect(hook(mountEditor({ strings: [], total: 0, page: 2, pages: 2 }), 'empty').text()).toBe('Δεν υπάρχουν κείμενα ακόμη.')
  })

  /**
   * The gone page's only way back. `pages > 1` already holds in the test above, so the `page > pages` clause was
   * doing nothing there — and it is the whole thing here: one page of results and a hand-edited `?page=2` leaves a
   * grid saying "this page no longer exists" with no control on screen to leave it by.
   */
  it('keeps the pager on a page that no longer exists, even where the result is a single page', async () => {
    const w = mountEditor({ strings: [], total: 69, page: 2, pages: 1 })
    expect(hook(w, 'page').text()).toBe('Σελίδα 2 από 1')
    expect(hook(w, 'empty').text()).toBe('Αυτή η σελίδα δεν υπάρχει πια. Γυρίστε στην προηγούμενη.')
    await hook(w, 'prev').trigger('click')
    expect(w.emitted('update:page')).toEqual([[1]])
  })

  /** The cap on `prev`, which is what "walks back in one click rather than thirty-eight" means. */
  it('walks back from a hand-edited ?page=40 to the last page there is, in one click', async () => {
    const w = mountEditor({ strings: [], total: 69, page: 40, pages: 2 })
    await hook(w, 'prev').trigger('click')
    expect(w.emitted('update:page')).toEqual([[2]])
  })

  it('asks for a language instead of a grid when nothing is active to translate into', () => {
    const w = mountEditor({ languages: [el, italian] })
    expect(hook(w, 'no-languages').text()).toBe('Δεν υπάρχει ενεργή γλώσσα για μετάφραση. Προσθέστε ή ενεργοποιήστε μία στις Γλώσσες.')
    expect(w.findAll('[data-test^="input-"]')).toHaveLength(0)
    expect(w.findAll('[data-test^="row-"]')).toHaveLength(0)
    // And no toolbar over the top of it: a filter over nothing, a search that would answer nothing, and a count of
    // 137 texts nobody on this screen can type into.
    for (const name of ['count', 'search', 'filters', 'source-note', 'grid', 'page']) expect(hook(w, name).exists()).toBe(false)
  })

  it('says once that the labels are Greek and that a field saves when it is left', () => {
    const w = mountEditor()
    expect(hook(w, 'source-note').text()).toBe(
      'Τα κείμενα είναι γραμμένα στα Ελληνικά και μεταφράζονται στις παρακάτω γλώσσες. Αποθηκεύονται μόλις φύγετε από το πεδίο.'
    )
    expect(occurrences(w, 'Αποθηκεύονται μόλις φύγετε από το πεδίο.')).toBe(1)
  })

  it('survives a null pending or errors prop, which a prop default does not cover', async () => {
    const w = mountEditor({ pending: null, errors: null })
    expect(w.findAll('[data-test^="input-"]')).toHaveLength(9)
    expect(input(w, 41, 12).element.readOnly).toBe(false)
    await blur(w, 8, 12, 'Tisch')
    expect(w.emitted('translate')).toEqual([[{ stringId: 8, languageId: 12, text: 'Tisch' }]])
  })

  it('tells assistive technology when a write is out, and keeps every input live', () => {
    const w = mountEditor({ busy: true })
    expect(hook(w, 'grid').attributes('aria-busy')).toBe('true')
    expect(mountEditor().find('[data-test="grid"]').attributes('aria-busy')).toBe('false')
    for (const field of w.findAll('[data-test^="input-"]')) expect(field.element.disabled).toBe(false)
  })
})
