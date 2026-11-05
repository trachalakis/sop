import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import HomeApp from './HomeApp.vue'
import { offPayload, onPayload, stalePayload, startedAnswer, endedAnswer, APPS } from './fixtures.js'

const plain = (s) => s.replace(/ /g, ' ').replace(/\s+/g, ' ').trim()
const text = (w, id) => plain(w.find(`[data-testid="${id}"]`).text())
let mounted
const open = (props) => (mounted = mount(HomeApp, { props, attachTo: document.body }))

beforeEach(() => {
  api.get.mockReset()
  api.post.mockReset()
  vi.useFakeTimers()
  vi.setSystemTime(new Date('2031-06-01T09:00:00Z')) // a phone five years off
})
afterEach(() => {
  mounted?.unmount()
  mounted = undefined
  vi.useRealTimers()
})

describe('HomeApp header', () => {
  it("greets by name from the payload's own hour and links Αποσύνδεση to /logout", () => {
    const w = open(offPayload())
    expect(text(w, 'greeting')).toBe('Καλησπέρα, Μαρία Κ.')
    const out = w.find('[data-testid="sign-out"]')
    expect(out.element.tagName).toBe('A')
    expect(out.attributes('href')).toBe('/logout')
    expect(plain(out.text())).toBe('Αποσύνδεση')
  })

  it('says Καλημέρα in the morning, by serverNow (Athens), not by the phone', () => {
    const w = open(offPayload({ serverNow: '2026-11-05T09:10:00+02:00' }))
    expect(text(w, 'greeting')).toBe('Καλημέρα, Μαρία Κ.')
  })

  it('shows the date from serverNow in el-GR', () => {
    expect(text(open(offPayload()), 'date')).toBe('Πέμπτη 5 Νοεμβρίου')
  })
})

describe('HomeApp shift card', () => {
  it("off: «Εκτός βάρδιας», today's minutes from the payload, a green Start", () => {
    const w = open(offPayload())
    expect(w.find('section[data-state="off"]').exists()).toBe(true)
    expect(text(w, 'pill')).toBe('Εκτός βάρδιας')
    expect(text(w, 'today')).toBe('3ω 07λ')
    expect(text(w, 'today-sub')).toBe('σήμερα')
    expect(text(w, 'toggle')).toBe('Έναρξη βάρδιας')
    expect(text(w, 'note')).toBe('Πατήστε όταν ξεκινάτε δουλειά · θα καταγραφεί στις 20:40')
  })

  it('nothing recorded today says so', () => {
    expect(text(open(offPayload({ minutesToday: 0 })), 'today-sub')).toBe('τίποτα καταγεγραμμένο σήμερα')
  })

  it('on: «Σε βάρδια από 18:30», minutesToday (not the shift length), a red End', () => {
    const w = open(onPayload({ minutesToday: 250 }))
    expect(w.find('section[data-state="on"]').exists()).toBe(true)
    expect(text(w, 'pill')).toBe('Σε βάρδια από 18:30')
    expect(text(w, 'today')).toBe('4ω 10λ')
    expect(text(w, 'today-sub')).toBe('σήμερα μέχρι τώρα')
    expect(text(w, 'toggle')).toBe('Λήξη βάρδιας')
    expect(w.find('[data-testid="toggle"]').classes()).toContain('hm-shift__button--end')
  })

  it('does not tick: the figure is unchanged after minutes pass on the phone', async () => {
    const w = open(onPayload())
    vi.advanceTimersByTime(10 * 60 * 1000)
    await flushPromises()
    expect(text(w, 'today')).toBe('3ω 07λ')
  })

  it('stale: the date, the manager line, and a disabled button', () => {
    const w = open(stalePayload())
    expect(w.find('section[data-state="stale"]').exists()).toBe(true)
    expect(text(w, 'pill')).toBe('Ανοιχτή βάρδια από Τρί 3 Νοε')
    expect(w.find('[data-testid="manager-line"]').exists()).toBe(true)
    expect(w.find('[data-testid="toggle"]').attributes('disabled')).toBeDefined()
    expect(text(w, 'today')).toBe('0ω 57λ')
  })

  it('tapping Start toggles via the Hours endpoint, then re-reads /api/home and shows the new state and a toast', async () => {
    api.post.mockResolvedValue(startedAnswer())
    api.get.mockResolvedValue(onPayload({ minutesToday: 187, shift: { checkInAt: '2026-11-05T20:40:05+02:00', elapsedMinutes: 0, stale: false, rate: 12, earnedSoFar: 0 } }))
    const w = open(offPayload())
    await w.find('[data-testid="toggle"]').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/users-app/api/hours/toggle', {})
    expect(api.get).toHaveBeenCalledWith('/users-app/api/home')
    expect(text(w, 'pill')).toBe('Σε βάρδια από 20:40')
    expect(text(w, 'toggle')).toBe('Λήξη βάρδιας')
    expect(text(w, 'toast')).toBe('Η βάρδια ξεκίνησε στις 20:40')
  })

  it('tapping End refreshes the minutes from the re-read', async () => {
    api.post.mockResolvedValue(endedAnswer())
    api.get.mockResolvedValue(offPayload({ minutesToday: 190 }))
    const w = open(onPayload())
    await w.find('[data-testid="toggle"]').trigger('click')
    await flushPromises()
    expect(text(w, 'today')).toBe('3ω 10λ')
    expect(text(w, 'pill')).toBe('Εκτός βάρδιας')
  })

  it('disables the button while the request is out', async () => {
    let finish
    api.post.mockReturnValue(new Promise((r) => { finish = r }))
    api.get.mockResolvedValue(offPayload())
    const w = open(onPayload())
    await w.find('[data-testid="toggle"]').trigger('click')
    expect(w.find('[data-testid="toggle"]').attributes('disabled')).toBeDefined()
    finish(endedAnswer())
    await flushPromises()
    expect(w.find('[data-testid="toggle"]').attributes('disabled')).toBeUndefined()
  })

  it('a 409 surfaces as an error toast and the card follows the re-read', async () => {
    api.post.mockRejectedValue(new ApiError(409, 'conflict', 'Η βάρδια έχει ήδη ξεκινήσει.', { status: 'two_open' }))
    api.get.mockResolvedValue(onPayload())
    const w = open(offPayload())
    await w.find('[data-testid="toggle"]').trigger('click')
    await flushPromises()
    const toast = w.find('[data-testid="toast"]')
    expect(plain(toast.text())).toBe('Η βάρδια έχει ήδη ξεκινήσει.')
    expect(toast.classes()).toContain('hm-toast--error')
    expect(text(w, 'pill')).toBe('Σε βάρδια από 18:30')
  })
})

describe('HomeApp launcher', () => {
  it("lists the payload's apps as links and nothing else", () => {
    const w = open(offPayload({ apps: [APPS[0], APPS[3]] }))
    const tiles = w.findAll('[data-testid="launcher"] a')
    expect(tiles.map((a) => a.attributes('href'))).toEqual(['/orders-app/', '/users-app/hours'])
  })

  it('draws no launcher section for no apps', () => {
    expect(open(offPayload({ apps: [] })).findAll('[data-testid="launcher"] a')).toHaveLength(0)
  })

  it('never says payslip', () => {
    expect(open(onPayload()).text()).not.toMatch(/μισθοδοσ|payslip/i)
  })
})
