import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }
})
const printEntries = vi.fn()
vi.mock('./useTakeoutPrint.js', () => ({ useTakeoutPrint: () => ({ printEntries, reprint: vi.fn() }) }))
vi.mock('./menu.js', async (importOriginal) => ({ ...(await importOriginal()), fetchMenu: vi.fn() }))

import { api, ApiError } from '../../lib/api.js'
import { fetchMenu } from './menu.js'
import NewOrder from './NewOrder.vue'
import { menuFixture } from './fixtures.js'

let mounted
async function open(wide = false) {
  mounted = mount(NewOrder, { props: { wide }, attachTo: document.body })
  await flushPromises()
  return mounted
}
const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const row = (w, name) => w.findAll('[data-testid="menu-row"]').find((r) => r.text().includes(name))
const add = (w, name) => row(w, name).find('[data-testid="row-add"]').trigger('click')
const norm = (s) => s.replace(/\s/g, ' ')

beforeEach(() => {
  api.get.mockReset(); api.post.mockReset(); printEntries.mockReset(); fetchMenu.mockReset()
  fetchMenu.mockResolvedValue(menuFixture())
  api.post.mockResolvedValue({ ticketNumber: 12 })
  printEntries.mockResolvedValue({ queued: 2 })
})
afterEach(() => { mounted?.unmount(); document.body.innerHTML = '' })

describe('NewOrder: loading the menu', () => {
  it('shows loading, then the categories and items', async () => {
    let resolve
    fetchMenu.mockReturnValue(new Promise((r) => { resolve = r }))
    mounted = mount(NewOrder, { props: { wide: false } })
    expect(tid(mounted, 'menu-loading').exists()).toBe(true)
    resolve(menuFixture())
    await flushPromises()
    expect(tid(mounted, 'menu-loading').exists()).toBe(false)
    expect(mounted.findAll('[data-testid="category"]')).toHaveLength(2)
  })

  it('a failed read offers a retry that reads again', async () => {
    fetchMenu.mockRejectedValueOnce(new Error('x'))
    const w = await open()
    expect(tid(w, 'menu-error').exists()).toBe(true)
    await tid(w, 'menu-retry').trigger('click')
    await flushPromises()
    expect(tid(w, 'picker').exists()).toBe(true)
  })
})

describe('NewOrder: phone, two steps', () => {
  it('step 1: the bar totals the order and moves on only with something in it', async () => {
    const w = await open()
    expect(tid(w, 'to-payment').attributes('disabled')).toBeDefined()
    await add(w, 'Σουβλάκι')
    await row(w, 'Σουβλάκι').find('[data-testid="row-more"]').trigger('click')
    expect(tid(w, 'bar-total').text()).toMatch(/^4,40\s?€$/)
    expect(norm(tid(w, 'bar-line').text())).toBe('2 προϊόντα · 2× Σουβλάκι καλαμάκι')
    await tid(w, 'to-payment').trigger('click')
    expect(tid(w, 'cart').exists()).toBe(true)
    expect(w.find('[data-testid="picker"]').exists()).toBe(false)
    await tid(w, 'back-to-items').trigger('click')
    expect(tid(w, 'picker').exists()).toBe(true)
    expect(tid(w, 'bar-total').text()).toMatch(/^4,40\s?€$/)
  })

  it('back from step 1 leaves for the list', async () => {
    const w = await open()
    await tid(w, 'back').trigger('click')
    expect(w.emitted('cancel')).toHaveLength(1)
  })

  it('the + of an item with a required group opens the dialog; Add puts the line in with its extras', async () => {
    const w = await open()
    await add(w, 'Γύρος')
    expect(tid(w, 'options').exists()).toBe(true)
    expect(tid(w, 'options-add').attributes('disabled')).toBeDefined()
    const bread = w.findAll('[data-testid="options-choice"]').find((c) => c.text().includes('Ψωμάκι'))
    await bread.trigger('click')
    await tid(w, 'options-add').trigger('click')
    expect(tid(w, 'options').exists()).toBe(false)
    expect(tid(w, 'bar-total').text()).toMatch(/^7,50\s?€$/)
    await tid(w, 'to-payment').trigger('click')
    expect(tid(w, 'cart-line-opts').text()).toBe('Ψωμάκι')
  })

  it('a row stepper steps the most recent line of that item, and removes it at zero', async () => {
    const w = await open()
    await add(w, 'Σουβλάκι')
    await row(w, 'Σουβλάκι').find('[data-testid="row-more"]').trigger('click')
    expect(row(w, 'Σουβλάκι').find('[data-testid="row-qty"]').text()).toBe('2')
    await row(w, 'Σουβλάκι').find('[data-testid="row-less"]').trigger('click')
    await row(w, 'Σουβλάκι').find('[data-testid="row-less"]').trigger('click')
    expect(row(w, 'Σουβλάκι').find('[data-testid="row-add"]').exists()).toBe(true)
    expect(tid(w, 'to-payment').attributes('disabled')).toBeDefined()
  })
})

