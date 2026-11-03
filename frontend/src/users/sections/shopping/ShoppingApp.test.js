import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import ShoppingApp from './ShoppingApp.vue'
import { SAVE_DELAY_MS } from './useShopping.js'
import { WIDE_QUERY } from './useBreakpoint.js'
import { payloadFixture, tomorrowPayload, emptyPayload } from './fixtures.js'

const plain = (s) => s.replace(/ /g, ' ').replace(/\s+/g, ' ').trim()

/** A controllable matchMedia: `viewport(width)` re-evaluates `(min-width: Npx)` queries and notifies listeners. */
let width
let listeners
function installMatchMedia() {
  listeners = new Set()
  window.matchMedia = vi.fn((query) => {
    const min = Number(/min-width:\s*(\d+)px/.exec(query)?.[1])
    const mql = {
      get matches() { return width >= min },
      media: query,
      addEventListener: (_, fn) => listeners.add(fn),
      removeEventListener: (_, fn) => listeners.delete(fn),
    }
    return mql
  })
}
const viewport = (w) => { width = w; listeners.forEach((fn) => fn()) }

let mounted
const open = (props = payloadFixture()) => (mounted = mount(ShoppingApp, { props, attachTo: document.body }))

beforeEach(() => {
  vi.useFakeTimers()
  api.get.mockReset()
  api.post.mockReset()
  window.history.replaceState(null, '', '/shopping-lists-app')
  width = 390
  installMatchMedia()
})
afterEach(() => {
  mounted?.unmount()
  mounted = undefined
  vi.useRealTimers()
  delete window.matchMedia
})

describe('ShoppingApp: the shell', () => {
  it('has three tabs, the list first and selected, and a Print action that waits for its dialog', () => {
    const w = open()
    expect(w.findAll('[role="tab"]').map((t) => t.text())).toEqual(['Λίστα αγορών', 'Προϊόντα', 'Προμηθευτές'])
    expect(w.find('[role="tab"][aria-selected="true"]').text()).toBe('Λίστα αγορών')
    expect(w.find('[data-testid="print"]').attributes('disabled')).toBeDefined()
  })

  it('switches tabs to simple placeholders and mirrors the tab into the URL', async () => {
    const w = open()
    await w.findAll('[role="tab"]')[1].trigger('click')
    expect(w.find('[data-testid="tab-supplies"]').exists()).toBe(true)
    expect(w.find('[data-testid="list-tab"]').exists()).toBe(false)
    expect(window.location.search).toBe('?tab=supplies')
    await w.findAll('[role="tab"]')[2].trigger('click')
    expect(w.find('[data-testid="tab-suppliers"]').exists()).toBe(true)
    await w.findAll('[role="tab"]')[0].trigger('click')
    expect(w.find('[data-testid="list-tab"]').exists()).toBe(true)
    expect(window.location.search).toBe('')
  })

  it('titles the list with the payload\'s Greek date and "Σήμερα", never the browser\'s', () => {
    const w = open()
    expect(plain(w.find('[data-testid="list-tab"] h2').text())).toBe('Σήμερα · Πέμπτη 5 Νοεμβρίου')
  })

  it('says "Αύριο" for tomorrow\'s list', () => {
    const w = open(tomorrowPayload())
    expect(plain(w.find('[data-testid="list-tab"] h2').text())).toBe('Αύριο · Παρασκευή 6 Νοεμβρίου')
  })

  it('never says payslip', () => {
    expect(open().text()).not.toMatch(/μισθοδοσ|payslip/i)
  })
})

