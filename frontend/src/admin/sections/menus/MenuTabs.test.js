import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import MenuTabs from './MenuTabs.vue'

const menus = [
  { id: 1, name: 'À la carte', note: 'Σάλα', menuType: 'a_la_carte', isActive: true, itemCount: 335 },
  { id: 11, name: 'Take Out', note: null, menuType: 'take_out', isActive: false, itemCount: 15 },
]

describe('MenuTabs', () => {
  it('renders one tab per menu with note-or-type and count, fades inactive menus and emits', async () => {
    const w = mount(MenuTabs, { props: { menus, modelValue: 1, busy: false } })
    const tabs = w.findAll('.bo-tab')
    expect(tabs).toHaveLength(2)
    expect(tabs[0].find('.bo-tab__label').text()).toBe('À la carte')
    expect(tabs[0].find('.bo-tab__note').text()).toBe('Σάλα · 335 προϊόντα')
    expect(tabs[0].classes()).toContain('is-active')
    expect(tabs[1].classes()).toContain('bo-tab--inactive')
    expect(tabs[1].find('.bo-tab__note').text()).toBe('ανενεργό · Take-out · 15 προϊόντα')
    await tabs[1].trigger('click')
    expect(w.emitted('update:modelValue')[0]).toEqual([11])
    await w.find('[data-test="menu-settings"]').trigger('click')
    expect(w.emitted('settings')).toHaveLength(1)
    await w.find('[data-test="menu-create"]').trigger('click')
    expect(w.emitted('create')).toHaveLength(1)
  })

  it('hides the settings button without a selected menu', () => {
    const w = mount(MenuTabs, { props: { menus: [], modelValue: null, busy: false } })
    expect(w.find('[data-test="menu-settings"]').exists()).toBe(false)
    expect(w.find('[data-test="menu-create"]').exists()).toBe(true)
  })
})
