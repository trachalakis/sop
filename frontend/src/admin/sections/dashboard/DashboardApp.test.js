import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

import { api } from '../../lib/api.js'
import DashboardApp from './DashboardApp.vue'
import { POLL_MS } from './dashboard.js'
import { emptyPayload, payload } from './fixtures.js'

describe('DashboardApp', () => {
  beforeEach(() => { vi.useFakeTimers(); api.get.mockReset() })
  afterEach(() => vi.useRealTimers())

  it('titles the page and prints the payload\'s own date line', () => {
    const w = mount(DashboardApp, { props: payload() })
    expect(w.find('.bo-header__title').text()).toBe('Πίνακας ελέγχου')
    expect(w.find('.bo-header__summary').text()).toBe('Σάββατο 7 Νοεμβρίου · 20:50')
  })

  it('draws every panel, and no "needs attention" section', () => {
    const w = mount(DashboardApp, { props: payload() })
    expect(w.findAll('[data-test="kpi"]')).toHaveLength(4)
    expect(w.findAll('[data-test="bar"]')).toHaveLength(10)
    expect(w.findAll('[data-test="item"]')).toHaveLength(3)
    expect(w.findAll('[data-test^="row-"]')).toHaveLength(4)
    expect(w.findAll('[data-test="person"]')).toHaveLength(3)
    expect(w.text()).not.toMatch(/χρειάζονται|Needs attention/i)
  })

  it('renders an all-empty payload without erroring', () => {
    const w = mount(DashboardApp, { props: emptyPayload() })
    expect(w.find('[data-test="stale"]').exists()).toBe(false)
    expect(w.findAll('[data-test="empty"]').length).toBeGreaterThanOrEqual(3)
  })

  it('applies a poll answer to every panel, and says quietly when a poll fails', async () => {
    api.get.mockResolvedValueOnce(payload({ dateLine: 'Σάββατο 7 Νοεμβρίου · 20:51' })).mockRejectedValueOnce(new Error('x'))
    const w = mount(DashboardApp, { props: payload() })
    await vi.advanceTimersByTimeAsync(POLL_MS)
    expect(w.find('.bo-header__summary').text()).toBe('Σάββατο 7 Νοεμβρίου · 20:51')
    expect(w.find('[data-test="stale"]').exists()).toBe(false)
    await vi.advanceTimersByTimeAsync(POLL_MS)
    expect(w.find('[data-test="stale"]').text()).toContain('Η ανανέωση απέτυχε')
    expect(w.find('.bo-header__summary').text()).toBe('Σάββατο 7 Νοεμβρίου · 20:51')
  })
})
