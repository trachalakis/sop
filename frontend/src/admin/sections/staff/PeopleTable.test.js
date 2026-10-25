import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import PeopleTable from './PeopleTable.vue'

const roles = [
  { id: 1, name: 'webmaster', label: 'Ιδιοκτήτης', minimumManHours: 0, peopleCount: 1, reserved: true },
  { id: 2, name: 'waiter', label: 'Σερβιτόρος', minimumManHours: 0, peopleCount: 2, reserved: false },
  { id: 3, name: 'bar', label: 'Μπαρ', minimumManHours: 0, peopleCount: 1, reserved: false },
]

const person = (over = {}) => ({
  id: 10, name: 'Μαρία Κ', email: 'maria@example.com', phone: null, hourlyRate: 7.5, notes: null, isActive: true, roleIds: [2],
  pin: '4821', password: '$2y$10$abcdefghijklmnopqrstuv',
  lastActive: { at: null, onShift: false }, blockers: { scans: 0, shifts: 0, orders: 0, tokens: 0 }, ...over,
})

function mountTable(over = {}) {
  return mount(PeopleTable, { props: { people: [person()], roles, status: 'all', roleId: null, q: '', busy: false, ...over } })
}

describe('PeopleTable', () => {
  it('heads the seven columns in the spec order', () => {
    const w = mountTable()
    const heads = w.findAll('.bo-table__head > span').map((s) => s.text())
    expect(heads).toEqual(['Όνομα', 'Ρόλοι', 'PIN', '€/ώρα', 'Τελευταία βάρδια', 'Κατάσταση', ''])
  })

  it('shows the initials, name, email, role chips, masked PIN, rate and status of a person', () => {
    const w = mountTable({ people: [person({ roleIds: [2, 3], hourlyRate: 7.5 })] })
    const row = w.find('[data-test="row-10"]')
    expect(row.find('[data-test="avatar"]').text()).toBe('ΜΚ')
    expect(row.find('[data-test="name"]').text()).toBe('Μαρία Κ')
    expect(row.find('[data-test="sub"]').text()).toBe('maria@example.com')
    expect(row.findAll('[data-test="role"]').map((c) => c.text())).toEqual(['Σερβιτόρος', 'Μπαρ'])
    expect(row.find('[data-test="pin"]').text()).toBe('••••')
    expect(row.find('[data-test="rate"]').text()).toBe('7,50')
    expect(row.find('[data-test="status"]').text()).toBe('Ενεργός')
    expect(row.find('[data-test="last"]').text()).toBe('Ποτέ')
  })

  it('never shows a PIN, even one that leaked into the data', () => {
    const w = mountTable({ people: [person({ id: 1, pin: '4821' }), person({ id: 2, name: 'Νίκος', pin: '1907' })] })
    for (const pin of w.findAll('[data-test="pin"]')) expect(pin.text()).toBe('••••')
    expect(w.text()).not.toContain('4821')
    expect(w.text()).not.toContain('1907')
    expect(w.text()).not.toContain('$2y$')
  })

  it('tints the avatar by the roles held and the status dot by the state', () => {
    const w = mountTable({
      people: [
        person({ id: 1, roleIds: [1] }),
        person({ id: 2, roleIds: [2] }),
        person({ id: 3, roleIds: [3] }),
        person({ id: 4, roleIds: [2], lastActive: { at: '2026-10-24T10:00:00+03:00', onShift: true } }),
        person({ id: 5, roleIds: [2], isActive: false }),
      ],
    })
    expect(w.find('[data-test="row-1"] [data-test="avatar"]').classes()).toContain('bo-avatar--owner')
    expect(w.find('[data-test="row-2"] [data-test="avatar"]').classes()).toContain('bo-avatar--floor')
    expect(w.find('[data-test="row-3"] [data-test="avatar"]').classes()).toContain('bo-avatar--kitchen')
    expect(w.find('[data-test="row-4"] [data-test="status"]').text()).toBe('Στη βάρδια')
    expect(w.find('[data-test="row-4"] [data-test="status-dot"]').classes()).toContain('is-onShift')
    expect(w.find('[data-test="row-5"] [data-test="status"]').text()).toBe('Ανενεργός')
    expect(w.find('[data-test="row-5"] [data-test="status-dot"]').classes()).toContain('is-inactive')
  })

  it('reads an inactive person as inactive even when the time clock says on shift', () => {
    const w = mountTable({ people: [person({ id: 7, isActive: false, lastActive: { at: '2024-03-01T22:00:00+02:00', onShift: true } })] })
    const row = w.find('[data-test="row-7"]')
    expect(row.find('[data-test="status"]').text()).toBe('Ανενεργός')
    expect(row.find('[data-test="last"]').text()).not.toBe('Στη βάρδια')
    expect(row.find('[data-test="last"]').classes()).not.toContain('is-live')
    expect(row.text()).not.toContain('Στη βάρδια')
  })

  it('shows "on shift" in the last-shift column only for an active person on shift', () => {
    const w = mountTable({ people: [person({ id: 8, lastActive: { at: '2026-10-24T10:00:00+03:00', onShift: true } })] })
    expect(w.find('[data-test="row-8"] [data-test="last"]').text()).toBe('Στη βάρδια')
    expect(w.find('[data-test="row-8"] [data-test="last"]').classes()).toContain('is-live')
  })

  it('mutes an inactive row and leaves an active one alone', () => {
    const w = mountTable({ people: [person({ id: 1 }), person({ id: 2, isActive: false })] })
    expect(w.find('[data-test="row-1"]').classes()).not.toContain('is-faded')
    expect(w.find('[data-test="row-2"]').classes()).toContain('is-faded')
  })

  it('opens a person once when the row is clicked, and once when Επεξεργασία is clicked', async () => {
    const w = mountTable()
    await w.find('[data-test="row-10"]').trigger('click')
    expect(w.emitted('open')).toEqual([[10]])
    await w.find('[data-test="edit"]').trigger('click')
    expect(w.emitted('open')).toEqual([[10], [10]])
    expect(w.find('[data-test="edit"]').text()).toBe('Επεξεργασία')
  })

  it('marks the status chip that is on and emits the status asked for', async () => {
    const w = mountTable({ status: 'onShift' })
    expect(w.find('[data-test="filter-onShift"]').attributes('aria-pressed')).toBe('true')
    expect(w.find('[data-test="filter-all"]').attributes('aria-pressed')).toBe('false')
    await w.find('[data-test="filter-inactive"]').trigger('click')
    await w.find('[data-test="filter-all"]').trigger('click')
    expect(w.emitted('update:status')).toEqual([['inactive'], ['all']])
  })

  it('lists every role in the select, selects the current one, and emits a number or null', async () => {
    const w = mountTable({ roleId: 2 })
    const select = w.find('[data-test="role-filter"]')
    expect([...select.findAll('option')].map((o) => o.text())).toEqual(['Όλοι οι ρόλοι', 'Ιδιοκτήτης', 'Σερβιτόρος', 'Μπαρ'])
    expect(select.element.value).toBe('2')
    await select.setValue('3')
    await select.setValue('')
    expect(w.emitted('update:roleId')).toEqual([[3], [null]])
  })

  it('shows the search text and emits what is typed', async () => {
    const w = mountTable({ q: 'μαρ' })
    const input = w.find('[data-test="search"]')
    expect(input.element.value).toBe('μαρ')
    await input.setValue('νικ')
    expect(w.emitted('update:q')).toEqual([['νικ']])
  })

  it('renders the empty sentence and no rows when nobody matches', () => {
    const w = mountTable({ people: [] })
    expect(w.find('.bo-empty').text()).toBe('Κανένας δεν ταιριάζει με αυτό το φίλτρο')
    expect(w.findAll('[data-test^="row-"]')).toHaveLength(0)
  })

  it('says so, instead of leaving the cell empty, for a person with no roles', () => {
    const w = mountTable({ people: [person({ roleIds: [] })] })
    const cell = w.find('[data-test="row-10"] [data-test="roles"]')
    expect(cell.findAll('[data-test="role"]')).toHaveLength(0)
    expect(cell.find('[data-test="no-roles"]').text()).toBe('Χωρίς ρόλο δεν μπορεί να συνδεθεί πουθενά')
  })

  it('on a narrow screen keeps only name, roles and status: PIN, rate, last shift and the Edit cell carry the hide class', () => {
    const w = mountTable()
    const hidden = (sel) => w.find(sel).classes().includes('bo-col-hide-narrow')
    for (const n of [3, 4, 5, 7]) expect(hidden(`.bo-table__head > span:nth-child(${n})`), `head ${n}`).toBe(true)
    for (const n of [1, 2, 6]) expect(hidden(`.bo-table__head > span:nth-child(${n})`), `head ${n}`).toBe(false)
    const cells = w.find('[data-test="row-10"]').findAll(':scope > span')
    expect(cells).toHaveLength(7)
    expect(cells.map((c) => c.classes().includes('bo-col-hide-narrow'))).toEqual([false, false, true, true, true, false, true])
  })

  it('keeps a focusable control for the row when the Edit cell is hidden: the name is a button that opens the person once', async () => {
    const w = mountTable()
    const name = w.find('[data-test="row-10"] button[data-test="name"]')
    expect(name.exists()).toBe(true)
    await name.trigger('click')
    expect(w.emitted('open')).toEqual([[10]])
  })

  it('shows a dash where there is no rate, and hides the rate and last-shift cells on a narrow screen by class', () => {
    const w = mountTable({ people: [person({ hourlyRate: null })] })
    expect(w.find('[data-test="rate"]').text()).toBe('—')
    expect(w.find('[data-test="rate"]').classes()).toContain('bo-col-hide-narrow')
    expect(w.find('[data-test="last"]').classes()).toContain('bo-col-hide-narrow')
    expect(w.find('.bo-table__head > span:nth-child(4)').classes()).toContain('bo-col-hide-narrow')
    expect(w.find('.bo-table__head > span:nth-child(5)').classes()).toContain('bo-col-hide-narrow')
  })

  it('marks the table busy while a write is in flight', () => {
    expect(mountTable({ busy: true }).find('section').attributes('aria-busy')).toBe('true')
    expect(mountTable({ busy: false }).find('section').attributes('aria-busy')).toBe('false')
  })
})
