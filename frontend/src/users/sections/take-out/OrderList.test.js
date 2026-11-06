import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import OrderList from './OrderList.vue'
import { payloadFixture } from './fixtures.js'

describe('OrderList', () => {
  it('draws one card per order, oldest as the server sent them, and forwards pay/more', async () => {
    const p = payloadFixture()
    const w = mount(OrderList, { props: { orders: p.orders, serverNow: p.serverNow } })
    expect(w.findAll('[data-testid="order-card"]')).toHaveLength(3)
    expect(w.find('[data-testid="list-label"]').text()).toBe('Περιμένουν να παραληφθούν')
    await w.findAll('[data-testid="order-pay"]')[1].trigger('click')
    await w.findAll('[data-testid="order-more"]')[2].trigger('click')
    expect(w.emitted('pay')[0][0].id).toBe(13)
    expect(w.emitted('more')[0][0].id).toBe(14)
  })

  it('says nothing is waiting when there are no orders', () => {
    const w = mount(OrderList, { props: { orders: [], serverNow: payloadFixture().serverNow } })
    expect(w.find('[data-testid="list-empty"]').text()).toMatch(/Τίποτα δεν περιμένει πληρωμή/)
    expect(w.findAll('[data-testid="order-card"]')).toHaveLength(0)
    expect(w.find('[data-testid="list-label"]').exists()).toBe(false)
  })
})
