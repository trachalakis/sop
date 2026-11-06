import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import OrderActionsSheet from './OrderActionsSheet.vue'
import { orderRow } from './fixtures.js'

const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const open = () => mount(OrderActionsSheet, { props: { order: orderRow(12, 7) } })

describe('OrderActionsSheet', () => {
  it('titles the order with its number and the time it was taken', () => {
    const w = open()
    expect(tid(w, 'sheet-title').text()).toBe('Παραγγελία #7 · ελήφθη 20:12')
    expect(tid(w, 'sheet-sub').text()).toMatch(/2× Γύρος χοιρινός, Cola · 12,50/)
  })

  it('emits reprint-customer, reprint-kitchen and edit', async () => {
    const w = open()
    await tid(w, 'act-reprint-customer').trigger('click')
    await tid(w, 'act-reprint-kitchen').trigger('click')
    await tid(w, 'act-edit').trigger('click')
    expect(w.emitted('reprint-customer')).toHaveLength(1)
    expect(w.emitted('reprint-kitchen')).toHaveLength(1)
    expect(w.emitted('edit')).toHaveLength(1)
  })

  it('needs a second tap to cancel the whole order', async () => {
    const w = open()
    await tid(w, 'act-cancel').trigger('click')
    expect(w.emitted('cancel')).toBeUndefined()
    expect(tid(w, 'act-cancel').text()).toBe('Ναι, ακύρωση του #7')
    expect(tid(w, 'cancel-hint').exists()).toBe(true)
    await tid(w, 'act-cancel').trigger('click')
    expect(w.emitted('cancel')).toHaveLength(1)
  })

  it('closes from the close button and the scrim', async () => {
    const w = open()
    await tid(w, 'sheet-close').trigger('click')
    await tid(w, 'sheet-scrim').trigger('click')
    expect(w.emitted('close')).toHaveLength(2)
  })
})
