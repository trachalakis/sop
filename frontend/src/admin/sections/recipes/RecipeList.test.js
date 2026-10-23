import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount } from '@vue/test-utils'
import RecipeList from './RecipeList.vue'

const dish = (over = {}) => ({
  id: 1, name: 'Μπιφτέκι', kind: 'dish', yield: 1, yieldUnit: 'portion', perUnitCost: 2.84, batchCost: 2.84,
  ingredientCount: 3, menuItemCount: 2, usedInCount: 0, hasProblems: false, ...over,
})
const prep = (over = {}) => dish({
  id: 2, name: 'Τζατζίκι', kind: 'prep', yield: 2000, yieldUnit: 'g', perUnitCost: 0.0042, batchCost: 8.4,
  ingredientCount: 6, menuItemCount: 0, usedInCount: 3, ...over,
})

function mountList(props = {}) {
  return mount(RecipeList, {
    props: { recipes: [dish(), prep()], selectedId: 1, filter: 'all', q: '', unlinkedCount: 0, ...props },
    attachTo: document.body,
  })
}
const hook = (w, name) => w.find(`[data-test="${name}"]`)

describe('RecipeList', () => {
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

  it('shows a dish row with its name, cost per portion, kind, yield and menu-item count', () => {
    const w = mountList()
    const row = hook(w, 'recipe-1')
    expect(row.find('[data-test="name"]').text()).toBe('Μπιφτέκι')
    expect(row.find('[data-test="cost"]').text()).toBe('€2,84 / μερίδα')
    expect(row.find('[data-test="meta"]').text()).toBe('Πιάτο · 1 μερίδα')
    expect(row.find('[data-test="sub"]').text()).toBe('2 προϊόντα μενού')
    expect(row.find('[data-test="sub"]').classes()).not.toContain('is-warn')
  })

  it('shows a preparation row with its cost per 100 g, batch yield and use count', () => {
    const w = mountList()
    const row = hook(w, 'recipe-2')
    expect(row.find('[data-test="cost"]').text()).toBe('€0,42 / 100 g')
    expect(row.find('[data-test="meta"]').text()).toBe('Παρασκευή · 2000 g ανά παρτίδα')
    expect(row.find('[data-test="sub"]').text()).toBe('Σε 3 συνταγές')
  })

  it('paints the sub-line red for a dish on no menu and for an unused preparation', () => {
    const w = mountList({ recipes: [dish({ menuItemCount: 0 }), prep({ usedInCount: 0 })] })
    expect(hook(w, 'recipe-1').find('[data-test="sub"]').text()).toBe('Δεν είναι σε μενού')
    expect(hook(w, 'recipe-1').find('[data-test="sub"]').classes()).toContain('is-warn')
    expect(hook(w, 'recipe-2').find('[data-test="sub"]').text()).toBe('Δεν χρησιμοποιείται')
    expect(hook(w, 'recipe-2').find('[data-test="sub"]').classes()).toContain('is-warn')
  })

  it('names a recipe that has no name yet', () => {
    const w = mountList({ recipes: [dish({ name: '' })] })
    expect(hook(w, 'recipe-1').find('[data-test="name"]').text()).toBe('Χωρίς όνομα')
  })

  it('marks the selected row and emits select on a click', async () => {
    const w = mountList()
    expect(hook(w, 'recipe-1').classes()).toContain('is-selected')
    expect(hook(w, 'recipe-2').classes()).not.toContain('is-selected')
    await hook(w, 'recipe-2').trigger('click')
    expect(w.emitted('select')).toEqual([[2]])
  })

  it('renders the three filters, pressing the active one, and emits filter on a click', async () => {
    const w = mountList({ filter: 'dish' })
    expect(hook(w, 'filter-all').text()).toBe('Όλες')
    expect(hook(w, 'filter-dish').text()).toBe('Πιάτα')
    expect(hook(w, 'filter-prep').text()).toBe('Παρασκευές')
    expect(hook(w, 'filter-dish').attributes('aria-pressed')).toBe('true')
    expect(hook(w, 'filter-all').attributes('aria-pressed')).toBe('false')
    await hook(w, 'filter-prep').trigger('click')
    expect(w.emitted('filter')).toEqual([['prep']])
  })

  it('shows the query and emits search as it is typed', async () => {
    const w = mountList({ q: 'τζα' })
    expect(hook(w, 'list-search').element.value).toBe('τζα')
    await hook(w, 'list-search').setValue('μπιφ')
    expect(w.emitted('search')).toEqual([['μπιφ']])
  })

  it('notes the menu items without a recipe only when there are some', () => {
    const many = mountList({ unlinkedCount: 3 })
    expect(hook(many, 'unlinked-note').text()).toBe('3 προϊόντα μενού δεν έχουν συνταγή — το κόστος τους είναι άγνωστο στις αναφορές.')
    many.unmount()
    const one = mountList({ unlinkedCount: 1 })
    expect(hook(one, 'unlinked-note').text()).toBe('1 προϊόν μενού δεν έχει συνταγή — το κόστος του είναι άγνωστο στις αναφορές.')
    one.unmount()
    const none = mountList({ unlinkedCount: 0 })
    expect(hook(none, 'unlinked-note').exists()).toBe(false)
    expect(hook(none, 'all-linked').text()).toBe('Κάθε προϊόν μενού έχει συνταγή.')
  })

  it('shows the empty state when nothing matches', () => {
    const w = mountList({ recipes: [] })
    expect(hook(w, 'list-empty').text()).toBe('Καμία συνταγή δεν ταιριάζει.')
    expect(hook(w, 'recipe-1').exists()).toBe(false)
  })

  it('says nothing about what exists while it is loading and has nothing to say it about', () => {
    // Both strings are claims: "no recipe matches" and "every menu item has a recipe". With nothing loaded
    // they would be false, so they wait — while the search box and the filters stay usable.
    const w = mountList({ recipes: [], unlinkedCount: 0, loading: true })
    expect(hook(w, 'list-empty').exists()).toBe(false)
    expect(hook(w, 'all-linked').exists()).toBe(false)
    expect(hook(w, 'unlinked-note').exists()).toBe(false)
    expect(hook(w, 'list-search').exists()).toBe(true)
    expect(hook(w, 'filter-dish').exists()).toBe(true)
  })

  it('withholds the footer while loading even when it has rows, and shows both again once loaded', () => {
    const loading = mountList({ loading: true, unlinkedCount: 2 })
    expect(hook(loading, 'unlinked-note').exists()).toBe(false)
    expect(hook(loading, 'all-linked').exists()).toBe(false)
    // The rows themselves are never withheld.
    expect(hook(loading, 'recipe-1').exists()).toBe(true)

    expect(hook(mountList({ unlinkedCount: 2 }), 'unlinked-note').exists()).toBe(true)
    expect(hook(mountList({ unlinkedCount: 0 }), 'all-linked').exists()).toBe(true)

    // A search that matches nothing still says so: the rows are absent because of the query, not a load.
    const searched = mountList({ recipes: [], q: 'ζζζ', loading: false })
    expect(hook(searched, 'list-empty').exists()).toBe(true)
  })
})
