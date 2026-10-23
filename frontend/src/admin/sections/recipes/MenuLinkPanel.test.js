import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import MenuLinkPanel from './MenuLinkPanel.vue'

const link = (over = {}) => ({ id: 11, name: 'Μπιφτέκι', menuName: 'À la carte', price: 12.5, foodCost: 0.3, ...over })
const item = (over = {}) => ({ id: 21, name: 'Μπιφτέκι', menuName: 'Take away', price: 9.5, recipeId: null, isDrink: false, ...over })

const apiError = (message) => Object.assign(new Error(message), { name: 'ApiError', status: 409, code: 'conflict', fields: {} })

function mountPanel(over = {}, props = {}) {
  const onLink = over.onLink || vi.fn().mockResolvedValue({})
  const onUnlink = over.onUnlink || vi.fn().mockResolvedValue({})
  const w = mount(MenuLinkPanel, {
    props: { links: [link()], linkable: [item()], busy: false, onLink, onUnlink, ...props },
    attachTo: document.body,
  })
  return { w, onLink, onUnlink }
}
const hook = (w, name) => w.find(`[data-test="${name}"]`)

describe('MenuLinkPanel', () => {
  let errors
  let warns
  beforeEach(() => {
    errors = vi.spyOn(console, 'error').mockImplementation(() => {})
    warns = vi.spyOn(console, 'warn').mockImplementation(() => {})
  })
  afterEach(() => {
    expect(errors).not.toHaveBeenCalled()
    expect(warns).not.toHaveBeenCalled()
    vi.restoreAllMocks()
    document.body.innerHTML = ''
  })

  it('titles the panel and shows a linked item with its menu, price and food cost', () => {
    const { w } = mountPanel()
    expect(w.text()).toContain('Στο μενού')
    const row = hook(w, 'link-11')
    expect(row.find('[data-test="link-name"]').text()).toBe('Μπιφτέκι')
    expect(row.find('[data-test="link-meta"]').text()).toBe('À la carte · πωλείται €12,50')
    expect(hook(w, 'fc-11').text()).toBe('30% food cost')
  })

  it('bands the food-cost chip green, amber and red', () => {
    const { w } = mountPanel({}, { links: [link({ id: 1, foodCost: 0.3 }), link({ id: 2, foodCost: 0.4 }), link({ id: 3, foodCost: 0.5 })] })
    expect(hook(w, 'fc-1').classes()).toContain('bo-chip--fc-good')
    expect(hook(w, 'fc-2').classes()).toContain('bo-chip--fc-warn')
    expect(hook(w, 'fc-3').classes()).toContain('bo-chip--fc-bad')
  })

  it('shows a dash in the amber band when the menu price is unknown', () => {
    const { w } = mountPanel({}, { links: [link({ foodCost: null })] })
    expect(hook(w, 'fc-11').text()).toBe('—')
    expect(hook(w, 'fc-11').classes()).toContain('bo-chip--fc-warn')
  })

  it('unlinks an item through its handler, and cannot while busy', async () => {
    const { w, onUnlink } = mountPanel()
    expect(hook(w, 'unlink-11').attributes('aria-label')).toBe('Αποσύνδεση Μπιφτέκι')
    await hook(w, 'unlink-11').trigger('click')
    await flushPromises()
    expect(onUnlink).toHaveBeenCalledWith(11)
    await w.setProps({ busy: true })
    expect(hook(w, 'unlink-11').attributes('disabled')).toBeDefined()
  })

  it('offers only the linkable items in the select, and links the chosen one', async () => {
    const { w, onLink } = mountPanel({}, { linkable: [item(), item({ id: 22, name: 'Μπιφτέκι μενού', menuName: 'Delivery', price: 10 })] })
    const options = hook(w, 'link-select').findAll('option')
    expect(options.map((o) => o.text())).toEqual([
      '+ Σύνδεση προϊόντος μενού…',
      'Μπιφτέκι · Take away · €9,50',
      'Μπιφτέκι μενού · Delivery · €10,00',
    ])
    expect(options.map((o) => o.element.value)).toEqual(['', '21', '22'])
    await hook(w, 'link-select').setValue('22')
    await flushPromises()
    expect(onLink).toHaveBeenCalledWith(22)
    expect(hook(w, 'link-select').element.value).toBe('')
  })

  it('shows the server message when a link is refused', async () => {
    const onLink = vi.fn().mockRejectedValue(apiError('Το προϊόν ανήκει σε άλλη συνταγή.'))
    const { w } = mountPanel({ onLink })
    await hook(w, 'link-select').setValue('21')
    await flushPromises()
    expect(hook(w, 'link-error').text()).toBe('Το προϊόν ανήκει σε άλλη συνταγή.')
  })

  it('clears a refusal when the select goes back to its placeholder', async () => {
    const onLink = vi.fn().mockRejectedValue(apiError('Το προϊόν ανήκει σε άλλη συνταγή.'))
    const { w } = mountPanel({ onLink })
    await hook(w, 'link-select').setValue('21')
    await flushPromises()
    expect(hook(w, 'link-error').exists()).toBe(true)
    await hook(w, 'link-select').setValue('')
    await flushPromises()
    expect(hook(w, 'link-error').exists()).toBe(false)
  })

  it('points the select at the refusal, so it is read out on the way back to the select', async () => {
    const onLink = vi.fn().mockRejectedValue(apiError('Το προϊόν ανήκει σε άλλη συνταγή.'))
    const { w } = mountPanel({ onLink })
    expect(hook(w, 'link-select').attributes('aria-describedby')).toBeUndefined()
    await hook(w, 'link-select').setValue('21')
    await flushPromises()
    expect(hook(w, 'link-select').attributes('aria-describedby')).toBe(hook(w, 'link-error').attributes('id'))
    expect(hook(w, 'link-error').attributes('id')).toBe('bo-recipe-link-error')
  })

  it('says when the recipe is on no menu, and offers the note either way', () => {
    const { w } = mountPanel({}, { links: [] })
    expect(hook(w, 'link-empty').text()).toBe('Δεν είναι συνδεδεμένη με κανένα προϊόν μενού ακόμη.')
    expect(hook(w, 'fc-note').text()).toBe('Food cost = κόστος συνταγής ÷ τιμή μενού. Στόχος 25–35% στο φαγητό.')
    const { w: full } = mountPanel()
    expect(hook(full, 'link-empty').exists()).toBe(false)
    expect(hook(full, 'fc-note').exists()).toBe(true)
  })
})