async function toPlace(w) {
  await add(w, 'Σουβλάκι')
  if (tid(w, 'to-payment').exists()) await tid(w, 'to-payment').trigger('click')
}

describe('NewOrder: placing', () => {
  it('pay at pickup (the default): POSTs the cart with markAsPaid false, prints with it, shows the numbered ticket, tells the app', async () => {
    const w = await open()
    await toPlace(w)
    await tid(w, 'kitchen-note').setValue('χωρίς κρεμμύδι')
    await tid(w, 'place').trigger('click')
    await flushPromises()

    expect(api.post).toHaveBeenCalledTimes(1)
    expect(api.post).toHaveBeenCalledWith('/take-out/create', {
      notes: 'χωρίς κρεμμύδι',
      markAsPaid: false,
      orderEntries: [{ menuItem: { id: 11 }, quantity: 1, timing: 1, notes: '', weight: null, orderEntryExtras: [] }],
    })
    expect(printEntries).toHaveBeenCalledTimes(1)
    const [entries, options] = printEntries.mock.calls[0]
    expect(options).toEqual({ ticketNumber: 12, notes: 'χωρίς κρεμμύδι', label: 'TAKE AWAY', markAsPaid: false })
    expect(entries[0].menuItem.id).toBe(11)
    expect(entries[0].menuItem.printers).toEqual([{ id: 1, name: 'Kitchen', printerAddress: '10.0.0.5' }])

    expect(tid(w, 'placed').exists()).toBe(true)
    expect(tid(w, 'placed-title').text()).toBe('Παραγγελία #12')
    expect(tid(w, 'placed-ticket').exists()).toBe(true)
    expect(w.emitted('placed')).toHaveLength(1)
  })

  it('paid now: markAsPaid true all the way through, and no customer ticket on the placed view', async () => {
    const w = await open()
    await toPlace(w)
    await tid(w, 'pay-now').trigger('click')
    expect(tid(w, 'place').text()).toMatch(/^Καταχώρηση και είσπραξη 2,20\s?€$/)
    await tid(w, 'place').trigger('click')
    await flushPromises()
    expect(api.post.mock.calls[0][1].markAsPaid).toBe(true)
    expect(printEntries.mock.calls[0][1].markAsPaid).toBe(true)
    expect(tid(w, 'placed').exists()).toBe(true)
    expect(tid(w, 'placed-ticket').exists()).toBe(false)
  })

  it('a refused create keeps the cart, shows the sentence, prints nothing, and can be placed again', async () => {
    api.post.mockRejectedValueOnce(new ApiError(500, 'error', 'Κάτι πήγε στραβά'))
    const w = await open()
    await toPlace(w)
    await tid(w, 'place').trigger('click')
    await flushPromises()
    expect(tid(w, 'place-error').text()).toBe('Κάτι πήγε στραβά')
    expect(printEntries).not.toHaveBeenCalled()
    expect(tid(w, 'placed').exists()).toBe(false)
    expect(w.emitted('placed')).toBeUndefined()
    await tid(w, 'place').trigger('click')
    await flushPromises()
    expect(tid(w, 'placed').exists()).toBe(true)
  })

  it('a print that fails still lands on the placed view, saying it did not print', async () => {
    printEntries.mockRejectedValue(new Error('no composer'))
    const w = await open()
    await toPlace(w)
    await tid(w, 'place').trigger('click')
    await flushPromises()
    expect(tid(w, 'placed').exists()).toBe(true)
    expect(tid(w, 'placed-not-printed').exists()).toBe(true)
    expect(w.emitted('placed')).toHaveLength(1)
  })

  it('zero queued jobs is also "did not print"', async () => {
    printEntries.mockResolvedValue({ queued: 0 })
    const w = await open()
    await toPlace(w)
    await tid(w, 'place').trigger('click')
    await flushPromises()
    expect(tid(w, 'placed-not-printed').exists()).toBe(true)
  })

  it('a second tap while the first is in flight posts once', async () => {
    let resolve
    api.post.mockReturnValue(new Promise((r) => { resolve = r }))
    const w = await open()
    await toPlace(w)
    await tid(w, 'place').trigger('click')
    await tid(w, 'place').trigger('click')
    expect(api.post).toHaveBeenCalledTimes(1)
    resolve({ ticketNumber: 3 })
    await flushPromises()
  })

  it('placed: back goes to the list, another starts a clean order', async () => {
    const w = await open()
    await toPlace(w)
    await tid(w, 'place').trigger('click')
    await flushPromises()
    await tid(w, 'placed-again').trigger('click')
    expect(tid(w, 'picker').exists()).toBe(true)
    expect(tid(w, 'to-payment').attributes('disabled')).toBeDefined()
    await toPlace(w)
    await tid(w, 'place').trigger('click')
    await flushPromises()
    await tid(w, 'placed-back').trigger('click')
    expect(w.emitted('done')).toHaveLength(1)
  })

  it('a per-kilo line posts its weight', async () => {
    const w = await open()
    await row(w, 'Τσιπούρα').find('[data-testid="row-add"]').trigger('click')
    await tid(w, 'options-weight').setValue('900')
    await tid(w, 'options-add').trigger('click')
    await tid(w, 'to-payment').trigger('click')
    await tid(w, 'place').trigger('click')
    await flushPromises()
    expect(api.post.mock.calls[0][1].orderEntries[0]).toMatchObject({ menuItem: { id: 12 }, weight: 900 })
  })
})

describe('NewOrder: tablet, side by side', () => {
  it('shows the menu and the order panel together, with no step bar', async () => {
    const w = await open(true)
    expect(tid(w, 'picker').exists()).toBe(true)
    expect(tid(w, 'cart').exists()).toBe(true)
    expect(tid(w, 'cart-empty').exists()).toBe(true)
    expect(tid(w, 'cart-bar').exists()).toBe(false)
    await add(w, 'Σουβλάκι')
    expect(tid(w, 'cart-empty').exists()).toBe(false)
    expect(tid(w, 'cart-total').text()).toMatch(/^2,20\s?€$/)
  })

  it('cannot place an empty order; the panel steppers change quantities', async () => {
    const w = await open(true)
    expect(tid(w, 'place').attributes('disabled')).toBeDefined()
    await add(w, 'Σουβλάκι')
    await tid(w, 'line-more').trigger('click')
    expect(tid(w, 'line-qty').text()).toBe('2')
    expect(tid(w, 'cart-total').text()).toMatch(/^4,40\s?€$/)
    await tid(w, 'place').trigger('click')
    await flushPromises()
    expect(api.post.mock.calls[0][1].orderEntries[0].quantity).toBe(2)
  })
})
