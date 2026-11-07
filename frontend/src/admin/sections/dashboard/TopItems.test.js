import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import TopItems from './TopItems.vue'
import { payload } from './fixtures.js'

describe('TopItems', () => {
  it('lists the ranked items with category, quantity and money', () => {
    const w = mount(TopItems, { props: { items: payload().topItems } })
    const rows = w.findAll('[data-test="item"]')
    expect(rows).toHaveLength(3)
    expect(rows[0].find('[data-test="rank"]').text()).toBe('1')
    expect(rows[0].find('[data-test="name"]').text()).toBe('Κοτόπουλο σχάρας')
    expect(rows[0].find('[data-test="category"]').text()).toBe('Σχάρα')
    expect(rows[0].find('[data-test="qty"]').text()).toBe('23 τεμ.')
    expect(rows[0].find('[data-test="money"]').text()).toBe('€299')
  })

  it('links to the reports', () => {
    const w = mount(TopItems, { props: { items: payload().topItems } })
    expect(w.find('[data-test="all-reports"]').attributes('href')).toBe('/admin/reports')
  })

  it('has an empty state', () => {
    const w = mount(TopItems, { props: { items: [] } })
    expect(w.findAll('[data-test="item"]')).toHaveLength(0)
    expect(w.find('[data-test="empty"]').text()).toBe('Δεν έχει πουληθεί τίποτα ακόμη.')
  })
})
