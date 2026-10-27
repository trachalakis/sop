import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import LanguageList from './LanguageList.vue'

/**
 * The real `LanguageRow` shape (§1.4). Every row carries the same three totals, because the three things the API
 * counts are the same for every language — a fixture where each language has its own denominator could hide a bar
 * reading another row's numbers.
 */
const progress = (iface, items, sections) => ({
  interface: { done: iface, total: 500 },
  items: { done: items, total: 12 },
  sections: { done: sections, total: 3 },
})

/** Greek: the source language, complete, holds translations (so not deletable), not the default. */
const el = {
  id: 7, code: 'el', locale: 'el_GR', nativeName: 'Ελληνικά', englishName: 'Greek',
  isActive: true, isDefault: false, position: 0, deletable: false, missingDefaultNames: 0,
  progress: progress(500, 12, 3),
}
/** English: the default, half translated. */
const en = {
  id: 3, code: 'en', locale: 'en_EN', nativeName: 'English', englishName: 'English',
  isActive: true, isDefault: true, position: 1, deletable: false, missingDefaultNames: 0,
  progress: progress(250, 6, 3),
}
/** German: one text short of complete — 514/515 rounds to 100%, and must not read as finished. */
const de = {
  id: 12, code: 'de', locale: 'de_DE', nativeName: 'Deutsch', englishName: 'German',
  isActive: true, isDefault: false, position: 2, deletable: true, missingDefaultNames: 0,
  progress: progress(499, 12, 3),
}
/** French: nothing translated, and four menu names missing — the make-default refusal, before the click. */
const fr = {
  id: 5, code: 'fr', locale: 'fr_FR', nativeName: 'Français', englishName: 'French',
  isActive: true, isDefault: false, position: 3, deletable: true, missingDefaultNames: 4,
  progress: progress(0, 0, 0),
}
/** Italian: inactive. */
const italian = {
  id: 20, code: 'it', locale: 'it_IT', nativeName: 'Italiano', englishName: 'Italian',
  isActive: false, isDefault: false, position: 4, deletable: true, missingDefaultNames: 0,
  progress: progress(100, 1, 0),
}

// Positions 2, 4, 0, 3, 1 and ids 12, 20, 7, 5, 3: neither the array order nor the ids are the display order.
const all = [de, italian, el, fr, en]
const order = ['row-7', 'row-3', 'row-12', 'row-5', 'row-20']

const mountList = (over = {}) => mount(LanguageList, { props: { languages: all, sourceCode: 'el', busy: false, ...over } })
const rowIds = (w) => w.findAll('[data-test^="row-"]').map((r) => r.attributes('data-test'))
const row = (w, id) => w.find(`[data-test="row-${id}"]`)

