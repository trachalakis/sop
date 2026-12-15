import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import RolesMatrix from './RolesMatrix.vue'
import { BoSwitch } from '../../components/index.js'

const roles = [
  { id: 2, name: 'waiter', label: 'Σερβιτόρος', minimumManHours: null, peopleCount: 1, reserved: true },
  { id: 1, name: 'manager', label: 'Διαχειριστής', minimumManHours: null, peopleCount: 2, reserved: true },
  { id: 3, name: 'supervisor', label: 'Υπεύθυνος', minimumManHours: null, peopleCount: 0, reserved: false },
  { id: 4, name: 'warm_cuisine', label: 'Ζεστή κουζίνα', minimumManHours: 20, peopleCount: 12, reserved: false },
  { id: 5, name: 'bar', label: 'Μπαρ', minimumManHours: null, peopleCount: 0, reserved: false },
]

const perm = (over = {}) => ({ id: 1, path: '/orders-app/*', group: 'Εφαρμογές', label: 'Παραγγελίες', description: 'Τραπέζια, παραγγελίες', roleNames: ['supervisor', 'waiter'], ...over })

// In the order the server sends them: catalog order, so the groups arrive in the order they are shown.
const permissions = [
  perm({ id: 13, path: '/orders-app/*', group: 'Εφαρμογές', label: 'Παραγγελίες', roleNames: ['supervisor', 'waiter'] }),
  perm({ id: 14, path: '/reservations-app/*', group: 'Εφαρμογές', label: 'Κρατήσεις', description: '', roleNames: ['supervisor'] }),
  perm({ id: 12, path: '/admin/graph-ql', group: 'Διαχείριση', label: 'GraphQL API', description: 'Η εφαρμογή κινητού', roleNames: ['supervisor'] }),
  perm({ id: 11, path: '/something/new', group: 'Άλλα', label: '/something/new', description: '', roleNames: [] }),
]

function mountMatrix(over = {}) {
  return mount(RolesMatrix, { props: { permissions, roles, busy: false, ...over } })
}

const cell = (w, permissionId, roleName) => w.find(`[data-test="cell-${permissionId}-${roleName}"]`)

