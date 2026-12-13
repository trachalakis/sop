import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount as vueMount } from '@vue/test-utils'
import SettingsApp from './SettingsApp.vue'
import { CARDS, TABS, changes, dirtySections, initial, problems, rowProblems, sample, span, tabStored } from './settings.js'
import { api, ApiError } from '../../lib/api.js'
import el from '../../messages/el.js'

const find = (w, id) => w.find(`[data-test="${id}"]`)
// What the server sends as page props: the stored sections.
const SECTIONS = { reservations: { length: 120, first: '12:00', last: '23:00', slot: 15, ahead: 60, hold: 15 } }
const mount = () => vueMount(SettingsApp, { props: { sections: JSON.parse(JSON.stringify(SECTIONS)) } })

beforeEach(() => { vi.restoreAllMocks() })

describe('settings.js', () => {
  it('counts changed, added and removed leaves', () => {
    const base = sample()
    const now = sample()
    expect(changes(now, base)).toBe(0)
    now.shop.town = 'Ρέθυμνο'
    now.money.service = true
    expect(changes(now, base)).toBe(2)
    now.vat.push({ name: '', rate: '13' })
    expect(changes(now, base)).toBe(4)
    now.shop.town = base.shop.town
    expect(changes(now, base)).toBe(3)
    expect(changes(base, now)).toBe(3)
  })

  it('names the own-field problems per row and for the bar', () => {
    const custom = [{ key: 'wifi', val: '' }, { key: '', val: '' }, { key: 'Bad Name', val: '' }, { key: 'wifi', val: '' }]
    expect(rowProblems(custom)).toEqual(['duplicate', 'empty', 'invalid', 'duplicate'])
    expect(problems(custom)).toEqual([{ kind: 'empty', name: '' }, { kind: 'invalid', name: 'Bad Name' }, { kind: 'duplicate', name: 'wifi' }])
    expect(problems(sample().custom)).toEqual([])
  })

  it('works out the length of a service, past midnight included', () => {
    expect(span('12:00', '01:30')).toEqual({ hours: 13, minutes: 30, pastMidnight: true })
    expect(span('09:00', '17:00')).toEqual({ hours: 8, minutes: 0, pastMidnight: false })
    expect(span('12:00', '12:00')).toEqual({ hours: 24, minutes: 0, pastMidnight: true })
  })

  it('has copy for every tab, card, field, option and link', () => {
    const s = el.settings
    for (const tab of TABS) {
      expect(typeof s.tabs[tab]).toBe('string')
      for (const card of CARDS[tab]) {
        expect(typeof s.cards[card.id].title, card.id).toBe('string')
        for (const [id] of card.links ?? []) expect(typeof s.links[id], id).toBe('string')
        for (const fd of card.fields ?? []) {
          const copy = s.f[fd.g][fd.k]
          const where = `${fd.g}.${fd.k}`
          expect(typeof copy.label, where).toBe('string')
          for (const part of ['hint', 'suffix', 'ph', 'on', 'off']) if (fd[part]) expect(typeof copy[part], `${where}.${part}`).toBe('string')
          for (const o of fd.opts ?? []) expect(typeof copy.opts[o], `${where}.opts.${o}`).toBe('string')
          expect(fd.k in initial(SECTIONS)[fd.g], where).toBe(true)
        }
      }
    }
    expect(s.days).toHaveLength(7)
  })
})

describe('stored sections', () => {
  it('lays the stored sections over the sample groups', () => {
    const doc = initial(SECTIONS)
    expect(doc.reservations).toEqual(SECTIONS.reservations)
    expect(doc.shop).toEqual(sample().shop)
    expect('reservations' in sample()).toBe(false)
  })

  it('knows which sections changed and which tabs are real', () => {
    const base = initial(SECTIONS)
    const now = initial(SECTIONS)
    now.shop.town = 'Ρέθυμνο'
    expect(dirtySections(now, base, ['reservations'])).toEqual([])
    now.reservations.hold = 20
    expect(dirtySections(now, base, ['reservations'])).toEqual(['reservations'])
    expect(TABS.filter((tab) => tabStored(tab, ['reservations']))).toEqual(['reservations'])
    expect(TABS.filter((tab) => tabStored(tab, []))).toEqual([])
  })
})

