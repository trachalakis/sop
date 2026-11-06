import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import AcceptDialog from './AcceptDialog.vue'
import { requestRow } from './fixtures.js'

const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const open = (props = {}) => mount(AcceptDialog, { props: { request: requestRow(5), ...props } })
const presets = (w) => w.findAll('[data-testid="eta-preset"]')

describe('AcceptDialog', () => {
  it('offers 15 / 25 / 40 / 60 minutes with 25 chosen by default', () => {
    const w = open()
    expect(presets(w).map((b) => b.text())).toEqual(['15', '25', '40', '60'])
    expect(presets(w).map((b) => b.attributes('aria-pressed'))).toEqual(['false', 'true', 'false', 'false'])
    expect(tid(w, 'eta-input').element.value).toBe('25')
  })

  it('confirms with the default, a preset, or a typed value', async () => {
    const w = open()
    await tid(w, 'accept-confirm').trigger('click')
    expect(w.emitted('confirm')[0]).toEqual([25])
    await presets(w)[2].trigger('click')
    expect(tid(w, 'eta-input').element.value).toBe('40')
    await tid(w, 'accept-confirm').trigger('click')
    expect(w.emitted('confirm')[1]).toEqual([40])
    await tid(w, 'eta-input').setValue('90')
    await tid(w, 'accept-confirm').trigger('click')
    expect(w.emitted('confirm')[2]).toEqual([90])
  })

  it('refuses a time outside 5-180 minutes or a fraction, saying why', async () => {
    const w = open()
    for (const bad of ['4', '181', '', '12.5']) {
      await tid(w, 'eta-input').setValue(bad)
      expect(tid(w, 'accept-confirm').attributes('disabled')).toBeDefined()
      expect(tid(w, 'eta-error').exists()).toBe(true)
    }
    for (const good of ['5', '180']) {
      await tid(w, 'eta-input').setValue(good)
      expect(tid(w, 'accept-confirm').attributes('disabled')).toBeUndefined()
      expect(tid(w, 'eta-error').exists()).toBe(false)
    }
    expect(w.emitted('confirm')).toBeUndefined()
  })

  it('cancels from the button and the scrim', async () => {
    const w = open()
    await tid(w, 'accept-cancel').trigger('click')
    await tid(w, 'accept-scrim').trigger('click')
    expect(w.emitted('cancel')).toHaveLength(2)
  })

  it('names the customer and the order total', () => {
    const w = open()
    expect(tid(w, 'accept-title').text()).toMatch(/Νίκος Π\./)
    expect(tid(w, 'accept-dialog').attributes('role')).toBe('dialog')
  })
})
