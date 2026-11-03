import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import DayBar from './DayBar.vue'
import { payload, pastPayload, SERVER_NOW } from './fixtures.js'

const mountBar = (p = payload(), extra = {}) => mount(DayBar, { props: { day: p.day, serverNow: p.serverNow, ...extra } })
const input = (w) => w.find('[data-test="picker"]')
// The date input reports a chosen day on `change`.
const choose = async (w, value) => { input(w).element.value = value; await input(w).trigger('change') }

describe('DayBar', () => {
  it('shows the day in Greek, as the server wrote it', () => {
    expect(mountBar().find('[data-test="label"]').text()).toBe('Πέμπτη 5 Νοεμβρίου 2026')
  })

  it('disables Previous at the first day on record and Next on today', () => {
    const today = mountBar()
    expect(today.find('[data-test="prev"]').attributes('disabled')).toBeUndefined()
    expect(today.find('[data-test="next"]').attributes('disabled')).toBeDefined()

    const first = pastPayload()
    first.day = { ...first.day, key: '2026-10-20', hasPrev: false, hasNext: true }
    const w = mountBar(first)
    expect(w.find('[data-test="prev"]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="next"]').attributes('disabled')).toBeUndefined()
  })

  it('goes one calendar day back or forward, across a month boundary', async () => {
    const p = pastPayload()
    p.day = { ...p.day, key: '2026-11-01' }
    const w = mountBar(p)
    await w.find('[data-test="prev"]').trigger('click')
    await w.find('[data-test="next"]').trigger('click')
    expect(w.emitted('go')).toEqual([['2026-10-31'], ['2026-11-02']])
  })

  it('does not emit from a disabled arrow', async () => {
    const w = mountBar()
    await w.find('[data-test="next"]').trigger('click')
    expect(w.emitted('go')).toBeUndefined()
  })

  it('offers Back to today only when the day on screen is not today, and goes to the server\'s today', async () => {
    expect(mountBar().find('[data-test="to-today"]').exists()).toBe(false)
    const w = mountBar(pastPayload())
    const button = w.find('[data-test="to-today"]')
    expect(button.text()).toBe('Πίσω στη σημερινή')
    await button.trigger('click')
    expect(w.emitted('go')).toEqual([['2026-11-05']])
  })

  it('clamps the date picker to the days on record', async () => {
    const w = mountBar(pastPayload())
    expect(input(w).attributes('type')).toBe('date')
    expect(input(w).attributes('min')).toBe('2026-10-20')
    expect(input(w).attributes('max')).toBe('2026-11-05')
    expect(input(w).element.value).toBe('2026-11-04')

    await choose(w, '2026-11-02')
    expect(w.emitted('go')).toEqual([['2026-11-02']])
  })

  it('ignores a typed date outside the range, or a cleared one, and puts the field back', async () => {
    const w = mountBar(pastPayload())
    await choose(w, '2026-12-25')
    await choose(w, '2019-01-01')
    await choose(w, '')
    expect(w.emitted('go')).toBeUndefined()
    expect(input(w).element.value).toBe('2026-11-04')
  })

  it('reads the clock from the payload\'s serverNow on the Athens clock, not the browser\'s', () => {
    // 19:40 UTC is 21:40 in Athens in November
    const w = mountBar(payload(), { serverNow: '2026-11-05T19:40:00+00:00' })
    expect(w.find('[data-test="clock"]').text()).toBe('Τώρα 21:40 · οι ανοιχτές βάρδιες συνεχίζουν να μετράνε')
    expect(SERVER_NOW).toContain('21:40')
  })

  it('says Closed day for a past day', () => {
    expect(mountBar(pastPayload()).find('[data-test="clock"]').text()).toBe('Κλειστή ημέρα')
  })
})
