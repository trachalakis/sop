import { describe, it, expect, afterEach } from 'vitest'
import { mount } from '@vue/test-utils'
import PrinterPicker from './PrinterPicker.vue'

const printers = [{ id: 1, name: 'Receipts' }, { id: 2, name: 'Bar' }]
let w
afterEach(() => w?.unmount())
const mountIt = (props) => { w = mount(PrinterPicker, { props: { printers, ...props }, attachTo: document.body }); return w }
const $ = (sel) => document.body.querySelector(sel)
const $$ = (sel) => document.body.querySelectorAll(sel)

describe('PrinterPicker', () => {
  it('renders one row per printer', () => {
    mountIt()
    expect($$('[data-test="printer"]')).toHaveLength(2)
    expect($('[data-test="confirm"]').disabled).toBe(true)
  })

  it('shows the empty state with none', () => {
    mountIt({ printers: [] })
    expect($('[data-test="empty"]')).not.toBeNull()
    expect($$('[data-test="printer"]')).toHaveLength(0)
  })

  it('emits the chosen printer on Print', async () => {
    mountIt()
    const radio = $$('[data-test="printer"] input')[1]
    radio.checked = true
    radio.dispatchEvent(new Event('change'))
    await w.vm.$nextTick()
    $('[data-test="confirm"]').click()
    expect(w.emitted('choose')[0][0]).toEqual(printers[1])
  })

  it("says what it prints: the page's hint, else the report sentence", () => {
    mountIt({ hint: 'Η πρόβλεψη' })
    expect($('[data-test="hint"]').textContent).toBe('Η πρόβλεψη')
    w.unmount()
    mountIt()
    expect($('[data-test="hint"]').textContent).toContain('αναφορά')
  })

  it('closes on Cancel and on Escape', () => {
    mountIt()
    $('[data-test="cancel"]').click()
    expect(w.emitted('close')).toHaveLength(1)
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    expect(w.emitted('close')).toHaveLength(2)
  })
})
