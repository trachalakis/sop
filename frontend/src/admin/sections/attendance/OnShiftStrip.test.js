import { describe, it, expect, vi, afterEach } from 'vitest'
import { mount } from '@vue/test-utils'
import OnShiftStrip from './OnShiftStrip.vue'
import { payload } from './fixtures.js'

const mountStrip = (people = payload().onShiftNow) => mount(OnShiftStrip, { props: { people } })
const cards = (w) => w.findAll('[data-test="on-shift"]')

describe('OnShiftStrip', () => {
  afterEach(() => vi.useRealTimers())

  it('lists everyone on shift with their check-in time and the hours the payload gives', () => {
    const w = mountStrip()
    expect(cards(w)).toHaveLength(2)
    expect(cards(w)[0].find('[data-test="name"]').text()).toBe('Ελένη Μαρινάκη')
    expect(cards(w)[0].find('[data-test="initials"]').text()).toBe('ΕΜ')
    // 698 minutes -> 11ω 38λ, whatever the browser's clock says
    expect(cards(w)[0].find('[data-test="since"]').text()).toBe('Από τις 10:02 · 11ω 38λ μέχρι τώρα')
    expect(cards(w)[1].find('[data-test="since"]').text()).toBe('Από τις 18:40 · 3ω 00λ μέχρι τώρα')
  })

  it('counts them in the heading', () => {
    expect(mountStrip().find('[data-test="heading"]').text()).toBe('Σε βάρδια τώρα · 2')
  })

  it('does not tick: the hours stay as the payload said while the browser clock moves on', async () => {
    vi.useFakeTimers()
    const w = mountStrip()
    await vi.advanceTimersByTimeAsync(10 * 60 * 1000)
    expect(cards(w)[0].find('[data-test="since"]').text()).toBe('Από τις 10:02 · 11ω 38λ μέχρι τώρα')
  })

  it('draws nothing at all when nobody is on shift', () => {
    const w = mountStrip([])
    expect(w.find('[data-test="on-shift-strip"]').exists()).toBe(false)
    expect(w.text()).toBe('')
  })
})