describe('RolesMatrix', () => {
  it('shows the groups in the order the server sent them', () => {
    const w = mountMatrix()
    expect(w.findAll('[data-test="group"]').map((g) => g.text())).toEqual(['Εφαρμογές', 'Διαχείριση', 'Άλλα'])
    const reversed = mountMatrix({ permissions: [...permissions].reverse() })
    expect(reversed.findAll('[data-test="group"]').map((g) => g.text())).toEqual(['Άλλα', 'Διαχείριση', 'Εφαρμογές'])
  })

  it('keeps the rows of a group in the order they arrived', () => {
    const w = mountMatrix()
    expect(w.findAll('[data-test^="row-"]').map((r) => r.find('[data-test="label"]').text())).toEqual(['Παραγγελίες', 'Κρατήσεις', 'GraphQL API', '/something/new'])
  })

  it('shows a row\'s label and description', () => {
    const w = mountMatrix()
    const row = w.find('[data-test="row-12"]')
    expect(row.find('[data-test="label"]').text()).toBe('GraphQL API')
    expect(row.find('[data-test="description"]').text()).toBe('Η εφαρμογή κινητού')
  })

  it('puts a row with no group under the fallback heading where it arrives, labelled by the path when it has no label', () => {
    const w = mountMatrix({ permissions: [perm({ id: 22, group: 'Εφαρμογές' }), perm({ id: 21, path: '/brand/new/feature', group: '', label: '', description: '', roleNames: [] })] })
    expect(w.findAll('[data-test="group"]').map((g) => g.text())).toEqual(['Εφαρμογές', 'Άλλα'])
    expect(w.find('[data-test="row-21"] [data-test="label"]').text()).toBe('/brand/new/feature')
  })

  it('heads one column per role with manager first and the rest in the order given', () => {
    const w = mountMatrix()
    expect(w.findAll('[data-test^="head-"] [data-test="role-label"]').map((h) => h.text())).toEqual(['Διαχειριστής', 'Σερβιτόρος', 'Υπεύθυνος', 'Ζεστή κουζίνα', 'Μπαρ'])
    expect(w.findAll('[data-test="row-13"] [data-test^="cell-"]')).toHaveLength(5)
  })

  it('counts the people of each role in the header through plural(), and mutes a role with nobody', () => {
    const w = mountMatrix()
    const head = (name) => w.find(`[data-test="head-${name}"]`)
    expect(head('manager').find('[data-test="count"]').text()).toBe('2 άτομα')
    expect(head('waiter').find('[data-test="count"]').text()).toBe('1 άτομο')
    expect(head('warm_cuisine').find('[data-test="count"]').text()).toBe('12 άτομα')
    expect(head('supervisor').find('[data-test="count"]').text()).toBe('0 άτομα')
    expect(head('supervisor').classes()).toContain('is-zero')
    expect(head('waiter').classes()).not.toContain('is-zero')
  })

  it('says so under a role that has people and that no permission grants, and nowhere else', () => {
    const w = mountMatrix()
    expect(w.find('[data-test="head-warm_cuisine"] [data-test="no-grants"]').text()).toBe('Καμία άδεια')
    // waiter is granted a row, manager is granted everything, and bar has nobody (nothing to explain)
    expect(w.find('[data-test="head-waiter"] [data-test="no-grants"]').exists()).toBe(false)
    expect(w.find('[data-test="head-supervisor"] [data-test="no-grants"]').exists()).toBe(false)
    expect(w.find('[data-test="head-bar"] [data-test="no-grants"]').exists()).toBe(false)
    expect(w.find('[data-test="head-manager"] [data-test="no-grants"]').exists()).toBe(false)
    expect(w.findAll('[data-test="no-grants"]')).toHaveLength(1)
  })

  it('labels every cell "<permission> — <role>" and renders each as a switch', () => {
    const w = mountMatrix()
    const c = cell(w, 13, 'waiter')
    expect(c.attributes('role')).toBe('switch')
    expect(c.attributes('aria-label')).toBe('Παραγγελίες — Σερβιτόρος')
    expect(cell(w, 12, 'warm_cuisine').attributes('aria-label')).toBe('GraphQL API — Ζεστή κουζίνα')
    expect(cell(w, 11, 'manager').attributes('aria-label')).toBe('/something/new — Διαχειριστής')
    for (const el of w.findAll('[data-test^="cell-"]')) expect(el.attributes('aria-label')).toMatch(/ — /)
  })

  it('does not print the cell label as text beside the switch', () => {
    const w = mountMatrix()
    expect(cell(w, 13, 'waiter').text()).toBe('')
  })

  it('shows a cell on exactly when the row names that role', () => {
    const w = mountMatrix()
    expect(cell(w, 13, 'waiter').attributes('aria-checked')).toBe('true')
    expect(cell(w, 13, 'supervisor').attributes('aria-checked')).toBe('true')
    expect(cell(w, 13, 'warm_cuisine').attributes('aria-checked')).toBe('false')
    expect(cell(w, 12, 'waiter').attributes('aria-checked')).toBe('false')
    expect(cell(w, 11, 'supervisor').attributes('aria-checked')).toBe('false')
  })

  it('shows the manager column checked and disabled in every row, whatever the row holds', () => {
    const w = mountMatrix()
    for (const id of [11, 12, 13, 14]) {
      const c = cell(w, id, 'manager')
      expect(c.attributes('aria-checked')).toBe('true')
      expect(c.attributes('disabled')).toBeDefined()
    }
  })

  it('emits nothing for the manager column, even when a switch reports a change', async () => {
    const w = mountMatrix()
    await cell(w, 12, 'manager').trigger('click')
    const sw = w.findAllComponents(BoSwitch).find((c) => c.attributes('data-test') === 'cell-12-manager')
    sw.vm.$emit('update:modelValue', false)
    await w.vm.$nextTick()
    expect(w.emitted('toggle')).toBeUndefined()
  })

  it('emits one toggle with the whole payload when a cell that is off is clicked', async () => {
    const w = mountMatrix()
    await cell(w, 12, 'waiter').trigger('click')
    expect(w.emitted('toggle')).toEqual([[{ permissionId: 12, roleName: 'waiter', on: true }]])
  })

  it('emits on: false when a cell that is on is clicked', async () => {
    const w = mountMatrix()
    await cell(w, 13, 'supervisor').trigger('click')
    expect(w.emitted('toggle')).toEqual([[{ permissionId: 13, roleName: 'supervisor', on: false }]])
  })

  it('still renders a row that names a role no longer in the roles list, and its other cells still work', async () => {
    const ghost = perm({ id: 31, label: 'Παλιά άδεια', roleNames: ['supervisor', 'deleted_role'] })
    const w = mountMatrix({ permissions: [ghost] })
    expect(w.find('[data-test="row-31"] [data-test="label"]').text()).toBe('Παλιά άδεια')
    expect(w.findAll('[data-test="row-31"] [data-test^="cell-"]')).toHaveLength(5) // the ghost gets no column of its own
    expect(w.find('[data-test="row-31"] [data-test="ghost"]').text()).toBe('Ρόλος που δεν υπάρχει πια: deleted_role')
    expect(cell(w, 31, 'supervisor').attributes('aria-checked')).toBe('true')
    await cell(w, 31, 'waiter').trigger('click')
    expect(w.emitted('toggle')).toEqual([[{ permissionId: 31, roleName: 'waiter', on: true }]])
  })

  it('lists the names a row holds that no role answers to, through plural(), as text, and never manager or a known role', () => {
    const w = mountMatrix({ permissions: [
      perm({ id: 51, roleNames: ['supervisor', 'old_a', 'old_b', 'manager'] }),
      perm({ id: 52, roleNames: ['supervisor', '<b>x</b>'] }),
      perm({ id: 53, roleNames: ['supervisor', 'waiter'] }),
    ] })
    expect(w.find('[data-test="row-51"] [data-test="ghost"]').text()).toBe('Ρόλοι που δεν υπάρχουν πια: old_a, old_b')
    expect(w.find('[data-test="row-52"] [data-test="ghost"]').text()).toBe('Ρόλος που δεν υπάρχει πια: <b>x</b>')
    expect(w.find('b').exists()).toBe(false)
    expect(w.find('[data-test="row-53"] [data-test="ghost"]').exists()).toBe(false)
    expect(w.find('[data-test="row-51"] [data-test="ghost"]').element.querySelector('button, input')).toBeNull() // no control: removal is out of scope
  })

  it('never lists manager as a ghost, even when the roles list has no manager', () => {
    const w = mountMatrix({ roles: roles.filter((r) => r.name !== 'manager'), permissions: [perm({ id: 61, roleNames: ['supervisor', 'manager'] })] })
    expect(w.find('[data-test="row-61"] [data-test="ghost"]').exists()).toBe(false)
  })

  it('gives the owner no column and never lists it as a ghost: the role is hard-wired and not staff', () => {
    const owner = { id: 9, name: 'owner', label: 'Ιδιοκτήτης', minimumManHours: null, peopleCount: 1, reserved: true }
    const w = mountMatrix({ roles: [owner, ...roles], permissions: [perm({ id: 71, roleNames: ['supervisor', 'owner'] })] })
    expect(w.find('[data-test="head-owner"]').exists()).toBe(false)
    expect(w.find('[data-test="cell-71-owner"]').exists()).toBe(false)
    expect(w.findAll('[data-test="row-71"] [data-test^="cell-"]')).toHaveLength(5)
    expect(w.find('[data-test="row-71"] [data-test="ghost"]').exists()).toBe(false)
  })

  it('scrolls horizontally inside its own card', () => {
    const w = mountMatrix()
    expect(w.find('.bo-card.bo-table__scroll .bo-matrix').exists()).toBe(true)
  })

  it('carries no inline style, anywhere', () => {
    const w = mountMatrix()
    expect(w.html()).not.toMatch(/\sstyle=/)
  })

  it('renders a hostile label as text, never as markup', () => {
    const w = mountMatrix({ permissions: [perm({ id: 41, label: '<img src=x onerror=alert(1)>', description: '<b>bold</b>' })], roles: [{ ...roles[0], label: '<i>role</i>' }] })
    expect(w.find('img').exists()).toBe(false)
    expect(w.find('b').exists()).toBe(false)
    expect(w.find('i').exists()).toBe(false)
    expect(w.find('[data-test="label"]').text()).toBe('<img src=x onerror=alert(1)>')
  })

  describe('between the click and the answer', () => {
    it('keeps a pending cell where the server last left it and says it is waiting, without disabling it', () => {
      const w = mountMatrix({ pending: ['12:waiter'] })
      const c = cell(w, 12, 'waiter')
      expect(c.attributes('aria-checked')).toBe('false') // never claims a change the server has not made
      expect(c.attributes('aria-busy')).toBe('true')
      expect(c.attributes('aria-disabled')).toBe('true') // the press is ignored, and a screen reader is told so
      expect(c.classes()).toContain('is-pending')
      expect(c.attributes('disabled')).toBeUndefined() // keyboard focus must survive, and it must not look like the locked column
    })

    it('marks only the cells the page lists, and nothing else as waiting', () => {
      const w = mountMatrix({ pending: ['12:waiter', '13:warm_cuisine', '13:supervisor'] })
      expect(w.findAll('.is-pending').map((c) => c.attributes('data-test')).sort()).toEqual(['cell-12-waiter', 'cell-13-supervisor', 'cell-13-warm_cuisine'])
      expect(w.findAll('[aria-disabled="true"]')).toHaveLength(3)
      expect(cell(w, 14, 'supervisor').attributes('aria-disabled')).toBeUndefined()
    })

    it('ignores a click on a pending cell, and takes the next one once the page has released it', async () => {
      const w = mountMatrix({ pending: ['12:waiter'] })
      await cell(w, 12, 'waiter').trigger('click')
      expect(w.emitted('toggle')).toBeUndefined()
      await w.setProps({ pending: [] }) // answered or refused: the page drops the key
      const c = cell(w, 12, 'waiter')
      expect(c.classes()).not.toContain('is-pending')
      expect(c.attributes('aria-busy')).toBeUndefined()
      expect(c.attributes('aria-disabled')).toBeUndefined()
      await c.trigger('click')
      expect(w.emitted('toggle')).toEqual([[{ permissionId: 12, roleName: 'waiter', on: true }]])
    })

    it('moves a cell when the row it belongs to is replaced, independently of the others still waiting', async () => {
      const w = mountMatrix({ pending: ['12:waiter', '13:warm_cuisine'] })
      await w.setProps({ pending: ['13:warm_cuisine'], permissions: permissions.map((p) => (p.id === 12 ? { ...p, roleNames: ['supervisor', 'waiter'] } : p)) })
      expect(cell(w, 12, 'waiter').attributes('aria-checked')).toBe('true')
      expect(cell(w, 12, 'waiter').classes()).not.toContain('is-pending')
      expect(cell(w, 13, 'warm_cuisine').classes()).toContain('is-pending')
      expect(cell(w, 13, 'warm_cuisine').attributes('aria-checked')).toBe('false')
    })

    it('does not mark the locked manager cell as pending even if a key for it is listed', () => {
      const w = mountMatrix({ pending: ['12:manager'] })
      expect(cell(w, 12, 'manager').classes()).not.toContain('is-pending')
      expect(cell(w, 12, 'manager').attributes('aria-disabled')).toBeUndefined()
    })

    it('says the whole matrix is busy to assistive technology while any write is in flight', async () => {
      const w = mountMatrix({ busy: true })
      expect(w.find('[role="table"]').attributes('aria-busy')).toBe('true')
      await w.setProps({ busy: false })
      expect(w.find('[role="table"]').attributes('aria-busy')).toBe('false')
    })
  })
})
