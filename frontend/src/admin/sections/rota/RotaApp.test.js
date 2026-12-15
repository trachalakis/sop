import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import RotaApp from './RotaApp.vue'
import { payload, emptyPayload } from './fixtures.js'

const mountApp = (p = payload()) => mount(RotaApp, { props: p, attachTo: document.body })
const rowNames = (w) => w.findAll('.bo-rota-row__name').map((n) => n.text())

beforeEach(() => {
  vi.clearAllMocks()
  window.history.replaceState(null, '', '/admin/rota')
  useToast().message.value = ''
})
afterEach(() => { document.body.innerHTML = '' })

describe('RotaApp', () => {
  it('puts the day controls at the top beside the title (arrows, the day\'s name as the date picker) and Add in the row above the grid', async () => {
    const w = mountApp()
    const bar = w.find('.bo-header__actions [data-test="daybar"]')
    expect(bar.exists()).toBe(true)
    expect(bar.findAll('button').map((b) => b.attributes('data-test'))).toEqual(['prev', 'label', 'next'])
    expect(w.find('.bo-rota-tools [data-test="add"]').exists()).toBe(true)
    expect(w.find('.bo-header [data-test="add"]').exists()).toBe(false)
    expect(w.find('[data-test="to-today"]').exists()).toBe(false)
    const label = bar.find('[data-test="label"]')
    expect(label.attributes('title')).toBe('Επιλογή ημερομηνίας')
    const picker = bar.find('[data-test="picker"]')
    expect(picker.attributes('aria-hidden')).toBe('true')
    const showPicker = vi.fn()
    picker.element.showPicker = showPicker
    await label.trigger('click')
    expect(showPicker).toHaveBeenCalledTimes(1)
    expect(api.get).not.toHaveBeenCalled()
  })

  it('draws one row per schedulable role, in the payload order, with «Κανείς» where nobody is on', () => {
    const w = mountApp()
    expect(rowNames(w)).toEqual(['Σερβιτόρος', 'Μπαρ', 'Κουζίνα'])
    const rows = w.findAll('.bo-rota-row')
    expect(rows[2].find('.bo-rota-row__sub').text()).toBe('Κανείς')
    expect(rows[0].find('.bo-rota-row__sub').text()).toBe('1 βάρδια')
    // No per-hour "uncovered" bars: a role with shifts shows its blocks and nothing red.
    expect(w.find('.bo-rota-gap').exists()).toBe(false)
    expect(w.text()).not.toContain('Χωρίς κάλυψη')
  })

  it('draws an assigned block with initials, name and duration, and an open one as the dashed to-fill style', () => {
    const w = mountApp()
    const blocks = w.findAll('.bo-rota-block')
    expect(blocks).toHaveLength(2)
    expect(blocks[0].classes()).not.toContain('is-open')
    expect(blocks[0].text()).toContain('ΕΜ')
    expect(blocks[0].text()).toContain('Ελένη Μαρινάκη')
    expect(blocks[0].text()).toContain('6ω 00λ')
    expect(blocks[1].classes()).toContain('is-open')
    expect(blocks[1].text()).toContain('Προς συμπλήρωση')
  })

  it('narrows the visible hours with the range tabs', async () => {
    const w = mountApp()
    const ticks = () => w.findAll('.bo-rota-tick').map((x) => x.text())
    expect(ticks()).toHaveLength(13)
    const tabs = w.findAll('[role="tab"]')
    expect(tabs.map((x) => x.text())).toEqual(['Όλη η μέρα', 'Μεσημέρι 12–18', 'Βράδυ 18–01'])
    await tabs[1].trigger('click') // lunch: 12-18, the 18:00 bar shift is out of view
    expect(ticks()).toEqual(['12:00', '13:00', '14:00', '15:00', '16:00', '17:00'])
    expect(w.findAll('.bo-rota-block')).toHaveLength(1)
    await tabs[2].trigger('click')
    expect(w.findAll('.bo-rota-block')).toHaveLength(2)
  })

  it('offers «Αντιγραφή προηγούμενης Δευτέρας» on an empty day only, and copies on click', async () => {
    expect(mountApp().find('[data-test="copy"]').exists()).toBe(false)
    document.body.innerHTML = ''
    const w = mountApp(emptyPayload())
    const copy = w.find('[data-test="copy"]')
    expect(copy.text()).toBe('Αντιγραφή προηγούμενης Δευτέρας')
    api.post.mockResolvedValue(payload())
    await copy.trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/admin/api/rota/copy-week', { date: '2026-11-09' })
    expect(w.find('[data-test="copy"]').exists()).toBe(false)
    expect(w.findAll('.bo-rota-block')).toHaveLength(2)
  })

  it('opens the editor on a block, and seeds a new shift from an empty slot', async () => {
    const w = mountApp()
    await w.findAll('.bo-rota-block')[0].trigger('click')
    expect(document.body.querySelector('.bo-drawer')).not.toBeNull()
    expect(document.body.textContent).toContain('Διαγραφή βάρδιας')
    document.body.querySelector('.bo-drawer__backdrop').click()
    await flushPromises()
    expect(document.body.querySelector('.bo-drawer')).toBeNull()
    await w.findAll('.bo-rota-track')[2].trigger('click')
    expect(document.body.querySelector('.bo-drawer')).not.toBeNull()
    expect(document.body.textContent).toContain('Νέα βάρδια')
    expect(document.body.textContent).not.toContain('Διαγραφή βάρδιας')
  })

  it('persists a drag of a block\'s right edge, snapped to the grid', async () => {
    // 780 minutes over 780px: one pixel a minute, the track starting at x = 0.
    const rect = vi.spyOn(Element.prototype, 'getBoundingClientRect').mockReturnValue({ left: 0, right: 780, width: 780, top: 0, bottom: 40, height: 40 })
    api.put.mockResolvedValue(payload())
    const w = mountApp()
    const grip = w.findAll('.bo-rota-grip')[0]
    await grip.trigger('pointerdown', { clientX: 660, button: 0 }) // 17:00 + 6h = 23:00 = minute 1380 -> x 660
    window.dispatchEvent(new MouseEvent('pointermove', { clientX: 700 }))
    window.dispatchEvent(new MouseEvent('pointerup', { clientX: 700 })) // 720 + 700 = 1420 -> snaps to 1425 (23:45)
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/admin/api/rota/shifts/1', expect.objectContaining({ endAt: '2026-11-09T23:45' }))
    rect.mockRestore()
  })

  const rect780 = () => vi.spyOn(Element.prototype, 'getBoundingClientRect').mockReturnValue({ left: 0, right: 780, width: 780, top: 0, bottom: 40, height: 40 })
  const drag = async (w, fromX, toX, afterUp = () => {}) => {
    await w.findAll('.bo-rota-grip')[0].trigger('pointerdown', { clientX: fromX, button: 0 })
    window.dispatchEvent(new MouseEvent('pointermove', { clientX: toX }))
    window.dispatchEvent(new MouseEvent('pointerup', { clientX: toX }))
    afterUp() // the browser's click comes in the same task as the release
    await flushPromises()
  }

  it('does not open the editor when a resize is released over the block itself', async () => {
    const rect = rect780()
    api.put.mockResolvedValue(payload())
    const w = mountApp()
    // The browser clicks the block (the common ancestor of grip and block) right after the drag: not an edit.
    await drag(w, 660, 600, () => w.findAll('.bo-rota-block')[0].element.click())
    expect(api.put).toHaveBeenCalledTimes(1)
    expect(document.body.querySelector('.bo-drawer')).toBeNull()
    rect.mockRestore()
  })

  it('says so when a drag is refused, since there is no editor to show it in', async () => {
    const rect = rect780()
    api.put.mockRejectedValue(new ApiError(422, 'validation', 'Η βάρδια δεν μπορεί να ξεπερνά τις 14 ώρες'))
    const w = mountApp()
    await drag(w, 660, 700)
    expect(useToast().message.value).toBe('Η βάρδια δεν μπορεί να ξεπερνά τις 14 ώρες')
    rect.mockRestore()
  })

  it('says so when copying last week is refused', async () => {
    const w = mountApp(emptyPayload())
    api.post.mockRejectedValue(new ApiError(409, 'conflict', 'Η ημέρα έχει ήδη βάρδιες'))
    await w.find('[data-test="copy"]').trigger('click')
    await flushPromises()
    expect(useToast().message.value).toBe('Η ημέρα έχει ήδη βάρδιες')
  })

  it('closes the editor when the shift being edited is already gone (404)', async () => {
    const w = mountApp()
    api.put.mockRejectedValue(new ApiError(404, 'not_found', 'Δεν βρέθηκε'))
    api.get.mockResolvedValue(payload())
    await w.findAll('.bo-rota-block')[0].trigger('click')
    expect(document.body.querySelector('.bo-drawer')).not.toBeNull()
    document.body.querySelector('[data-test="save"]').click()
    await flushPromises()
    expect(api.get).toHaveBeenCalled()
    expect(document.body.querySelector('.bo-drawer')).toBeNull()
  })

  it('keeps an open editor\'s unsaved edits when an empty slot is clicked', async () => {
    const w = mountApp()
    await w.findAll('.bo-rota-block')[0].trigger('click')
    await w.findAll('.bo-rota-track')[2].trigger('click')
    expect(document.body.textContent).not.toContain('Νέα βάρδια')
    expect(document.body.textContent).toContain('Διαγραφή βάρδιας')
  })

  it('shows the day totals and a link to the timesheets', () => {
    const w = mountApp()
    expect(w.text()).toContain('€60,00')
    expect(w.find('a[href="/admin/timesheets"]').exists()).toBe(true)
  })
})
