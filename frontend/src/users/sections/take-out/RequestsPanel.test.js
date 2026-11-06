import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import RequestsPanel from './RequestsPanel.vue'
import { requestRow, iso } from './fixtures.js'

const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const cards = (w) => w.findAll('[data-testid="request-card"]')
const open = (requests = [requestRow(5), requestRow(6, { customerName: 'Μαρία Κ.' })]) =>
  mount(RequestsPanel, { props: { requests, serverNow: iso(20, 50) }, attachTo: document.body })

describe('RequestsPanel', () => {
  it('shows the waiting count and one card per request', () => {
    const w = open()
    expect(tid(w, 'requests-count').text()).toBe('2')
    expect(tid(w, 'requests-title').text()).toMatch(/Online αιτήματα/)
    expect(cards(w)).toHaveLength(2)
  })

  it('says nothing is waiting, with a zero count, when there are none', () => {
    const w = open([])
    expect(tid(w, 'requests-count').text()).toBe('0')
    expect(tid(w, 'requests-empty').exists()).toBe(true)
  })

  it('accept opens the ETA dialog (25 min); confirming emits the id and the chosen ETA and closes it', async () => {
    const w = open()
    await cards(w)[1].find('[data-testid="request-accept"]').trigger('click')
    expect(tid(w, 'accept-dialog').exists()).toBe(true)
    expect(tid(w, 'accept-title').text()).toMatch(/Μαρία Κ\./)
    await w.findAll('[data-testid="eta-preset"]')[3].trigger('click')
    await tid(w, 'accept-confirm').trigger('click')
    expect(w.emitted('accept')).toEqual([[{ id: 6, etaMinutes: 60 }]])
    expect(tid(w, 'accept-dialog').exists()).toBe(false)
  })

  it('cancelling the dialog emits nothing', async () => {
    const w = open()
    await cards(w)[0].find('[data-testid="request-accept"]').trigger('click')
    await tid(w, 'accept-cancel').trigger('click')
    expect(tid(w, 'accept-dialog').exists()).toBe(false)
    expect(w.emitted('accept')).toBeUndefined()
  })

  it('reject (two taps) emits the id', async () => {
    const w = open()
    const reject = cards(w)[0].find('[data-testid="request-reject"]')
    await reject.trigger('click')
    await reject.trigger('click')
    expect(w.emitted('reject')).toEqual([[5]])
  })

  it('a request that leaves the list (taken elsewhere) closes its dialog', async () => {
    const w = open()
    await cards(w)[0].find('[data-testid="request-accept"]').trigger('click')
    await w.setProps({ requests: [requestRow(6)] })
    expect(tid(w, 'accept-dialog').exists()).toBe(false)
    expect(cards(w)).toHaveLength(1)
  })
})
