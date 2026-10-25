import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import RolesMatrix from './RolesMatrix.vue'
import { BoSwitch } from '../../components/index.js'

const roles = [
  { id: 2, name: 'waiter', label: 'Σερβιτόρος', minimumManHours: null, peopleCount: 1, reserved: true },
  { id: 1, name: 'webmaster', label: 'Ιδιοκτήτης', minimumManHours: null, peopleCount: 2, reserved: true },
  { id: 3, name: 'manager', label: 'Υπεύθυνος', minimumManHours: null, peopleCount: 0, reserved: false },
  { id: 4, name: 'warm_cuisine', label: 'Ζεστή κουζίνα', minimumManHours: 20, peopleCount: 12, reserved: false },
  { id: 5, name: 'bar', label: 'Μπαρ', minimumManHours: null, peopleCount: 0, reserved: false },
]

const perm = (over = {}) => ({ id: 1, path: '/orders-app/*', group: 'Εφαρμογές', label: 'Παραγγελίες', description: 'Τραπέζια, παραγγελίες', roleNames: ['manager', 'waiter'], ...over })

const permissions = [
  perm({ id: 11, path: '/something/new', group: 'Άλλα', label: '/something/new', description: '', roleNames: [] }),
  perm({ id: 12, path: '/admin/graph-ql', group: 'Διαχείριση', label: 'GraphQL API', description: 'Η εφαρμογή κινητού', roleNames: ['manager'] }),
  perm({ id: 13, path: '/orders-app/*', group: 'Εφαρμογές', label: 'Παραγγελίες', roleNames: ['manager', 'waiter'] }),
  perm({ id: 14, path: '/reservations-app/*', group: 'Εφαρμογές', label: 'Κρατήσεις', description: '', roleNames: ['manager'] }),
]

function mountMatrix(over = {}) {
  return mount(RolesMatrix, { props: { permissions, roles, busy: false, ...over } })
}

const cell = (w, permissionId, roleName) => w.find(`[data-test="cell-${permissionId}-${roleName}"]`)

