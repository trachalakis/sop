import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import ScopeTable from './ScopeTable.vue'

const progress = (iface, items, sections) => ({
  interface: { done: iface, total: 500 },
  items: { done: items, total: 12 },
  sections: { done: sections, total: 3 },
})

const language = (over) => ({
  isActive: true, isDefault: false, deletable: true, missingDefaultNames: 0, progress: progress(0, 0, 0), ...over,
})

/** Complete everywhere. */
const el = language({ id: 7, code: 'el', locale: 'el_GR', nativeName: 'Ελληνικά', englishName: 'Greek', position: 0, progress: progress(500, 12, 3) })
/** Interface and items short, sections complete: the three chips of one language must not share a tone. */
const en = language({ id: 3, code: 'en', locale: 'en_EN', nativeName: 'English', englishName: 'English', isDefault: true, position: 1, progress: progress(250, 6, 3) })
/** Inactive: nothing is translated into it, so it is on no row. */
const italian = language({ id: 20, code: 'it', locale: 'it_IT', nativeName: 'Italiano', englishName: 'Italian', isActive: false, position: 2, progress: progress(100, 1, 0) })

// Scrambled, and the ids are not in the display order either.
const all = [en, italian, el]

const mountTable = (over = {}) => mount(ScopeTable, { props: { languages: all, ...over } })
const rowOf = (w, key) => w.find(`[data-test="row-${key}"]`)
const chipsOf = (w, key) => rowOf(w, key).findAll('.bo-chip')

describe('ScopeTable', () => {
  it('heads the panel with what the screen calls it', () => {
    expect(mountTable().find('.bo-card__title').text()).toBe('Τι μεταφράζεται')
  })

  it('renders one row per translatable surface, in the order the API counts them', () => {
    const w = mountTable()
    expect(w.findAll('[data-test^="row-"]').map((r) => r.attributes('data-test')))
      .toEqual(['row-interface', 'row-items', 'row-sections', 'row-receipt'])
    expect(w.findAll('[data-test="name"]').map((n) => n.text())).toEqual([
      'Διεπαφή εφαρμογής',
      'Ονόματα προϊόντων μενού',
      'Κατηγορίες',
      'Κείμενα λογαριασμών, αποδείξεων και μηνυμάτων κρατήσεων',
    ])
    expect(rowOf(w, 'items').find('[data-test="who"]').text())
      .toBe('Τα μεταφράζετε στα Μενού · εμφανίζονται στους πελάτες στους λογαριασμούς και στο QR μενού')
    expect(rowOf(w, 'receipt').find('[data-test="who"]').text()).toBe('Σταθερά κείμενα · δεν είναι ακόμη μεταφράσιμα')
  })

  it('gives every row one chip per active language, in the back office\'s order, and none for an inactive one', () => {
    const w = mountTable()
    for (const key of ['interface', 'items', 'sections', 'receipt']) {
      expect(chipsOf(w, key).map((c) => c.find('[data-test="chip-code"]').text()), key).toEqual(['el', 'en'])
    }
    expect(w.text()).not.toContain('Italiano')
    expect(w.findAll('[data-test="chip-code"]').map((c) => c.text())).not.toContain('it')
  })

  it('counts each language against each surface and tones the chip by whether anything is left', () => {
    const w = mountTable()
    const texts = (key) => chipsOf(w, key).map((c) => c.find('[data-test="chip-text"]').text())
    expect(texts('interface')).toEqual(['500/500', '250/500'])
    expect(texts('items')).toEqual(['12/12', '6/12'])
    expect(texts('sections')).toEqual(['3/3', '3/3'])

    expect(chipsOf(w, 'interface')[0].classes()).toContain('bo-chip--success')
    expect(chipsOf(w, 'interface')[1].classes()).toContain('bo-chip--amber')
    expect(chipsOf(w, 'items')[1].classes()).toContain('bo-chip--amber')
    // English has every section name: that chip is complete although the other two are not.
    expect(chipsOf(w, 'sections')[1].classes()).toContain('bo-chip--success')
    expect(chipsOf(w, 'sections')[1].classes()).not.toContain('bo-chip--amber')
  })

  it('marks the receipt wording as not translatable yet rather than showing a count of zero', () => {
    const w = mountTable()
    const chips = chipsOf(w, 'receipt')
    expect(chips.map((c) => c.find('[data-test="chip-text"]').text())).toEqual(['δεν μεταφράζεται ακόμη', 'δεν μεταφράζεται ακόμη'])
    for (const chip of chips) {
      expect(chip.classes()).toContain('bo-chip--muted')
      expect(chip.classes()).not.toContain('bo-chip--success')
      expect(chip.classes()).not.toContain('bo-chip--amber')
    }
    expect(rowOf(w, 'receipt').text()).not.toContain('0/')
  })

  it('names the language behind each chip for a hover', () => {
    // `title` on a plain span is a hover affordance, not a reliable accessible name: what assistive technology
    // reads is the chip's own text, the code and the count, which is why both are rendered rather than the code
    // alone with the rest in the tooltip.
    const w = mountTable()
    expect(chipsOf(w, 'interface').map((c) => c.attributes('title'))).toEqual(['Greek: 500/500', 'English: 250/500'])
    expect(chipsOf(w, 'receipt')[0].attributes('title')).toBe('Greek: δεν μεταφράζεται ακόμη')
  })

  it('keeps its rows, with no chip, when no language is active', () => {
    const w = mountTable({ languages: [italian] })
    expect(w.findAll('[data-test^="row-"]')).toHaveLength(4)
    expect(w.findAll('.bo-chip')).toHaveLength(0)
  })
})
