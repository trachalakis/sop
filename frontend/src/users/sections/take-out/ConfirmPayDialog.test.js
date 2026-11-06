import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import ConfirmPayDialog from './ConfirmPayDialog.vue'
import { orderRow } from './fixtures.js'

const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const open = (extra = {}) => mount(ConfirmPayDialog, { props: { order: orderRow(12, 7), ...extra } })

describe('ConfirmPayDialog', () => {
  it('asks to take the total for the numbered order and lists what it is', () => {
    const w = open()
    expect(tid(w, 'confirm-number').text()).toBe('#7')
    expect(tid(w, 'confirm-title').text().replace(/\s/g, ' ')).toMatch(/Είσπραξη 12,50\s?€;/)
    expect(tid(w, 'confirm-items').text()).toBe('2× Γύρος χοιρινός, Cola')
    expect(tid(w, 'confirm-yes').text().replace(/\s/g, ' ')).toMatch(/Ναι · 12,50\s?€/)
    expect(tid(w, 'confirm').attributes('role')).toBe('alertdialog')
  })

  it('confirms on yes, and cancels on "not yet" or the scrim', async () => {
    const w = open()
    await tid(w, 'confirm-yes').trigger('click')
    expect(w.emitted('confirm')).toHaveLength(1)
    await tid(w, 'confirm-no').trigger('click')
    await tid(w, 'confirm-scrim').trigger('click')
    expect(w.emitted('cancel')).toHaveLength(2)
  })

  it('cannot be confirmed twice while the payment is in flight', () => {
    expect(tid(open({ busy: true }), 'confirm-yes').attributes('disabled')).toBeDefined()
  })
})