describe('ShoppingApp: phone and wide layouts', () => {
  it('on the phone shows one pane at a time: the list, then the pick panel, then the list again', async () => {
    const w = open()
    expect(w.find('.sh-app').attributes('data-layout')).toBe('phone')
    expect(w.find('[data-testid="list-tab"]').exists()).toBe(true)
    expect(w.find('[data-testid="pick-panel"]').exists()).toBe(false)

    await w.find('[data-testid="open-pick"]').trigger('click')
    expect(w.find('[data-testid="pick-panel"]').exists()).toBe(true)
    expect(w.find('[data-testid="list-tab"]').exists()).toBe(false)

    await w.find('[data-testid="done"]').trigger('click')
    expect(w.find('[data-testid="list-tab"]').exists()).toBe(true)
    expect(w.find('[data-testid="pick-panel"]').exists()).toBe(false)
  })

  it('on a tablet or PC shows both panes side by side, with no pick button and no Done footer', () => {
    width = 1024
    const w = open()
    expect(w.find('.sh-app').attributes('data-layout')).toBe('wide')
    expect(w.find('[data-testid="pick-panel"]').exists()).toBe(true)
    expect(w.find('[data-testid="list-tab"]').exists()).toBe(true)
    expect(w.find('[data-testid="open-pick"]').exists()).toBe(false)
    expect(w.find('[data-testid="done"]').exists()).toBe(false)
  })

  it('switches at the breakpoint, live, without losing the draft', async () => {
    expect(WIDE_QUERY).toBe('(min-width: 900px)')
    const w = open()
    await w.find('[data-testid="open-pick"]').trigger('click')
    await w.find('[data-supply="2"] [data-testid="add"]').trigger('click')
    viewport(899)
    await w.vm.$nextTick()
    expect(w.find('.sh-app').attributes('data-layout')).toBe('phone')
    viewport(900)
    await w.vm.$nextTick()
    expect(w.find('.sh-app').attributes('data-layout')).toBe('wide')
    expect(w.find('[data-testid="pick-panel"]').exists()).toBe(true)
    expect(w.find('[data-testid="list-tab"] [data-supply="2"]').exists()).toBe(true)
  })

  it('opens wide when matchMedia does not exist (nothing to ask), as a phone', () => {
    delete window.matchMedia
    const w = open()
    expect(w.find('.sh-app').attributes('data-layout')).toBe('phone')
  })
})

describe('ShoppingApp: picking and saving end to end', () => {
  it('a + in the pick panel puts the supply in the list at once and saves once, whole, after the debounce', async () => {
    width = 1024
    api.post.mockResolvedValue(payloadFixture())
    const w = open()
    await w.find('[data-supply="2"] [data-testid="add"]').trigger('click')
    // the list shows it before any save
    const row = w.find('[data-testid="list-tab"] [data-supply="2"]')
    expect(row.exists()).toBe(true)
    expect(row.find('input').element.value).toBe('1')
    expect(api.post).not.toHaveBeenCalled()
    await w.find('[data-supply="2"] [aria-label="Περισσότερα"]').trigger('click')
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS)
    expect(api.post).toHaveBeenCalledTimes(1)
    expect(api.post.mock.calls[0][1].date).toBe('2026-11-05')
    expect(api.post.mock.calls[0][1].entries).toContainEqual({ supplyId: 2, quantity: 2 })
  })

  it('typing in the note saves it', async () => {
    api.post.mockResolvedValue(payloadFixture())
    const w = open()
    await w.find('[data-testid="note"]').setValue('Δύο κρασιά παραπάνω')
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS)
    expect(api.post.mock.calls[0][1].notes).toBe('Δύο κρασιά παραπάνω')
  })

  it('removing the last item shows the empty state', async () => {
    const w = open(emptyPayload({ list: { note: '', entries: [{ supplyId: 1, quantity: 1 }] } }))
    await w.find('[data-testid="open-pick"]').trigger('click')
    await w.find('[data-supply="1"] [aria-label="Λιγότερα"]').trigger('click')
    await w.find('[data-testid="done"]').trigger('click')
    expect(w.find('[data-testid="empty"]').exists()).toBe(true)
  })

  it('a 409 shows the rollover notice and the new day\'s list', async () => {
    width = 1024
    api.post.mockRejectedValue(new ApiError(409, 'conflict', 'x', { activeDate: '2026-11-06' }))
    api.get.mockResolvedValue(tomorrowPayload())
    const w = open()
    await w.find('[data-supply="2"] [data-testid="add"]').trigger('click')
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS)
    await flushPromises()
    expect(plain(w.find('[data-testid="list-tab"] h2').text())).toBe('Αύριο · Παρασκευή 6 Νοεμβρίου')
    expect(plain(w.find('[data-testid="toast"]').text())).toContain('Η λίστα πέρασε στην επόμενη μέρα')
  })

  it('shows the save state: unsaved while the debounce runs, saved after', async () => {
    api.post.mockResolvedValue(payloadFixture())
    const w = open()
    expect(w.find('[data-testid="save-state"]').text()).toBe('')
    await w.find('[data-testid="note"]').setValue('x')
    expect(w.find('[data-testid="save-state"]').text()).toBe('Αποθήκευση…')
    await vi.advanceTimersByTimeAsync(SAVE_DELAY_MS)
    await flushPromises()
    expect(w.find('[data-testid="save-state"]').text()).toBe('Αποθηκεύτηκε')
  })
})