describe('LanguageList', () => {
  it('heads the five columns of the Γλώσσες tab, in the spec order', () => {
    expect(mountList().findAll('.bo-table__head [data-test="head"]').map((s) => s.text()))
      .toEqual(['Σειρά', 'Γλώσσα', 'Προεπιλογή', 'Κατάσταση', 'Μεταφράσεις', ''])
  })

  it('lists the rows by position, whatever order they arrive in and whatever their ids are', () => {
    expect(rowIds(mountList())).toEqual(order)
    // Same rows, a different array order: the display order is the positions', not the caller's.
    expect(rowIds(mountList({ languages: [en, fr, de, el, italian] }))).toEqual(order)
  })

  it('shows the code, the native name and the English name of a language', () => {
    const w = mountList()
    expect(row(w, 12).find('[data-test="code"]').text()).toBe('de')
    expect(row(w, 12).find('[data-test="native"]').text()).toBe('Deutsch')
    expect(row(w, 12).find('[data-test="english"]').text()).toBe('German')
    expect(row(w, 5).find('[data-test="native"]').text()).toBe('Français')
    expect(row(w, 5).find('[data-test="english"]').text()).toBe('French')
  })

  it('draws each bar at its own percentage, with the tone and the text of what is missing', () => {
    const w = mountList()
    const bar = (id) => row(w, id).find('.bo-progress__bar')
    const pct = (id) => row(w, id).find('[data-test="percent"]').text()
    const text = (id) => row(w, id).find('[data-test="progress-text"]').text()

    expect(pct(7)).toBe('100%')
    expect(text(7)).toBe('Ολοκληρωμένη · 515 κείμενα')
    expect(bar(7).classes()).toContain('bo-progress__bar--good')
    expect(bar(7).attributes('style')).toContain('width: 100%')

    expect(pct(3)).toBe('50%')
    expect(text(3)).toBe('256 από 515 κείμενα λείπουν · διεπαφή 250/500, προϊόντα 6/12')
    expect(bar(3).classes()).toContain('bo-progress__bar--bad')
    expect(bar(3).attributes('style')).toContain('width: 50%')

    expect(pct(20)).toBe('20%')
    expect(text(20)).toBe('414 από 515 κείμενα λείπουν · διεπαφή 100/500, προϊόντα 1/12, κατηγορίες 0/3')
    expect(bar(20).classes()).toContain('bo-progress__bar--bad')

    expect(pct(5)).toBe('0%')
    expect(text(5)).toBe('515 από 515 κείμενα λείπουν · διεπαφή 0/500, προϊόντα 0/12, κατηγορίες 0/3')
    expect(bar(5).attributes('style')).toContain('width: 0%')
  })

  it('caps a language that is one text short at 99%, and never calls it complete', () => {
    const w = mountList()
    // 514 of 515 rounds to 100: the row shows 99% and says what is left.
    expect(row(w, 12).find('[data-test="percent"]').text()).toBe('99%')
    expect(row(w, 12).find('[data-test="progress-text"]').text()).toBe('1 από 515 κείμενα λείπει · διεπαφή 499/500')
    expect(row(w, 12).find('.bo-progress__bar').classes()).toContain('bo-progress__bar--warn')
    expect(row(w, 12).text()).not.toContain('Ολοκληρωμένη')
  })

  it('names the bar for assistive technology and reports its value', () => {
    const bar = row(mountList(), 12).find('[role="progressbar"]')
    expect(bar.attributes('aria-label')).toBe('Πρόοδος μετάφρασης · Deutsch')
    expect(bar.attributes('aria-valuenow')).toBe('99')
    expect(bar.attributes('aria-valuemax')).toBe('100')
  })

  it('checks the default row\'s radio and no other', () => {
    const w = mountList()
    expect(row(w, 3).find('[data-test="default"]').element.checked).toBe(true)
    for (const id of [7, 12, 5, 20]) {
      expect(row(w, id).find('[data-test="default"]').element.checked, `row ${id}`).toBe(false)
    }
  })

  it('is one radio group: every row\'s radio is a real one and they share a name, so the keyboard walks them', () => {
    const w = mountList()
    const radios = w.findAll('[data-test="default"]')
    expect(radios).toHaveLength(5)
    for (const radio of radios) {
      expect(radio.element.tagName).toBe('INPUT')
      expect(radio.attributes('type')).toBe('radio')
      expect(radio.attributes('name')).toBe('bo-default-language')
      // Not one of them is disabled — least of all the checked one, which is the group's only tab stop. Disabling
      // it is the one change that would quietly undo the keyboard fix.
      expect(radio.attributes('disabled'), radio.attributes('aria-label')).toBeUndefined()
    }
  })

  it('keeps the radios live while a write is out, because setDefault does not decline one', () => {
    const w = mountList({ busy: true })
    for (const radio of w.findAll('[data-test="default"]')) expect(radio.attributes('disabled')).toBeUndefined()
  })

  it('puts the dot back where the props say it is when the click is refused', async () => {
    const w = mountList()
    const checked = () => w.findAll('[data-test="default"]').map((r) => r.element.checked)
    const marked = () => w.findAll('.bo-lang__radio').map((l) => l.classes().includes('is-on'))
    // el, en (the default), de, fr, it.
    expect(checked()).toEqual([false, true, false, false, false])

    await row(w, 12).find('[data-test="default"]').setValue()
    expect(w.emitted('default')).toEqual([[12]])
    await w.setProps({ refusals: { default: { id: 12, message: 'Λείπει το όνομα σε 4 προϊόντα' } } })
    // The write was refused, so no language changed: the dot and the label must still agree, and both on English.
    expect(checked()).toEqual([false, true, false, false, false])
    expect(marked()).toEqual([false, true, false, false, false])
    expect(row(w, 3).find('[data-test="default-cell"]').text()).toContain('Προεπιλογή')

    // A payload that does move the default moves the dot with it.
    await w.setProps({ languages: all.map((l) => ({ ...l, isDefault: l.id === 12 })), refusals: {} })
    expect(checked()).toEqual([false, false, true, false, false])
    expect(marked()).toEqual([false, false, true, false, false])
  })

  it('names each radio after its language, never after the action, so the checked one reads as a state', () => {
    const w = mountList()
    expect(row(w, 12).find('[data-test="default"]').attributes('aria-label')).toBe('Deutsch')
    expect(row(w, 3).find('[data-test="default"]').attributes('aria-label')).toBe('English')
    // The imperative was what the checked row used to announce: "set English as default, checked". It survives as
    // a hover hint where it is still an action, and nowhere on the row that is already the default.
    expect(w.text()).not.toContain('Ορισμός της')
    expect(row(w, 12).find('.bo-lang__radio').attributes('title')).toBe('Ορισμός της Deutsch ως προεπιλογής')
    expect(row(w, 3).find('.bo-lang__radio').attributes('title')).toBeUndefined()
    expect(row(w, 3).find('[data-test="default-cell"]').text()).toContain('Προεπιλογή')
  })

  it('emits the default once with the id of the row chosen, and nothing for the row already default', async () => {
    const w = mountList()
    await row(w, 12).find('[data-test="default"]').setValue()
    expect(w.emitted('default')).toEqual([[12]])
    await row(w, 3).find('[data-test="default"]').trigger('change')
    expect(w.emitted('default')).toEqual([[12]])
  })

  it('leaves the default row no switch and no ×, and says the default stays active', () => {
    const w = mountList()
    expect(row(w, 3).find('[data-test="active"]').exists()).toBe(false)
    expect(row(w, 3).find('[data-test="remove"]').exists()).toBe(false)
    expect(row(w, 3).find('[data-test="default-active"]').text()).toBe('Η προεπιλεγμένη γλώσσα μένει ενεργή')
    // A row that is not the default has both.
    expect(row(w, 12).find('[data-test="active"]').exists()).toBe(true)
    expect(row(w, 12).find('[data-test="remove"]').exists()).toBe(true)
  })

  it('shows the active switch as it stands and emits the value asked for', async () => {
    const w = mountList()
    const on = row(w, 12).find('[data-test="active"]')
    const off = row(w, 20).find('[data-test="active"]')
    expect(on.attributes('aria-checked')).toBe('true')
    expect(on.text()).toBe('Ενεργή')
    expect(on.attributes('aria-label')).toBe('Ενεργή · Deutsch')
    expect(off.attributes('aria-checked')).toBe('false')
    expect(off.text()).toBe('Ανενεργή')
    await on.trigger('click')
    await off.trigger('click')
    expect(w.emitted('save')).toEqual([[{ id: 12, isActive: false }], [{ id: 20, isActive: true }]])
  })

  it('fades an inactive row and leaves an active one alone', () => {
    const w = mountList()
    expect(row(w, 20).classes()).toContain('is-faded')
    expect(row(w, 12).classes()).not.toContain('is-faded')
  })

  it('offers the × only on a deletable row, and says why where there is none', () => {
    const w = mountList()
    const deletable = w.findAll('[data-test="remove"]').map((b) => b.attributes('aria-label'))
    expect(deletable).toEqual(['Αφαίρεση Deutsch', 'Αφαίρεση Français', 'Αφαίρεση Italiano'])
    // Greek holds translations: no button at all, and the row says what to do instead.
    expect(row(w, 7).find('[data-test="remove"]').exists()).toBe(false)
    expect(row(w, 7).find('[data-test="not-deletable"]').attributes('title'))
      .toBe('Έχει μεταφράσεις ή είναι η προεπιλογή — απενεργοποιήστε την αντί να την αφαιρέσετε')
    expect(row(w, 12).find('[data-test="not-deletable"]').exists()).toBe(false)
  })

  /**
   * The same trap `ScopeTable`'s chips are tested against: a `title` on a non-focusable span is a hover
   * affordance, and on this row it was the ONLY place the explanation lived — so a screen reader reached the end
   * of the row, read an em dash and had nothing else to say about a missing button. The sentence is rendered.
   */
  it('gives the row with no × its explanation in text, not only in a hover', () => {
    const cell = row(mountList(), 7).find('[data-test="not-deletable"]')
    expect(cell.find('[data-test="not-deletable-why"]').text())
      .toBe('Έχει μεταφράσεις ή είναι η προεπιλογή — απενεργοποιήστε την αντί να την αφαιρέσετε')
    // Off screen, because the dash is the design and 81 characters do not fit a 44px column.
    expect(cell.find('[data-test="not-deletable-why"]').classes()).toContain('bo-sr-only')
    // And the dash itself is hidden from the reader that now has the sentence: it would read "— Έχει μεταφράσεις…".
    expect(cell.find('[aria-hidden="true"]').text()).toBe('—')
  })

  it('asks before removing, beside the row it would remove, and emits once', async () => {
    const w = mountList()
    await row(w, 12).find('[data-test="remove"]').trigger('click')
    expect(w.emitted('remove')).toBeUndefined()
    const band = w.find('[data-test="band-12"]')
    expect(band.find('.bo-confirm__title').text()).toBe('Αφαίρεση της γλώσσας «Deutsch»;')
    expect(band.find('.bo-confirm__hint').text()).toBe('Δεν έχει καμία μετάφραση· μπορείτε να την προσθέσετε ξανά οποτεδήποτε.')
    expect(band.find('.bo-btn--danger').text()).toBe('Αφαίρεση')
    expect(w.find('[data-test="band-5"]').exists()).toBe(false)
    await band.find('.bo-btn--danger').trigger('click')
    expect(w.emitted('remove')).toEqual([[12]])
  })

  it('keeps the language when Διατήρηση is clicked, and asks about one row at a time', async () => {
    const w = mountList()
    await row(w, 12).find('[data-test="remove"]').trigger('click')
    await w.find('[data-test="band-12"] .bo-btn--outline').trigger('click')
    expect(w.emitted('remove')).toBeUndefined()
    expect(w.find('[data-test="band-12"]').exists()).toBe(false)
    await row(w, 12).find('[data-test="remove"]').trigger('click')
    await row(w, 5).find('[data-test="remove"]').trigger('click')
    expect(w.find('[data-test="band-12"]').exists()).toBe(false)
    expect(w.find('[data-test="band-5"]').exists()).toBe(true)
  })

  it('warns about the names a make-default would need before the radio is clicked, with the count', () => {
    const w = mountList()
    const warning = row(w, 5).find('[data-test="missing-names"]')
    expect(warning.text()).toBe('Λείπει το όνομα σε 4 προϊόντα ή κατηγορίες — συμπληρώστε τα πριν την ορίσετε προεπιλογή')
    // It is in the cell the radio is in, once, and not somewhere else on the row.
    expect(row(w, 5).find('[data-test="default-cell"]').text()).toContain('Λείπει το όνομα σε 4')
    expect(row(w, 5).findAll('[data-test="missing-names"]')).toHaveLength(1)
    expect(w.emitted('default')).toBeUndefined()
    for (const id of [7, 3, 12, 20]) expect(row(w, id).find('[data-test="missing-names"]').exists(), `row ${id}`).toBe(false)
  })

  it('warns in the singular for one missing name', () => {
    const w = mountList({ languages: [{ ...fr, missingDefaultNames: 1 }] })
    expect(row(w, 5).find('[data-test="missing-names"]').text())
      .toBe('Λείπει το όνομα σε 1 προϊόν ή κατηγορία — συμπληρώστε το πριν την ορίσετε προεπιλογή')
  })

  it('does not warn about the row that is already the default', () => {
    const w = mountList({ languages: [{ ...en, missingDefaultNames: 9 }, de] })
    expect(row(w, 3).find('[data-test="missing-names"]').exists()).toBe(false)
    expect(w.text()).not.toContain('Λείπει το όνομα')
  })

  it('marks the source language, by the code it is told and not by a hard-coded one', () => {
    const w = mountList()
    expect(row(w, 7).find('[data-test="source"]').text()).toBe('Γλώσσα κειμένων')
    expect(row(w, 7).find('[data-test="source-hint"]').text())
      .toBe('Τα κείμενα της εφαρμογής είναι γραμμένα σε αυτή τη γλώσσα και δεν μεταφράζονται')
    for (const id of [3, 12, 5, 20]) expect(row(w, id).find('[data-test="source"]').exists(), `row ${id}`).toBe(false)

    const german = mountList({ sourceCode: 'de' })
    expect(row(german, 12).find('[data-test="source"]').exists()).toBe(true)
    expect(row(german, 7).find('[data-test="source"]').exists()).toBe(false)

    // No source language at all: nothing is marked.
    const none = mountList({ sourceCode: null })
    expect(none.findAll('[data-test="source"]')).toHaveLength(0)
  })

  it('marks the source language from its code alone, and invents no progress for it', () => {
    // The source language's 100% interface progress is the API's doing (LanguageApiSupport forces done = total for
    // it), not this component's: given a payload that says 0%, the row says 0% and is still marked as the source.
    const w = mountList({ languages: [{ ...el, progress: progress(0, 0, 0) }], sourceCode: 'el' })
    expect(row(w, 7).find('[data-test="source"]').exists()).toBe(true)
    expect(row(w, 7).find('[data-test="percent"]').text()).toBe('0%')
    expect(row(w, 7).find('.bo-progress__bar').classes()).toContain('bo-progress__bar--bad')
  })

  it('disables the up arrow of the first row and the down arrow of the last, by position', () => {
    const w = mountList()
    const up = (id) => row(w, id).find('.bo-reorder__btn:first-child').attributes('disabled')
    const down = (id) => row(w, id).find('.bo-reorder__btn:last-child').attributes('disabled')
    expect(up(7)).toBeDefined()
    expect(down(7)).toBeUndefined()
    expect(up(3)).toBeUndefined()
    expect(down(3)).toBeUndefined()
    expect(up(20)).toBeUndefined()
    expect(down(20)).toBeDefined()
  })

  it('emits the move with the id and the direction', async () => {
    const w = mountList()
    await row(w, 12).find('.bo-reorder__btn:first-child').trigger('click')
    await row(w, 12).find('.bo-reorder__btn:last-child').trigger('click')
    expect(w.emitted('move')).toEqual([[{ id: 12, direction: -1 }], [{ id: 12, direction: 1 }]])
  })

  it('stops the arrows, the switch and the × while a write is out, and says the table is busy', () => {
    const w = mountList({ busy: true })
    for (const button of w.findAll('.bo-reorder__btn')) expect(button.attributes('disabled')).toBeDefined()
    expect(row(w, 12).find('[data-test="remove"]').attributes('disabled')).toBeDefined()
    // The switch is a write like the others. The radio is deliberately NOT disabled: it is a native radio group,
    // and disabling it mid-write would break the arrow-key walk down the column — a stale answer is dropped by the
    // composable's write token instead.
    expect(row(w, 12).find('[data-test="active"]').attributes('disabled')).toBeDefined()
    expect(row(w, 12).find('[data-test="default"]').attributes('disabled')).toBeUndefined()
    expect(w.find('section').attributes('aria-busy')).toBe('true')
    expect(mountList().find('section').attributes('aria-busy')).toBe('false')
  })

  /**
   * `busy` counts the writes, so the table announced nothing at all while `loadLanguages()` was refetching the
   * bars it draws — the one read whose answer this table is the only place to see.
   */
  it('says it is busy while its progress bars are being re-read, without stopping a single control', () => {
    const w = mountList({ loading: true })
    expect(w.find('section').attributes('aria-busy')).toBe('true')
    // A read changes nothing, so nothing waits for it: the arrows, the switch and the × stay live.
    for (const button of row(w, 12).findAll('.bo-reorder__btn')) expect(button.attributes('disabled')).toBeUndefined()
    expect(row(w, 12).find('[data-test="active"]').attributes('disabled')).toBeUndefined()
    expect(row(w, 12).find('[data-test="remove"]').attributes('disabled')).toBeUndefined()
  })

  it('renders a refusal beside the control that caused it, and on that row only', () => {
    const w = mountList({
      refusals: {
        default: { id: 5, message: 'Λείπει το όνομα σε 4 προϊόντα' },
        active: { id: 20, message: 'Η προεπιλεγμένη γλώσσα δεν απενεργοποιείται' },
        remove: { id: 12, message: 'Η γλώσσα έχει μεταφράσεις' },
      },
    })
    expect(row(w, 5).find('[data-test="default-cell"]').text()).toContain('Λείπει το όνομα σε 4 προϊόντα')
    expect(row(w, 20).find('[data-test="active-cell"]').text()).toContain('Η προεπιλεγμένη γλώσσα δεν απενεργοποιείται')
    expect(w.find('[data-test="band-12"]').text()).toContain('Η γλώσσα έχει μεταφράσεις')
    // Not on the neighbours, and not in the wrong cell of the right row.
    expect(row(w, 12).find('[data-test="default-cell"]').text()).not.toContain('Η γλώσσα έχει μεταφράσεις')
    expect(row(w, 3).text()).not.toContain('Λείπει το όνομα σε 4 προϊόντα')
    expect(row(w, 5).find('[data-test="active-cell"]').text()).not.toContain('Λείπει το όνομα σε 4 προϊόντα')
    expect(w.find('[data-test="band-5"]').exists()).toBe(false)
  })

  it('ignores a refusal that belongs to a row that is no longer there', () => {
    const w = mountList({ refusals: { default: { id: 999, message: 'Κάτι πήγε στραβά' } } })
    expect(w.text()).not.toContain('Κάτι πήγε στραβά')
  })

  it('says once, over the radios, that changing the default translates nothing', () => {
    const note = 'Η αλλαγή της προεπιλογής δεν μεταφράζει τίποτα: αν η διεπαφή της γλώσσας δεν είναι ολοκληρωμένη, το back office συνεχίζει να εμφανίζεται στα Ελληνικά.'
    const w = mountList()
    expect(w.find('.bo-table__head [data-test="default-note"]').text()).toBe(note)
    // Once, however the hook is spelled, and once in the text: a second copy of a 140-character sentence is a
    // defect the suite has to see.
    expect(w.findAll('[data-test^="default-note"]')).toHaveLength(1)
    expect(w.text().split(note)).toHaveLength(2)
    // It does not depend on a row being the default, and no row renders it.
    const noDefault = mountList({ languages: all.map((l) => ({ ...l, isDefault: false })) })
    expect(noDefault.find('.bo-table__head [data-test="default-note"]').text()).toBe(note)
    expect(noDefault.text().split(note)).toHaveLength(2)
    for (const id of [7, 3, 12, 5, 20]) expect(row(w, id).text(), `row ${id}`).not.toContain(note)
  })

  it('never dims a control, or a refusal, on an inactive row', () => {
    const w = mountList({ refusals: { active: { id: 20, message: 'Η γλώσσα δεν άλλαξε' } } })
    const inactive = row(w, 20)
    expect(inactive.classes()).toContain('is-faded')
    // The fade rule is `.bo-table__row.is-faded > :not(.bo-table__controls)` — a direct-child selector, so the
    // class has to be on the cell. The switch that reactivates a language must not be the dimmed thing on the row.
    for (const hook of ['default-cell', 'active-cell']) {
      expect(inactive.find(`[data-test="${hook}"]`).classes(), hook).toContain('bo-table__controls')
    }
    const faded = inactive.findAll(':scope > *').filter((cell) => !cell.classes().includes('bo-table__controls'))
    expect(faded.map((cell) => cell.classes()[0])).toEqual(['bo-lang__who', 'bo-lang__progress'])
    expect(inactive.find('[data-test="active-refusal"]').text()).toBe('Η γλώσσα δεν άλλαξε')
  })

  /**
   * The bar is on screen at 390px too (the owner's checklist asks for it), which it cannot be while the cell
   * carries the class that hides a column below 600px.
   */
  it('keeps the progress column at every width', () => {
    const w = mountList()
    expect(row(w, 12).find('.bo-lang__progress').classes()).not.toContain('bo-col-hide-narrow')
    expect(w.find('.bo-table__head').html()).not.toContain('bo-col-hide-narrow')
  })

  it('explains what the order is for', () => {
    expect(mountList().find('[data-test="order-note"]').text())
      .toBe('Η σειρά είναι η σειρά με την οποία εμφανίζονται οι γλώσσες στους λογαριασμούς.')
  })

  it('says so, and renders no row, when there is no language at all', () => {
    const w = mountList({ languages: [] })
    expect(w.find('.bo-empty').text()).toBe('Δεν υπάρχουν γλώσσες ακόμη. Προσθέστε την πρώτη.')
    expect(rowIds(w)).toEqual([])
  })
})
