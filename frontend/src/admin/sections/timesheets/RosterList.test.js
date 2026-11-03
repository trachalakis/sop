import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import RosterList from './RosterList.vue'
import { ROSTER } from './fixtures.js'

const mountList = (over = {}) => mount(RosterList, { props: { roster: ROSTER, selectedId: 7, monthShort: 'Νοε', ...over } })
const tabs = (w) => w.findAll('[data-test="person"]')

describe('RosterList', () => {
  it('lists everyone with their role, hours and pay, and marks the selected one', () => {
    const w = mountList()
    expect(tabs(w)).toHaveLength(3)
    const maria = tabs(w)[1]
    expect(maria.text()).toContain('Μαρία Παπαδάκη')
    expect(maria.text()).toContain('Σερβιτόρος · 29ω 10λ')
    expect(maria.text()).toContain('€189,58')
    expect(maria.attributes('aria-selected')).toBe('true')
    expect(tabs(w)[0].attributes('aria-selected')).toBe('false')
    expect(maria.find('[data-test="initials"]').text()).toBe('ΜΠ')
  })

  it('says how many entries want a look, only for someone who has some', () => {
    const w = mountList()
    expect(tabs(w)[1].find('[data-test="flag"]').text()).toBe('2 προς έλεγχο')
    expect(tabs(w)[0].find('[data-test="flag"]').exists()).toBe(false)
  })

  it('emits the person picked', async () => {
    const w = mountList()
    await tabs(w)[2].trigger('click')
    expect(w.emitted('pick')).toEqual([[9]])
  })

  it('totals everyone for the month named', () => {
    const w = mountList({ monthShort: 'Οκτ' })
    const foot = w.find('[data-test="everyone"]')
    expect(foot.text()).toContain('Όλοι, Οκτ')
    expect(foot.text()).toContain('€670,75')
    expect(foot.text()).toContain('86ω 50λ · 3 άτομα')
  })

  it('has nothing to say, rather than a total of nothing, for an empty month', () => {
    const w = mountList({ roster: [], selectedId: null })
    expect(tabs(w)).toHaveLength(0)
    expect(w.find('[data-test="roster-empty"]').exists()).toBe(true)
  })
})
