import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import {
  BoIcon, BoHeader, BoSwitch, BoField, BoToggleRow, BoConfirmInline, BoToast, BoEmpty, BoReorder,
  BoTabs, BoSegmented, BoChip, BoRadioCard, BoDrawer, BoModal,
} from './index.js'
import { useToast } from '../lib/toast.js'

describe('components', () => {
  it('BoIcon renders an svg for a known name', () => {
    expect(mount(BoIcon, { props: { name: 'close' } }).find('svg').exists()).toBe(true)
  })

  it('BoHeader shows title, summary and slots', () => {
    const w = mount(BoHeader, { props: { title: 'Τραπέζια', summary: '3 τραπέζια' }, slots: { actions: '<button id="a">x</button>' } })
    expect(w.find('.bo-header__title').text()).toBe('Τραπέζια')
    expect(w.find('.bo-header__summary').text()).toBe('3 τραπέζια')
    expect(w.find('#a').exists()).toBe(true)
  })

  it('BoSwitch toggles and reflects aria state', async () => {
    const w = mount(BoSwitch, { props: { modelValue: false, label: 'Ορατό' } })
    expect(w.attributes('aria-checked')).toBe('false')
    await w.trigger('click')
    expect(w.emitted('update:modelValue')[0]).toEqual([true])
    await w.setProps({ modelValue: true })
    expect(w.classes()).toContain('is-on')
  })

  it('BoField shows error state', () => {
    const w = mount(BoField, { props: { label: 'Όνομα', error: 'Υποχρεωτικό' }, slots: { default: '<input class="bo-input">' } })
    expect(w.classes()).toContain('is-error')
    expect(w.find('.bo-field__hint').text()).toBe('Υποχρεωτικό')
  })

  it('BoField gives its message the id the input points at with aria-describedby', () => {
    const w = mount(BoField, { props: { label: 'Όνομα', for: 'f-name', error: 'Υποχρεωτικό' }, slots: { default: '<input id="f-name" class="bo-input">' } })
    expect(w.find('.bo-field__hint').attributes('id')).toBe('f-name-hint')
    expect(w.find('label').attributes('for')).toBe('f-name')
    const bare = mount(BoField, { props: { label: 'Όνομα', error: 'Υποχρεωτικό' } })
    expect(bare.find('.bo-field__hint').attributes('id')).toBeUndefined()
  })

  it('BoToggleRow emits on click', async () => {
    const w = mount(BoToggleRow, { props: { modelValue: true, title: 'T' } })
    await w.trigger('click')
    expect(w.emitted('update:modelValue')[0]).toEqual([false])
  })

  it('BoConfirmInline emits confirm and keep', async () => {
    const w = mount(BoConfirmInline, { props: { title: 'Διαγραφή;', confirmLabel: 'Διαγραφή', keepLabel: 'Διατήρηση' } })
    const buttons = w.findAll('button')
    await buttons[0].trigger('click')
    await buttons[1].trigger('click')
    expect(w.emitted('confirm')).toHaveLength(1)
    expect(w.emitted('keep')).toHaveLength(1)
  })

  it('BoToast renders the shared message', async () => {
    const w = mount(BoToast)
    expect(w.find('.bo-toast').exists()).toBe(false)
    useToast().show('Γεια')
    await w.vm.$nextTick()
    expect(w.find('.bo-toast').text()).toBe('Γεια')
  })

  it('BoEmpty renders dashed card variant', () => {
    const w = mount(BoEmpty, { props: { dashed: true }, slots: { default: 'Κενό' } })
    expect(w.classes()).toContain('bo-card--dashed')
    expect(w.text()).toBe('Κενό')
  })

  it('BoReorder disables and emits', async () => {
    const w = mount(BoReorder, { props: { upDisabled: true, downDisabled: false, upLabel: 'up', downLabel: 'down' } })
    const [up, down] = w.findAll('button')
    expect(up.attributes('disabled')).toBeDefined()
    await down.trigger('click')
    expect(w.emitted('down')).toHaveLength(1)
  })

  it('BoTabs and BoSegmented emit the picked id', async () => {
    const tabs = mount(BoTabs, { props: { tabs: [{ id: 'a', label: 'A', count: 2 }, { id: 'b', label: 'B' }], modelValue: 'a' } })
    expect(tabs.find('.bo-tab.is-active').text()).toContain('A')
    await tabs.findAll('.bo-tab')[1].trigger('click')
    expect(tabs.emitted('update:modelValue')[0]).toEqual(['b'])

    const seg = mount(BoSegmented, { props: { options: [{ id: 'list', label: 'Λίστα' }, { id: 'plan', label: 'Κάτοψη' }], modelValue: 'list' } })
    await seg.findAll('.bo-segmented__btn')[1].trigger('click')
    expect(seg.emitted('update:modelValue')[0]).toEqual(['plan'])
  })

  it('BoChip applies tone classes', () => {
    expect(mount(BoChip, { props: { tone: 'red' }, slots: { default: 'x' } }).classes()).toContain('bo-chip--red')
    expect(mount(BoChip, { props: { filter: true, tone: 'on' }, slots: { default: 'x' } }).classes()).toContain('bo-chip--filter')
  })

  it('BoRadioCard marks the selected option and emits', async () => {
    const w = mount(BoRadioCard, { props: { name: 'shape', options: [{ id: 's', title: 'Τετράγωνο' }, { id: 'r', title: 'Στρογγυλό' }], modelValue: 's' } })
    expect(w.findAll('.bo-radio-card')[0].classes()).toContain('is-on')
    await w.findAll('.bo-radio-card')[1].trigger('click')
    expect(w.emitted('update:modelValue')[0]).toEqual(['r'])
  })

  it('BoDrawer and BoModal render only when open and emit close from the backdrop', async () => {
    const d = mount(BoDrawer, { props: { open: false, title: 'T' } })
    expect(d.find('.bo-drawer').exists()).toBe(false)
    await d.setProps({ open: true })
    await d.find('.bo-drawer__backdrop').trigger('click')
    expect(d.emitted('close')).toHaveLength(1)

    const m = mount(BoModal, { props: { open: true, title: 'M' } })
    await m.find('.bo-modal__backdrop').trigger('click')
    expect(m.emitted('close')).toHaveLength(1)
  })

  it('BoDrawer and BoModal close on Escape while open', async () => {
    const d = mount(BoDrawer, { props: { open: true, title: 'T' }, attachTo: document.body })
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    expect(d.emitted('close')).toHaveLength(1)
    d.unmount()

    const m = mount(BoModal, { props: { open: false, title: 'M' }, attachTo: document.body })
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    expect(m.emitted('close')).toBeUndefined()
    m.unmount()
  })

  it('BoTabs renders the note slot and the inactive class', () => {
    const w = mount(BoTabs, {
      props: { tabs: [{ id: 1, label: 'A', count: 3, inactive: true }, { id: 2, label: 'B' }], modelValue: 2 },
      slots: { note: '<template #note="{ tab }">note {{ tab.id }}</template>' },
    })
    const tabs = w.findAll('.bo-tab')
    expect(tabs[0].classes()).toContain('bo-tab--inactive')
    expect(tabs[0].find('.bo-tab__note').text()).toBe('note 1')
    expect(tabs[0].find('.bo-tab__count').text()).toBe('3')
    expect(tabs[1].classes()).toContain('is-active')
  })

  it('BoIcon knows the gear and copy icons', () => {
    expect(mount(BoIcon, { props: { name: 'gear' } }).find('path').exists()).toBe(true)
    expect(mount(BoIcon, { props: { name: 'copy' } }).find('rect').exists()).toBe(true)
  })
})
