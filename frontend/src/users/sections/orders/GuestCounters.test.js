import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import GuestCounters from './GuestCounters.vue'

const btn = (w, key, which) => w.find(`[data-testid="counter-${key}"] [data-testid="${which}"]`)

describe('GuestCounters', () => {
  it('emits the next pair on + and −', async () => {
    const w = mount(GuestCounters, { props: { adults: 2, children: 1 } })
    await btn(w, 'adults', 'more').trigger('click')
    await btn(w, 'children', 'less').trigger('click')
    expect(w.emitted('update')).toEqual([[{ adults: 3, children: 1 }], [{ adults: 2, children: 0 }]])
  })

  it('disables a minus at 0 and a plus at 99', () => {
    const w = mount(GuestCounters, { props: { adults: 99, children: 0 } })
    expect(btn(w, 'children', 'less').attributes('disabled')).toBeDefined()
    expect(btn(w, 'adults', 'more').attributes('disabled')).toBeDefined()
    expect(btn(w, 'adults', 'less').attributes('disabled')).toBeUndefined()
  })

  it('with minTotal 1, the minus that would empty the table is disabled', () => {
    const w = mount(GuestCounters, { props: { adults: 1, children: 0, minTotal: 1, variant: 'detail' } })
    expect(btn(w, 'adults', 'less').attributes('disabled')).toBeDefined()
    expect(btn(w, 'children', 'more').attributes('disabled')).toBeUndefined()
  })
})
