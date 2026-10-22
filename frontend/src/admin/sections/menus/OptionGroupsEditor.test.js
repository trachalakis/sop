import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import OptionGroupsEditor from './OptionGroupsEditor.vue'
import { groupsFromApi } from './menus.js'

function mountWith(groups) {
  const w = mount(OptionGroupsEditor, { props: { modelValue: groups, title: 'Ομάδες επιλογών', 'onUpdate:modelValue': (v) => w.setProps({ modelValue: v }) } })
  return w
}

describe('OptionGroupsEditor', () => {
  it('shows the empty state and adds a group with one empty choice', async () => {
    const w = mountWith([])
    expect(w.find('.bo-empty').text()).toContain('μέγεθος, ψήσιμο')
    await w.find('[data-test="add-group"]').trigger('click')
    expect(w.findAll('[data-test="group"]')).toHaveLength(1)
    expect(w.findAll('[data-test="choice"]')).toHaveLength(1)
    expect(w.find('[data-test="max"]').text()).toBe('1')
    expect(w.find('[data-test="choice-remove"]').attributes('disabled')).toBeDefined()
  })

  it('edits title, kind, max and choices through v-model and removes', async () => {
    const w = mountWith(groupsFromApi([{ title: 'Μέγεθος', isRequired: true, maxChoices: 1, choices: [{ name: 'Μικρό', price: 0 }, { name: 'Μεγάλο', price: 1.5 }] }]))
    expect(w.find('[data-test="group-title"]').element.value).toBe('Μέγεθος')
    expect(w.text()).toContain('πρέπει να επιλέξει')
    expect(w.findAll('[data-test="choice-price"]')[1].element.value).toBe('1,50')
    await w.findAll('.bo-segmented__btn')[1].trigger('click')
    expect(w.props('modelValue')[0].isRequired).toBe(false)
    expect(w.text()).toContain('έως')
    await w.find('[data-test="step-up"]').trigger('click')
    expect(w.props('modelValue')[0].maxChoices).toBe(2)
    await w.find('[data-test="group-title"]').setValue('Μέγεθος μερίδας')
    expect(w.props('modelValue')[0].title).toBe('Μέγεθος μερίδας')
    await w.find('[data-test="add-choice"]').trigger('click')
    expect(w.findAll('[data-test="choice"]')).toHaveLength(3)
    await w.findAll('[data-test="choice-name"]')[2].setValue('Τεράστιο')
    expect(w.props('modelValue')[0].choices[2].name).toBe('Τεράστιο')
    await w.findAll('[data-test="choice-remove"]')[0].trigger('click')
    expect(w.props('modelValue')[0].choices.map((c) => c.name)).toEqual(['Μεγάλο', 'Τεράστιο'])
    await w.find('[data-test="group-remove"]').trigger('click')
    expect(w.props('modelValue')).toEqual([])
  })

  it('caps the stepper at 1 and 10', async () => {
    const w = mountWith(groupsFromApi([{ title: 'Σως', isRequired: false, maxChoices: 10, choices: [{ name: 'A', price: 0 }] }]))
    expect(w.find('[data-test="step-up"]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="step-down"]').attributes('disabled')).toBeUndefined()
    for (let i = 0; i < 12; i++) await w.find('[data-test="step-down"]').trigger('click')
    expect(w.props('modelValue')[0].maxChoices).toBe(1)
    expect(w.find('[data-test="step-down"]').attributes('disabled')).toBeDefined()
  })
})
