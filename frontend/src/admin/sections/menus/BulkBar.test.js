import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import BulkBar from './BulkBar.vue'

describe('BulkBar', () => {
  it('shows the count and emits the actions', async () => {
    const w = mount(BulkBar, { props: { count: 3, busy: false } })
    expect(w.find('.bo-bulkbar__text').text()).toBe('3 προϊόντα επιλεγμένα')
    await w.find('[data-test="bulk-copy"]').trigger('click')
    await w.find('[data-test="bulk-out"]').trigger('click')
    await w.find('[data-test="bulk-in"]').trigger('click')
    await w.find('[data-test="bulk-clear"]').trigger('click')
    expect(w.emitted('copy')).toHaveLength(1)
    expect(w.emitted('stock')).toEqual([[false], [true]])
    expect(w.emitted('clear')).toHaveLength(1)
    await w.setProps({ count: 1, busy: true })
    expect(w.find('.bo-bulkbar__text').text()).toBe('1 προϊόν επιλεγμένο')
    expect(w.find('[data-test="bulk-out"]').attributes('disabled')).toBeDefined()
  })
})
