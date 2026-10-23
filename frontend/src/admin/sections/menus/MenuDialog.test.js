import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import MenuDialog from './MenuDialog.vue'

const menus = [
  { id: 1, name: 'À la carte', note: null, menuType: 'a_la_carte', isActive: true, sectionCount: 12, itemCount: 335, archivedCount: 170 },
  { id: 7, name: 'Stuff', note: null, menuType: 'stuff', isActive: true, sectionCount: 3, itemCount: 38, archivedCount: 0 },
]

describe('MenuDialog', () => {
  it('creates a menu, optionally as a copy of another', async () => {
    const onSubmit = vi.fn().mockResolvedValue({})
    const w = mount(MenuDialog, { props: { open: true, mode: 'create', menu: null, menus, busy: false, onSubmit }, attachTo: document.body })
    expect(w.find('.bo-modal__title').text()).toBe('Νέο μενού')
    expect(w.find('[data-test="menu-submit"]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="menu-active"]').exists()).toBe(false)
    const cards = w.findAll('.bo-radio-card')
    expect(cards.map((c) => c.find('.bo-radio-card__title').text())).toEqual(['À la carte', 'Take-out', 'Delivery', 'Προσωπικό', 'Κενό μενού', 'Αντίγραφο του À la carte', 'Αντίγραφο του Stuff'])
    expect(cards[5].find('.bo-radio-card__desc').text()).toBe('12 κατηγορίες, 335 προϊόντα')
    await w.find('[data-test="menu-name"]').setValue(' Brunch ')
    await w.find('[data-test="menu-note"]').setValue('Κυριακές 11–15')
    await cards[1].trigger('click')
    await cards[6].trigger('click')
    await w.find('[data-test="menu-submit"]').trigger('click')
    await flushPromises()
    expect(onSubmit).toHaveBeenCalledWith({ name: 'Brunch', note: 'Κυριακές 11–15', menuType: 'take_out', copyFromMenuId: 7 })
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('edits a menu with the active toggle and shows a duplicate-name error', async () => {
    const onSubmit = vi.fn().mockRejectedValueOnce({ status: 409, fields: { name: 'Υπάρχει ήδη μενού με αυτό το όνομα' } }).mockResolvedValueOnce({})
    const w = mount(MenuDialog, { props: { open: true, mode: 'edit', menu: menus[1], menus, busy: false, onSubmit }, attachTo: document.body })
    expect(w.find('.bo-modal__title').text()).toBe('Ρυθμίσεις μενού')
    expect(w.find('[data-test="menu-name"]').element.value).toBe('Stuff')
    expect(w.findAll('.bo-radio-card')).toHaveLength(4)
    expect(w.findAll('.bo-radio-card')[3].classes()).toContain('is-on')
    await w.find('[data-test="menu-name"]').setValue('À la carte')
    await w.find('[data-test="menu-active"]').trigger('click')
    await w.find('[data-test="menu-submit"]').trigger('click')
    await flushPromises()
    expect(onSubmit).toHaveBeenCalledWith({ name: 'À la carte', note: null, menuType: 'stuff', isActive: false })
    expect(w.find('.bo-field.is-error .bo-field__hint').text()).toBe('Υπάρχει ήδη μενού με αυτό το όνομα')
    expect(w.emitted('close')).toBeUndefined()
    await w.find('[data-test="menu-name"]').setValue('Stuff 2')
    await w.find('[data-test="menu-submit"]').trigger('click')
    await flushPromises()
    expect(w.emitted('close')).toHaveLength(1)
  })
})
