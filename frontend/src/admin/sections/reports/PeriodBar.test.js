import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import PeriodBar from './PeriodBar.vue'

// Four menus with distinct ids and names, and a menuId that is none of the first or last, so "the pressed chip" is
// one specific chip and not whichever happens to be first.
const menus = [
  { id: 4, name: 'À la carte' },
  { id: 9, name: 'Take-away' },
  { id: 12, name: 'Delivery' },
]

const mountBar = (over = {}) =>
  mount(PeriodBar, {
    props: {
      view: 'overview', period: 'week', from: null, to: null, menus, menuId: 9, periodText: 'Εβδομάδα 12-18 Αυγ',
      ...over,
    },
  })

const tablist = (w, label) => w.findAll('[role="tablist"]').find((l) => l.attributes('aria-label') === label)
const tabs = (w, label) => tablist(w, label).findAll('[role="tab"]')
const selected = (w, label) => tabs(w, label).filter((b) => b.attributes('aria-selected') === 'true').map((b) => b.text())
const chips = (w) => w.findAll('[data-test="menu-chips"] button')
const pressed = (w) => chips(w).filter((b) => b.attributes('aria-pressed') === 'true').map((b) => b.text())

describe('PeriodBar', () => {
  it('heads the page and says which period the figures are of, with the text it is handed', () => {
    const w = mountBar({ periodText: 'Ό,τι μου δώσουν' })
    expect(w.find('h1').text()).toBe('Αναφορές')
    expect(w.find('[data-test="period-text"]').text()).toBe('Ό,τι μου δώσουν')
  })

  it('keeps the title, the period and the menu in the FIRST row, and every control the paper hides in the rows after it', () => {
    // The print stylesheet hides `.bo-reports-bar__row:not(:first-child)` and says nothing about which row is which. Swap
    // the template's first two rows and the paper loses the title, the period and the menu and prints the tabs and chips
    // instead, with every test that only looks at the selector string green. So the pin is on the template itself.
    const w = mountBar({ period: 'custom', from: '2026-02-16', to: '2026-02-17', menuText: 'Μενού: Take-away' })
    const rows = w.findAll('.bo-reports-bar__row')
    expect(rows).toHaveLength(3)
    const first = rows[0]
    expect(first.find('h1').text()).toBe('Αναφορές')
    expect(first.find('[data-test="period-text"]').exists()).toBe(true)
    expect(first.find('[data-test="print-menu"]').text()).toBe('Μενού: Take-away')
    // Nothing that is a choice is in the row that prints: the chips, the period tabs, the custom button and the range.
    for (const control of ['[data-test="menu-chips"]', '[data-test="custom"]', '[data-test="apply"]', '[role="tablist"][aria-label="Περίοδος"]']) {
      expect(first.find(control).exists(), `${control} in the printed row`).toBe(false)
    }
    // And each of them is in a row after it, so that the stylesheet really does hide it.
    expect(rows[1].find('[data-test="menu-chips"]').exists()).toBe(true)
    expect(rows[1].find('[data-test="custom"]').exists()).toBe(true)
    expect(rows[1].find('[role="tablist"][aria-label="Περίοδος"]').exists()).toBe(true)
    expect(rows[2].attributes('data-test')).toBe('range')
    expect(rows[2].find('[data-test="apply"]').exists()).toBe(true)
    // The two controls of the first row are hidden by a rule of their own, so the stylesheet can name them.
    expect(first.find('.bo-reports-bar__views').exists()).toBe(true)
    expect(first.find('.bo-header__actions').exists()).toBe(true)
  })

  it('renders periodText as given and not as a function of the period prop', () => {
    // The state says month; the figures on screen are still today's. The text describes the figures.
    const w = mountBar({ period: 'month', periodText: 'Σήμερα, 15 Αυγ' })
    expect(w.find('[data-test="period-text"]').text()).toBe('Σήμερα, 15 Αυγ')
    expect(w.text()).not.toContain('Αυτόν τον μήνα · ')
  })

  describe('view tabs', () => {
    it('is a tablist of two tabs with exactly the current one selected', () => {
      const w = mountBar({ view: 'waiters' })
      expect(tabs(w, 'Προβολή').map((b) => b.text())).toEqual(['Επισκόπηση', 'Ανά σερβιτόρο'])
      expect(selected(w, 'Προβολή')).toEqual(['Ανά σερβιτόρο'])
      expect(selected(mountBar({ view: 'overview' }), 'Προβολή')).toEqual(['Επισκόπηση'])
    })

    it('emits update:view once with the id of the tab pressed', async () => {
      const w = mountBar({ view: 'overview' })
      await tabs(w, 'Προβολή')[1].trigger('click')
      expect(w.emitted('update:view')).toEqual([['waiters']])
      expect(w.emitted('update:period')).toBeUndefined()
    })
  })

  describe('period tabs', () => {
    it('is a tablist of the four fixed periods with exactly the current one selected', () => {
      const w = mountBar({ period: 'yesterday' })
      expect(tabs(w, 'Περίοδος').map((b) => b.text())).toEqual(['Σήμερα', 'Χθες', 'Αυτή την εβδομάδα', 'Αυτόν τον μήνα'])
      expect(selected(w, 'Περίοδος')).toEqual(['Χθες'])
      expect(selected(mountBar({ period: 'month' }), 'Περίοδος')).toEqual(['Αυτόν τον μήνα'])
    })

    it('follows the state prop, so the tab pressed is the tab selected as soon as the parent says so', async () => {
      const w = mountBar({ period: 'week' })
      await w.setProps({ period: 'today' })
      expect(selected(w, 'Περίοδος')).toEqual(['Σήμερα'])
    })

    it.each([['today', 0], ['yesterday', 1], ['week', 2], ['month', 3]])('emits update:period once with %s', async (id, i) => {
      const w = mountBar({ period: 'custom' })
      await tabs(w, 'Περίοδος')[i].trigger('click')
      expect(w.emitted('update:period')).toEqual([[id]])
    })

    it('has a custom-dates button, outside the tablist, pressed only while the period is custom', async () => {
      const w = mountBar({ period: 'week' })
      const button = w.find('[data-test="custom"]')
      expect(button.text()).toBe('Ημερομηνίες')
      expect(tablist(w, 'Περίοδος').find('[data-test="custom"]').exists()).toBe(false)
      expect(button.attributes('aria-pressed')).toBe('false')
      await button.trigger('click')
      expect(w.emitted('update:period')).toEqual([['custom']])
      await w.setProps({ period: 'custom' })
      expect(w.find('[data-test="custom"]').attributes('aria-pressed')).toBe('true')
      // While custom, no fixed tab is selected: that is the truth, not a gap.
      expect(selected(w, 'Περίοδος')).toEqual([])
    })
  })

  describe('custom range', () => {
    const inputs = (w) => ({ from: w.find('input[data-test="from"]'), to: w.find('input[data-test="to"]') })

    it('shows no date input for a fixed period', () => {
      expect(mountBar({ period: 'month' }).findAll('input[type="date"]')).toHaveLength(0)
    })

    it('shows two labelled date inputs for a custom one, filled from the props', () => {
      const w = mountBar({ period: 'custom', from: '2024-08-01', to: '2024-08-15' })
      const { from, to } = inputs(w)
      expect(w.findAll('input[type="date"]')).toHaveLength(2)
      expect(from.element.value).toBe('2024-08-01')
      expect(to.element.value).toBe('2024-08-15')
      expect(w.find(`label[for="${from.attributes('id')}"]`).text()).toBe('Από')
      expect(w.find(`label[for="${to.attributes('id')}"]`).text()).toBe('Έως')
      expect(from.attributes('id')).not.toBe(to.attributes('id'))
    })

    it('asks nothing while the dates are being typed, then emits update:range once, with both, on Apply', async () => {
      const w = mountBar({ period: 'custom', from: '2024-08-01', to: '2024-08-15' })
      const { from, to } = inputs(w)
      await from.setValue('2024-08-03')
      await to.setValue('2024-08-09')
      expect(w.emitted('update:range')).toBeUndefined()
      await w.find('[data-test="apply"]').trigger('click')
      expect(w.emitted('update:range')).toHaveLength(1)
      expect(w.emitted('update:range')[0]).toEqual([{ from: '2024-08-03', to: '2024-08-09' }])
    })

    it('shows both date inputs the first time custom is pressed, when neither date is set yet', () => {
      // The ordinary first press: the period is custom and from/to are both still null. The row is there because of the
      // period, not because a date happens to be filled.
      const w = mountBar({ period: 'custom', from: null, to: null })
      expect(w.find('[data-test="range"]').exists()).toBe(true)
      expect(w.findAll('input[type="date"]')).toHaveLength(2)
      expect(inputs(w).from.element.value).toBe('')
      expect(inputs(w).to.element.value).toBe('')
      expect(w.find('[data-test="apply"]').attributes('disabled')).toBeDefined()
    })

    it('shows no range row for a fixed period even when dates are set', () => {
      expect(mountBar({ period: 'week', from: '2024-08-01', to: '2024-08-15' }).find('[data-test="range"]').exists()).toBe(false)
    })

    // A native click reaches a disabled button's handler in jsdom where @vue/test-utils' trigger() would skip it, so
    // this is the only way to assert that apply() itself refuses an incomplete or inverted range.
    const nativeClick = (w) => w.find('[data-test="apply"]').element.dispatchEvent(new MouseEvent('click', { bubbles: true }))

    it.each([
      ['to is empty', { from: '2024-08-01', to: null }],
      ['from is empty', { from: null, to: '2024-08-15' }],
      ['both are empty', { from: null, to: null }],
    ])('cannot apply a half-filled range (%s): the button is disabled and apply() emits nothing', async (_, dates) => {
      const w = mountBar({ period: 'custom', ...dates })
      expect(w.find('[data-test="apply"]').attributes('disabled')).toBeDefined()
      nativeClick(w)
      await w.vm.$nextTick()
      expect(w.emitted('update:range')).toBeUndefined()
    })

    it('enables Apply once the missing half is filled, and then emits both', async () => {
      const w = mountBar({ period: 'custom', from: null, to: '2024-08-15' })
      await inputs(w).from.setValue('2024-08-02')
      expect(w.find('[data-test="apply"]').attributes('disabled')).toBeUndefined()
      await w.find('[data-test="apply"]').trigger('click')
      expect(w.emitted('update:range')).toEqual([[{ from: '2024-08-02', to: '2024-08-15' }]])
    })

    it('refuses an inverted range on the screen: Apply is disabled and apply() emits nothing', async () => {
      const w = mountBar({ period: 'custom', from: '2024-08-15', to: '2024-08-01' })
      expect(w.find('[data-test="apply"]').attributes('disabled')).toBeDefined()
      nativeClick(w)
      await w.vm.$nextTick()
      expect(w.emitted('update:range')).toBeUndefined()
      // putting it in order enables it again
      await inputs(w).from.setValue('2024-07-30')
      expect(w.find('[data-test="apply"]').attributes('disabled')).toBeUndefined()
    })

    it('accepts a one-day range, from equal to to', async () => {
      const w = mountBar({ period: 'custom', from: '2024-08-05', to: '2024-08-05' })
      expect(w.find('[data-test="apply"]').attributes('disabled')).toBeUndefined()
      await w.find('[data-test="apply"]').trigger('click')
      expect(w.emitted('update:range')).toEqual([[{ from: '2024-08-05', to: '2024-08-05' }]])
    })

    it('takes the dates the URL holds, if they change under it', async () => {
      const w = mountBar({ period: 'custom', from: '2024-08-01', to: '2024-08-15' })
      await w.setProps({ from: '2024-07-01', to: '2024-07-31' })
      expect(inputs(w).from.element.value).toBe('2024-07-01')
      expect(inputs(w).to.element.value).toBe('2024-07-31')
    })
  })

  describe('the menu as text', () => {
    it('renders the menuText it is handed, once, and nothing when there is none', () => {
      expect(mountBar({ menuText: 'Μενού: À la carte' }).find('[data-test="print-menu"]').text()).toBe('Μενού: À la carte')
      expect(mountBar({ menuText: '' }).find('[data-test="print-menu"]').exists()).toBe(false)
    })
  })

  describe('menu chips', () => {
    it('renders "all menus" and one chip per menu, with exactly the chip of menuId pressed', () => {
      const w = mountBar({ menuId: 9 })
      expect(chips(w).map((b) => b.text())).toEqual(['Όλα τα μενού', 'À la carte', 'Take-away', 'Delivery'])
      expect(pressed(w)).toEqual(['Take-away'])
    })

    it('presses "all menus" when no menu is chosen', () => {
      expect(pressed(mountBar({ menuId: null }))).toEqual(['Όλα τα μενού'])
    })

    it('presses nothing it was not handed: an id that is no chip leaves no chip pressed', () => {
      expect(pressed(mountBar({ menuId: 777 }))).toEqual([])
    })

    it('emits update:menuId once with the id of the chip pressed, and null for "all menus"', async () => {
      const w = mountBar({ menuId: 9 })
      await chips(w)[3].trigger('click')
      expect(w.emitted('update:menuId')).toEqual([[12]])
      await chips(w)[0].trigger('click')
      expect(w.emitted('update:menuId')).toEqual([[12], [null]])
    })

    it('renders the menuId it is handed, not the chip last pressed (the server may sanitise it away)', async () => {
      const w = mountBar({ menuId: 9 })
      await chips(w)[1].trigger('click')
      // The parent has not changed the prop, or has been told "all menus" by the answer.
      expect(pressed(w)).toEqual(['Take-away'])
      await w.setProps({ menuId: null })
      expect(pressed(w)).toEqual(['Όλα τα μενού'])
    })

    it('is a labelled group', () => {
      expect(mountBar().find('[data-test="menu-chips"]').attributes('aria-label')).toBe('Μενού')
    })
  })

  describe('header buttons', () => {
    it('emits export once, and nothing else, from the export button', async () => {
      const w = mountBar()
      const button = w.find('[data-test="export"]')
      expect(button.element.tagName).toBe('BUTTON')
      expect(button.text()).toBe('Εξαγωγή CSV')
      await button.trigger('click')
      expect(w.emitted('export')).toHaveLength(1)
      expect(w.emitted('print')).toBeUndefined()
    })

    it('emits print once, and nothing else, from the print button', async () => {
      const w = mountBar()
      const button = w.find('[data-test="print"]')
      expect(button.element.tagName).toBe('BUTTON')
      expect(button.text()).toBe('Εκτύπωση')
      await button.trigger('click')
      expect(w.emitted('print')).toHaveLength(1)
      expect(w.emitted('export')).toBeUndefined()
    })

    it('follows no link: the bar holds no anchor', () => {
      expect(mountBar().findAll('a')).toHaveLength(0)
    })
  })
})
