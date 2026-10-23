import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import DayChips from './DayChips.vue'

describe('DayChips', () => {
  it('renders the seven Greek short names with the pressed state', () => {
    const w = mount(DayChips, { props: { modelValue: [1, 5] } })
    const chips = w.findAll('button')
    expect(chips.map((c) => c.text())).toEqual(['Δευ', 'Τρί', 'Τετ', 'Πέμ', 'Παρ', 'Σάβ', 'Κυρ'])
    expect(w.find('[data-test="day-1"]').attributes('aria-pressed')).toBe('true')
    expect(w.find('[data-test="day-5"]').attributes('aria-pressed')).toBe('true')
    expect(w.find('[data-test="day-2"]').attributes('aria-pressed')).toBe('false')
    expect(w.find('[data-test="day-7"]').attributes('aria-pressed')).toBe('false')
  })

  it('emits the toggled selection sorted, without mutating the prop', async () => {
    const modelValue = [5, 1]
    const w = mount(DayChips, { props: { modelValue } })
    await w.find('[data-test="day-3"]').trigger('click')
    expect(w.emitted('update:modelValue')[0]).toEqual([[1, 3, 5]])
    await w.find('[data-test="day-1"]').trigger('click')
    expect(w.emitted('update:modelValue')[1]).toEqual([[5]])
    expect(modelValue).toEqual([5, 1])
  })
})
