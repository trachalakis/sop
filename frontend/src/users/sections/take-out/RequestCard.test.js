import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import RequestCard from './RequestCard.vue'
import { requestRow, iso } from './fixtures.js'

const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const open = (extra = {}, props = {}) => mount(RequestCard, { props: { request: requestRow(5, extra), serverNow: iso(20, 50), ...props } })

describe('RequestCard', () => {
  it('shows who asked, how long ago (from serverNow), the lines with their options, the note and the total', () => {
    const w = open()
    expect(tid(w, 'request-name').text()).toBe('Νίκος Π.')
    expect(tid(w, 'request-phone').text()).toBe('6900000000')
    expect(tid(w, 'request-due').text()).toBe('ελήφθη 20:44 · πριν 6 λεπτά')
    const lines = w.findAll('[data-testid="request-line"]').map((l) => l.text())
    expect(lines).toEqual(['2× Γύρος χοιρινός (Πίτα, Τζατζίκι)', '1× Cola'])
    expect(tid(w, 'request-note').text()).toBe('χωρίς αλάτι')
    expect(tid(w, 'request-total').text().replace(/\s/g, ' ')).toMatch(/9,00\s?€/)
  })

  it('copes with no name, phone or note', () => {
    const w = open({ customerName: null, customerPhone: '', notes: '' })
    expect(tid(w, 'request-name').text()).toBe('Online παραγγελία')
    expect(tid(w, 'request-phone').exists()).toBe(false)
    expect(tid(w, 'request-note').exists()).toBe(false)
  })

  it('accept emits the request; reject takes two taps (the first only asks "sure?")', async () => {
    const w = open()
    await tid(w, 'request-accept').trigger('click')
    expect(w.emitted('accept')[0][0].id).toBe(5)
    await tid(w, 'request-reject').trigger('click')
    expect(w.emitted('reject')).toBeUndefined()
    expect(tid(w, 'request-reject').text()).toBe('Ναι, απόρριψη')
    await tid(w, 'request-reject').trigger('click')
    expect(w.emitted('reject')[0][0].id).toBe(5)
  })

  it('disables both buttons while a write is in flight', () => {
    const w = open({}, { busy: true })
    expect(tid(w, 'request-accept').attributes('disabled')).toBeDefined()
    expect(tid(w, 'request-reject').attributes('disabled')).toBeDefined()
  })
})