describe('SettingsApp', () => {
  it('opens on the restaurant tab with no save bar, and says it is a preview', () => {
    const w = mount()
    expect(find(w, 'tab-shop').attributes('aria-selected')).toBe('true')
    expect(find(w, 'card-hours').exists()).toBe(true)
    expect(find(w, 'savebar').exists()).toBe(false)
    expect(find(w, 'preview').text()).toBe(el.settings.preview)
    expect(w.findAll('[data-test="hours-row"]')).toHaveLength(7)
  })

  it('shows each tab its own cards', async () => {
    const w = mount()
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
    for (const tab of TABS) {
      await find(w, `tab-${tab}`).trigger('click')
      for (const card of CARDS[tab]) expect(find(w, `card-${card.id}`).exists(), card.id).toBe(true)
    }
    expect(warn).not.toHaveBeenCalled()
    warn.mockRestore()
  })

  it('counts changes, drops the bar when everything is changed back, and discards', async () => {
    const w = mount()
    const town = find(w, 'f-shop-town')
    await town.setValue('Ρέθυμνο')
    expect(find(w, 'dirty').text()).toBe('1 αλλαγή δεν έχει αποθηκευτεί')
    await find(w, 'f-shop-post').setValue('74100')
    expect(find(w, 'dirty').text()).toBe('2 αλλαγές δεν έχουν αποθηκευτεί')
    await town.setValue('Χανιά')
    await find(w, 'f-shop-post').setValue('73100')
    expect(find(w, 'savebar').exists()).toBe(false)

    await town.setValue('Ρέθυμνο')
    await find(w, 'discard').trigger('click')
    expect(find(w, 'f-shop-town').element.value).toBe('Χανιά')
    expect(find(w, 'savebar').exists()).toBe(false)
    expect(find(w, 'toast').text()).toBe(el.settings.toast.discarded)
  })

  it('a preview tab: save keeps the values on the page, calls no API and says nothing was stored', async () => {
    const put = vi.spyOn(api, 'put')
    const w = mount()
    await find(w, 'f-shop-town').setValue('Ρέθυμνο')
    await find(w, 'save').trigger('click')
    await flushPromises()
    expect(put).not.toHaveBeenCalled()
    expect(find(w, 'savebar').exists()).toBe(false)
    expect(find(w, 'f-shop-town').element.value).toBe('Ρέθυμνο')
    expect(find(w, 'toast').text()).toBe(el.settings.toast.previewOnly)
  })

  it('the reservations tab is real: no preview chip, and Save PUTs the whole section', async () => {
    const answer = { sections: { reservations: { ...SECTIONS.reservations, length: 150, last: '00:30', hold: 20 } } }
    const put = vi.spyOn(api, 'put').mockResolvedValue(answer)
    const w = mount()
    await find(w, 'tab-reservations').trigger('click')
    expect(find(w, 'preview').exists()).toBe(false)
    expect(find(w, 'f-reservations-first').element.value).toBe('12:00')

    await find(w, 'f-reservations-length').setValue(150)
    await find(w, 'f-reservations-last').setValue('00:30')
    await find(w, 'f-reservations-hold').setValue('20')
    expect(find(w, 'dirty').text()).toBe('3 αλλαγές δεν έχουν αποθηκευτεί')
    await find(w, 'save').trigger('click')
    await flushPromises()

    expect(put).toHaveBeenCalledTimes(1)
    expect(put).toHaveBeenCalledWith('/admin/api/settings/reservations', answer.sections.reservations)
    expect(find(w, 'savebar').exists()).toBe(false)
    expect(find(w, 'toast').text()).toBe(el.settings.toast.saved)
  })

  it('says so when a save also carried preview changes', async () => {
    vi.spyOn(api, 'put').mockResolvedValue({ sections: { reservations: { ...SECTIONS.reservations, hold: 20 } } })
    const w = mount()
    await find(w, 'f-shop-town').setValue('Ρέθυμνο')
    await find(w, 'tab-reservations').trigger('click')
    await find(w, 'f-reservations-hold').setValue('20')
    await find(w, 'save').trigger('click')
    await flushPromises()
    expect(find(w, 'toast').text()).toBe(el.settings.toast.savedPartly)
  })

  it('a refused save marks the field, keeps the edit and unblocks on the next edit', async () => {
    vi.spyOn(api, 'put').mockRejectedValue(new ApiError(422, 'validation', 'x', { ahead: 'too_large' }))
    const w = mount()
    await find(w, 'tab-reservations').trigger('click')
    await find(w, 'f-reservations-ahead').setValue('900')
    await find(w, 'save').trigger('click')
    await flushPromises()

    expect(find(w, 'e-reservations-ahead').text()).toBe(el.settings.errors.too_large)
    expect(find(w, 'dirty').text()).toBe(el.settings.invalid)
    expect(find(w, 'savebar').classes()).toContain('is-blocked')
    expect(find(w, 'save').attributes('disabled')).toBeDefined()
    expect(find(w, 'toast').exists()).toBe(false)

    await find(w, 'f-reservations-ahead').setValue('90')
    expect(find(w, 'e-reservations-ahead').exists()).toBe(false)
    expect(find(w, 'save').attributes('disabled')).toBeUndefined()
  })

  it('a save that fails for another reason says why and keeps the changes', async () => {
    vi.spyOn(api, 'put').mockRejectedValue(new ApiError(0, 'network', 'Δεν υπάρχει σύνδεση'))
    const w = mount()
    await find(w, 'tab-reservations').trigger('click')
    await find(w, 'f-reservations-hold').setValue('20')
    await find(w, 'save').trigger('click')
    await flushPromises()
    expect(find(w, 'dirty').text()).toBe('Η αποθήκευση απέτυχε: Δεν υπάρχει σύνδεση')
    expect(find(w, 'f-reservations-hold').element.value).toBe('20')
    expect(find(w, 'save').attributes('disabled')).toBeUndefined() // pressing Save again is the retry
  })

  it('a day toggles between open with its length and closed', async () => {
    const w = mount()
    const rows = w.findAll('[data-test="hours-row"]')
    expect(rows[0].text()).toContain(el.settings.hours.shut)
    expect(rows[4].find('[data-test="hours-span"]').text()).toBe('13ω 30λ ανοιχτά · μετά τα μεσάνυχτα')
    await rows[0].find('[data-test="hours-switch"]').trigger('click')
    expect(rows[0].find('[data-test="hours-span"]').text()).toBe('13ω ανοιχτά · μετά τα μεσάνυχτα')
    expect(find(w, 'dirty').exists()).toBe(true)
  })

  it('rows that grow: add and remove a VAT rate and a delivery area', async () => {
    const w = mount()
    await find(w, 'tab-money').trigger('click')
    await find(w, 'vat-add').trigger('click')
    expect(w.findAll('[data-test="vat-row"]')).toHaveLength(5)
    await w.findAll('[data-test="vat-remove"]')[4].trigger('click')
    expect(find(w, 'savebar').exists()).toBe(false)

    await find(w, 'tab-apps').trigger('click')
    // The count is per leaf by position (the design's own diff), so removing the LAST row is exactly its 4 leaves.
    await w.findAll('[data-test="zone-remove"]')[2].trigger('click')
    expect(w.findAll('[data-test="zone-row"]')).toHaveLength(2)
    expect(find(w, 'dirty').text()).toBe('4 αλλαγές δεν έχουν αποθηκευτεί')
  })

  it('a bad own-field name turns the bar red, names the problem and blocks Save', async () => {
    const w = mount()
    await find(w, 'tab-custom').trigger('click')
    await find(w, 'custom-add').trigger('click')
    expect(find(w, 'savebar').classes()).toContain('is-blocked')
    expect(find(w, 'dirty').text()).toBe(el.settings.custom.bar.empty)
    expect(find(w, 'save').attributes('disabled')).toBeDefined()
    expect(w.findAll('[data-test="custom-bad"]')).toHaveLength(1)

    const keys = w.findAll('[data-test="custom-key"]')
    await keys[3].setValue('wifi_password')
    expect(find(w, 'dirty').text()).toBe('Δύο από τα δικά σας πεδία λέγονται «wifi_password»')
    expect(w.findAll('[data-test="custom-bad"]')).toHaveLength(2)
    await keys[1].setValue('Bad Name')
    expect(find(w, 'dirty').text()).toBe('Το «Bad Name» δεν είναι έγκυρο όνομα πεδίου · και 1 ακόμη')

    await keys[1].setValue('instagram')
    await keys[3].setValue('parking')
    expect(find(w, 'savebar').classes()).not.toContain('is-blocked')
    expect(find(w, 'save').attributes('disabled')).toBeUndefined()
  })
})