describe('RolesMatrix', () => {
  it('groups the rows in the catalog order, whatever order the server sent them in', () => {
    const w = mountMatrix()
    expect(w.findAll('[data-test="group"]').map((g) => g.text())).toEqual(['Εφαρμογές', 'Διαχείριση', 'Άλλα'])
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

  it('puts a path the catalog does not know under Άλλα, labelled by the path, even when the data carries no group or label', () => {
    const w = mountMatrix({ permissions: [perm({ id: 21, path: '/brand/new/feature', group: '', label: '', description: '', roleNames: [] }), perm({ id: 22, group: 'Εφαρμογές' })] })
    expect(w.findAll('[data-test="group"]').map((g) => g.text())).toEqual(['Εφαρμογές', 'Άλλα'])
    expect(w.find('[data-test="row-21"] [data-test="label"]').text()).toBe('/brand/new/feature')
  })

  it('heads one column per role with webmaster first and the rest in the order given', () => {
    const w = mountMatrix()
    expect(w.findAll('[data-test^="head-"] [data-test="role-label"]').map((h) => h.text())).toEqual(['Ιδιοκτήτης', 'Σερβιτόρος', 'Υπεύθυνος', 'Ζεστή κουζίνα', 'Μπαρ'])
    expect(w.findAll('[data-test="row-13"] [data-test^="cell-"]')).toHaveLength(5)
  })

  it('counts the people of each role in the header through plural(), and mutes a role with nobody', () => {
    const w = mountMatrix()
    const head = (name) => w.find(`[data-test="head-${name}"]`)
    expect(head('webmaster').find('[data-test="count"]').text()).toBe('2 άτομα')
    expect(head('waiter').find('[data-test="count"]').text()).toBe('1 άτομο')
    expect(head('warm_cuisine').find('[data-test="count"]').text()).toBe('12 άτομα')
    expect(head('manager').find('[data-test="count"]').text()).toBe('0 άτομα')
    expect(head('manager').classes()).toContain('is-zero')
    expect(head('waiter').classes()).not.toContain('is-zero')
  })

  it('says so under a role that has people and that no permission grants, and nowhere else', () => {
    const w = mountMatrix()
    expect(w.find('[data-test="head-warm_cuisine"] [data-test="no-grants"]').text()).toBe('Καμία άδεια')
    // waiter is granted a row, webmaster is granted everything, and bar has nobody (nothing to explain)
    expect(w.find('[data-test="head-waiter"] [data-test="no-grants"]').exists()).toBe(false)
    expect(w.find('[data-test="head-manager"] [data-test="no-grants"]').exists()).toBe(false)
    expect(w.find('[data-test="head-bar"] [data-test="no-grants"]').exists()).toBe(false)
    expect(w.find('[data-test="head-webmaster"] [data-test="no-grants"]').exists()).toBe(false)
    expect(w.findAll('[data-test="no-grants"]')).toHaveLength(1)
  })

  it('labels every cell "<permission> — <role>" and renders each as a switch', () => {
    const w = mountMatrix()
    const c = cell(w, 13, 'waiter')
    expect(c.attributes('role')).toBe('switch')
    expect(c.attributes('aria-label')).toBe('Παραγγελίες — Σερβιτόρος')
    expect(cell(w, 12, 'warm_cuisine').attributes('aria-label')).toBe('GraphQL API — Ζεστή κουζίνα')
    expect(cell(w, 11, 'webmaster').attributes('aria-label')).toBe('/something/new — Ιδιοκτήτης')
    for (const el of w.findAll('[data-test^="cell-"]')) expect(el.attributes('aria-label')).toMatch(/ — /)
  })

  it('does not print the cell label as text beside the switch', () => {
    const w = mountMatrix()
    expect(cell(w, 13, 'waiter').text()).toBe('')
  })

  it('shows a cell on exactly when the row names that role', () => {
    const w = mountMatrix()
    expect(cell(w, 13, 'waiter').attributes('aria-checked')).toBe('true')
    expect(cell(w, 13, 'manager').attributes('aria-checked')).toBe('true')
    expect(cell(w, 13, 'warm_cuisine').attributes('aria-checked')).toBe('false')
    expect(cell(w, 12, 'waiter').attributes('aria-checked')).toBe('false')
    expect(cell(w, 11, 'manager').attributes('aria-checked')).toBe('false')
  })

  it('shows the webmaster column checked and disabled in every row, whatever the row holds', () => {
    const w = mountMatrix()
    for (const id of [11, 12, 13, 14]) {
      const c = cell(w, id, 'webmaster')
      expect(c.attributes('aria-checked')).toBe('true')
      expect(c.attributes('disabled')).toBeDefined()
    }
  })

  it('emits nothing for the webmaster column, even when a switch reports a change', async () => {
    const w = mountMatrix()
    await cell(w, 12, 'webmaster').trigger('click')
    const sw = w.findAllComponents(BoSwitch).find((c) => c.attributes('data-test') === 'cell-12-webmaster')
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
    await cell(w, 13, 'manager').trigger('click')
    expect(w.emitted('toggle')).toEqual([[{ permissionId: 13, roleName: 'manager', on: false }]])
  })

  it('still renders a row that names a role no longer in the roles list, and its other cells still work', async () => {
    const ghost = perm({ id: 31, label: 'Παλιά άδεια', roleNames: ['manager', 'deleted_role'] })
    const w = mountMatrix({ permissions: [ghost] })
    expect(w.find('[data-test="row-31"] [data-test="label"]').text()).toBe('Παλιά άδεια')
    expect(w.findAll('[data-test="row-31"] [data-test^="cell-"]')).toHaveLength(5) // the ghost gets no column of its own
    expect(w.html()).not.toContain('deleted_role')
    expect(cell(w, 31, 'manager').attributes('aria-checked')).toBe('true')
    await cell(w, 31, 'waiter').trigger('click')
    expect(w.emitted('toggle')).toEqual([[{ permissionId: 31, roleName: 'waiter', on: true }]])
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
    it('keeps the cell where the server last left it, marks it as waiting, and ignores a second click', async () => {
      const w = mountMatrix()
      await cell(w, 12, 'waiter').trigger('click')
      const c = cell(w, 12, 'waiter')
      expect(c.attributes('aria-checked')).toBe('false') // never claims a change the server has not made
      expect(c.attributes('aria-busy')).toBe('true')
      expect(c.classes()).toContain('is-pending')
      expect(c.attributes('disabled')).toBeUndefined() // keyboard focus must survive the click
      await c.trigger('click')
      expect(w.emitted('toggle')).toHaveLength(1)
    })

    it('moves only the cells that were clicked, and each one is released when the server\'s answer for its row arrives', async () => {
      const w = mountMatrix()
      await cell(w, 12, 'waiter').trigger('click') // row 12
      await cell(w, 13, 'warm_cuisine').trigger('click') // row 13
      await cell(w, 13, 'manager').trigger('click') // row 13 again, queued behind the one above
      expect(w.findAll('.is-pending')).toHaveLength(3)
      expect(cell(w, 14, 'manager').classes()).not.toContain('is-pending')

      await w.setProps({ busy: true })
      // the server answers row 12 first
      await w.setProps({ permissions: permissions.map((p) => (p.id === 12 ? { ...p, roleNames: ['manager', 'waiter'] } : p)) })
      expect(cell(w, 12, 'waiter').attributes('aria-checked')).toBe('true')
      expect(cell(w, 12, 'waiter').classes()).not.toContain('is-pending')
      expect(cell(w, 13, 'warm_cuisine').classes()).toContain('is-pending')
      expect(cell(w, 13, 'manager').classes()).toContain('is-pending')

      // then row 13, both changes in one answer each; the second answer carries the final list
      await w.setProps({ permissions: [permissions[0], { ...permissions[1], roleNames: ['manager', 'waiter'] }, { ...permissions[2], roleNames: ['waiter', 'warm_cuisine'] }, permissions[3]] })
      expect(cell(w, 13, 'warm_cuisine').attributes('aria-checked')).toBe('true')
      expect(cell(w, 13, 'manager').attributes('aria-checked')).toBe('false')
      expect(w.findAll('.is-pending')).toHaveLength(0)
    })

    it('releases a cell that the server refused: it shows the old state again and can be clicked again', async () => {
      const w = mountMatrix()
      await cell(w, 12, 'waiter').trigger('click')
      await w.setProps({ busy: true })
      expect(cell(w, 12, 'waiter').classes()).toContain('is-pending')
      await w.setProps({ busy: false }) // the write failed: the composable toasted and left the row alone
      const c = cell(w, 12, 'waiter')
      expect(c.classes()).not.toContain('is-pending')
      expect(c.attributes('aria-busy')).toBeUndefined()
      expect(c.attributes('aria-checked')).toBe('false')
      await c.trigger('click')
      expect(w.emitted('toggle')).toHaveLength(2)
    })

    it('says the whole matrix is busy to assistive technology while any write is in flight', async () => {
      const w = mountMatrix({ busy: true })
      expect(w.find('[role="table"]').attributes('aria-busy')).toBe('true')
      await w.setProps({ busy: false })
      expect(w.find('[role="table"]').attributes('aria-busy')).toBe('false')
    })
  })
})
