import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.name = 'ApiError'; this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import StaffApp from './StaffApp.vue'

const person = (over = {}) => ({
  id: 1, name: 'Αλέξης', email: 'alexis@example.com', phone: null, hourlyRate: 7, notes: null, isActive: true,
  roleIds: [2], lastActive: { at: null, onShift: false }, blockers: { scans: 0, shifts: 0, orders: 0, tokens: 0 }, ...over,
})
const role = (over = {}) => ({ id: 1, name: 'owner', label: 'Owner', minimumManHours: null, peopleCount: 1, reserved: true, ...over })
const permission = (over = {}) => ({ id: 10, path: '/admin/menus', group: 'Μενού', label: 'Μενού', description: '', roleNames: ['supervisor'], ...over })

const data = () => ({
  people: [
    person(),
    person({ id: 2, name: 'Βασίλης', email: 'vasilis@example.com', roleIds: [1, 2] }),
    person({ id: 3, name: 'Γιάννης', email: 'giannis@example.com', roleIds: [3] }),
    person({ id: 4, name: 'Δήμητρα', email: 'dimitra@example.com', roleIds: [3], isActive: false }),
  ],
  roles: [
    role({ id: 1, peopleCount: 1 }),
    role({ id: 2, name: 'supervisor', label: 'Manager', reserved: false, peopleCount: 2 }),
    role({ id: 3, name: 'waiter', label: 'Σερβιτόρος', reserved: false, peopleCount: 2 }),
  ],
  permissions: [
    permission(),
    permission({ id: 11, path: '/admin/staff', group: 'Προσωπικό', label: 'Προσωπικό', roleNames: ['supervisor'] }),
  ],
  summary: { active: 3, onShift: 0, inactive: 1 },
})
const props = (over = {}) => ({ data: data(), selected: null, currentUserId: 1, reservedRoles: ['owner', 'employee', 'terminal', 'waiter'], ...over })

const fail = (status, code, message = 'msg', fields = {}) => new ApiError(status, code, message, fields)
const deferred = () => {
  let resolve, reject
  const promise = new Promise((res, rej) => { resolve = res; reject = rej })
  return { promise, resolve, reject }
}

const mounted = []
function mountApp(p = props()) {
  const w = mount(StaffApp, { props: p, attachTo: document.body })
  mounted.push(w)
  return w
}
const hook = (w, name) => w.find(`[data-test="${name}"]`)
// The table rows also carry a "name" hook, so everything the drawer owns is looked up inside it.
const drawer = (w) => w.find('.bo-drawer')
const inDrawer = (w, name) => w.find(`.bo-drawer [data-test="${name}"]`)
const params = () => Object.fromEntries(new URLSearchParams(window.location.search))
const rowNames = (w) => w.findAll('.bo-table__row [data-test="name"]').map((n) => n.text())

async function openRow(w, id) {
  await hook(w, `row-${id}`).find('[data-test="name"]').trigger('click')
  await flushPromises()
}
async function openRoles(w) {
  await w.findAll('[role="tab"]')[1].trigger('click')
  await flushPromises()
}
async function openPermissions(w) {
  await w.findAll('[role="tab"]')[2].trigger('click')
  await flushPromises()
}
const confirmDelete = async (w) => {
  await inDrawer(w, 'delete').trigger('click')
  await w.find('.bo-drawer .bo-confirm__actions .bo-btn--danger').trigger('click')
  await flushPromises()
}

describe('StaffApp', () => {
  let errors
  let warns
  beforeEach(() => {
    vi.clearAllMocks()
    vi.useFakeTimers()
    errors = vi.spyOn(console, 'error').mockImplementation(() => {})
    warns = vi.spyOn(console, 'warn').mockImplementation(() => {})
    document.body.innerHTML = ''
    window.history.replaceState(null, '', '/admin/staff')
    useToast().message.value = ''
  })

  afterEach(() => {
    while (mounted.length > 0) mounted.pop().unmount()
    expect(errors).not.toHaveBeenCalled()
    expect(warns).not.toHaveBeenCalled()
    vi.useRealTimers()
    vi.restoreAllMocks()
    document.body.innerHTML = ''
  })

  describe('the first screen', () => {
    it('writes the header counts through the one rule: a count the payload lacks reads as zero, never "undefined"', () => {
      const w = mountApp(props({ data: { ...data(), summary: { active: 3 } } }))
      expect(w.find('.bo-header__summary').text()).toBe('3 ενεργοί · 0 στη βάρδια · 0 ανενεργοί')
    })

    it('renders the header, the tabs and the people table from its props', () => {
      const w = mountApp()

      expect(w.find('.bo-header__title').text()).toBe('Προσωπικό')
      expect(w.find('.bo-header__summary').text()).toBe('3 ενεργοί · 0 στη βάρδια · 1 ανενεργοί')
      expect(hook(w, 'new-person').text()).toBe('+ Νέο άτομο')
      const tabs = w.findAll('[role="tab"]')
      expect(tabs.map((tab) => tab.find('.bo-tab__label').text())).toEqual(['Άτομα', 'Ρόλοι', 'Άδειες'])
      expect(tabs.map((tab) => tab.attributes('aria-selected'))).toEqual(['true', 'false', 'false'])
      // Inactive people are hidden by default (behind the "show inactive" button); Δήμητρα is not listed.
      expect(rowNames(w)).toEqual(['Αλέξης', 'Βασίλης', 'Γιάννης'])
    })

    it('mounts neither the drawer nor the roles tab until they are asked for', () => {
      const w = mountApp()

      expect(w.find('.bo-table--people').exists()).toBe(true) // a page that rendered nothing would pass the lines below
      expect(drawer(w).exists()).toBe(false)
      expect(w.find('.bo-matrix').exists()).toBe(false)
      expect(w.find('.bo-roles__how').exists()).toBe(false)
      expect(params()).toEqual({})
    })

    it('starts on the roles tab when the url says ?tab=roles', () => {
      window.history.replaceState(null, '', '/admin/staff?tab=roles')
      const w = mountApp()

      expect(w.findAll('[role="tab"]').map((tab) => tab.attributes('aria-selected'))).toEqual(['false', 'true', 'false'])
      expect(w.find('.bo-roles__how').exists()).toBe(true)
      expect(w.find('.bo-matrix').exists()).toBe(false)
      expect(w.find('.bo-table--people').exists()).toBe(false)
    })

    it('starts on the permissions tab when the url says ?tab=permissions', () => {
      window.history.replaceState(null, '', '/admin/staff?tab=permissions')
      const w = mountApp()

      expect(w.findAll('[role="tab"]').map((tab) => tab.attributes('aria-selected'))).toEqual(['false', 'false', 'true'])
      expect(w.find('.bo-matrix').exists()).toBe(true)
      expect(w.find('.bo-roles__how').exists()).toBe(false)
      expect(w.find('.bo-table--people').exists()).toBe(false)
    })

    it('opens the person the page action selected, and mirrors it in the url', () => {
      const w = mountApp(props({ selected: 3 }))

      expect(inDrawer(w, 'name').element.value).toBe('Γιάννης')
      expect(params()).toEqual({ person: '3' })
    })

    it('drops a ?person= on the roles tab, where no drawer is shown, so the url never names one that is not there', () => {
      window.history.replaceState(null, '', '/admin/staff?tab=roles&person=3')
      const w = mountApp(props({ selected: 3 }))

      expect(w.find('.bo-roles__how').exists()).toBe(true)
      expect(drawer(w).exists()).toBe(false)
      expect(params()).toEqual({ tab: 'roles' })
    })

    it('drops a ?person= that names nobody the list holds instead of leaving it in the url', () => {
      window.history.replaceState(null, '', '/admin/staff?person=99&q=Βα')
      const w = mountApp()

      expect(drawer(w).exists()).toBe(false)
      expect(params()).toEqual({ q: 'Βα' })
    })
  })

  describe('tabs', () => {
    it('switching to the roles tab shows the roles panel (not the matrix), and the url remembers it', async () => {
      const w = mountApp()
      await openRoles(w)

      expect(w.find('.bo-roles__how').exists()).toBe(true)
      expect(w.find('.bo-matrix').exists()).toBe(false)
      expect(w.find('.bo-table--people').exists()).toBe(false)
      expect(w.findAll('[role="tab"]').map((tab) => tab.attributes('aria-selected'))).toEqual(['false', 'true', 'false'])
      expect(params()).toEqual({ tab: 'roles' })

      await w.findAll('[role="tab"]')[0].trigger('click')
      expect(w.find('.bo-table--people').exists()).toBe(true)
      expect(params()).toEqual({})
    })

    it('switching to the permissions tab shows the matrix, and the url remembers it', async () => {
      const w = mountApp()
      await openPermissions(w)

      expect(w.find('.bo-matrix').exists()).toBe(true)
      expect(w.find('.bo-roles__how').exists()).toBe(false)
      expect(w.find('.bo-table--people').exists()).toBe(false)
      expect(w.findAll('[role="tab"]').map((tab) => tab.attributes('aria-selected'))).toEqual(['false', 'false', 'true'])
      expect(params()).toEqual({ tab: 'permissions' })
    })

    it('closes an open person when the tab changes, so the url never names a drawer that is not there', async () => {
      const w = mountApp()
      await openRow(w, 2)
      expect(params()).toEqual({ person: '2' })

      await openRoles(w)
      expect(drawer(w).exists()).toBe(false)
      expect(params()).toEqual({ tab: 'roles' })
    })

    it('the new-person button on the roles tab brings the people tab back with an empty drawer', async () => {
      const w = mountApp()
      await openRoles(w)
      await hook(w, 'new-person').trigger('click')
      await flushPromises()

      expect(w.find('.bo-table--people').exists()).toBe(true)
      expect(inDrawer(w, 'name').element.value).toBe('')
      expect(params()).toEqual({})
    })
  })

  describe('a person', () => {
    it('clicking a row opens the drawer on that person and puts the id in the url', async () => {
      const w = mountApp()
      await openRow(w, 2)

      expect(inDrawer(w, 'name').element.value).toBe('Βασίλης')
      expect(params()).toEqual({ person: '2' })
    })

    it('saving an edit writes it, closes the drawer and updates the row and the toast', async () => {
      const w = mountApp()
      await openRow(w, 2)
      api.put.mockResolvedValue({ person: person({ id: 2, name: 'Βασίλης Π.', email: 'vasilis@example.com', roleIds: [1, 2] }), summary: { active: 3, onShift: 0, inactive: 1 } })

      await inDrawer(w, 'name').setValue('Βασίλης Π.')
      await inDrawer(w, 'save').trigger('click')
      await flushPromises()

      expect(api.put).toHaveBeenCalledTimes(1)
      expect(api.put.mock.calls[0][0]).toBe('/admin/api/staff/2')
      expect(api.put.mock.calls[0][1]).toMatchObject({ name: 'Βασίλης Π.', email: 'vasilis@example.com' })
      expect(drawer(w).exists()).toBe(false)
      expect(params()).toEqual({})
      expect(rowNames(w)).toContain('Βασίλης Π.')
      expect(useToast().message.value).toBe('Αποθηκεύτηκε · Βασίλης Π.')
    })

    it('an edit that issued a new PIN stays open, because that PIN is never shown again', async () => {
      const w = mountApp()
      await openRow(w, 2)
      api.put.mockResolvedValue({ person: person({ id: 2, name: 'Βασίλης', roleIds: [1, 2] }), summary: { active: 3, onShift: 0, inactive: 1 } })

      await inDrawer(w, 'new-pin').trigger('click')
      await inDrawer(w, 'save').trigger('click')
      await flushPromises()

      const sent = api.put.mock.calls[0][1].pin
      expect(sent).toMatch(/^\d{4}$/)
      expect(drawer(w).exists()).toBe(true)
      expect(w.find('.bo-drawer #staff-pin').element.value).toBe(sent) // the digits are still on screen, not the mask
      expect(inDrawer(w, 'pin-told').text()).toContain('Βασίλης')
    })

    it('the signed-in person cannot be deleted from their own drawer', async () => {
      const w = mountApp(props({ currentUserId: 1 }))
      await openRow(w, 1)
      expect(inDrawer(w, 'delete').exists()).toBe(false)
      expect(inDrawer(w, 'self-hint').exists()).toBe(true)

      await w.find('.bo-drawer [data-test="close"]').trigger('click')
      await openRow(w, 2)
      expect(inDrawer(w, 'delete').exists()).toBe(true)
      expect(inDrawer(w, 'self-hint').exists()).toBe(false)
    })

    it('deleting removes the row, closes the drawer and moves the header counts', async () => {
      const w = mountApp()
      await openRow(w, 3)
      api.delete.mockResolvedValue({ summary: { active: 2, onShift: 0, inactive: 1 } })

      await confirmDelete(w)

      expect(api.delete).toHaveBeenCalledWith('/admin/api/staff/3')
      expect(drawer(w).exists()).toBe(false)
      expect(rowNames(w)).toEqual(['Αλέξης', 'Βασίλης'])
      expect(w.find('.bo-header__summary').text()).toBe('2 ενεργοί · 0 στη βάρδια · 1 ανενεργοί')
    })

    it('a 409 from a delete renders in the drawer footer, and the person stays', async () => {
      const w = mountApp()
      await openRow(w, 3)
      api.delete.mockRejectedValue(fail(409, 'conflict', 'Έχει καταγεγραμμένες παραγγελίες'))

      await confirmDelete(w)

      expect(inDrawer(w, 'refusal').text()).toBe('Έχει καταγεγραμμένες παραγγελίες')
      // The body scrolls; a refusal there would be off-screen. It sits in the footer, beside the button that caused it.
      expect(w.find('.bo-drawer__footer [data-test="refusal"]').text()).toBe('Έχει καταγεγραμμένες παραγγελίες')
      expect(w.find('.bo-drawer__body [data-test="refusal"]').exists()).toBe(false)
      expect(drawer(w).exists()).toBe(true)
      expect(rowNames(w)).toContain('Γιάννης')
      expect(params()).toEqual({ person: '3' })
      expect(useToast().message.value).toBe('')
    })

    it('a second, identical 409 is shown too: the first refusal is cleared before the call goes out', async () => {
      const w = mountApp()
      await openRow(w, 3)
      api.delete.mockRejectedValueOnce(fail(409, 'conflict', 'Έχει παραγγελίες'))
      await confirmDelete(w)
      expect(inDrawer(w, 'refusal').exists()).toBe(true)

      // While the second request is out, the first answer must be gone (it is what makes the next identical text a change).
      const pending = deferred()
      api.delete.mockReturnValueOnce(pending.promise)
      await inDrawer(w, 'delete').trigger('click')
      await w.find('.bo-drawer .bo-confirm__actions .bo-btn--danger').trigger('click')
      await flushPromises()
      expect(inDrawer(w, 'refusal').exists()).toBe(false)

      pending.reject(fail(409, 'conflict', 'Έχει παραγγελίες'))
      await flushPromises()
      expect(inDrawer(w, 'refusal').text()).toBe('Έχει παραγγελίες')
      // The drawer's own reaction to a refusal: the "are you sure" box closes. It only happens if the drawer saw the text change.
      expect(w.find('.bo-drawer .bo-confirm__actions').exists()).toBe(false)
      expect(inDrawer(w, 'delete').exists()).toBe(true)
    })

    it('a refusal does not follow the owner to the next person', async () => {
      const w = mountApp()
      await openRow(w, 3)
      api.delete.mockRejectedValue(fail(409, 'conflict', 'Έχει παραγγελίες'))
      await confirmDelete(w)
      expect(inDrawer(w, 'refusal').exists()).toBe(true)

      await openRow(w, 2) // the drawer is the same instance; only its person changes

      expect(inDrawer(w, 'name').element.value).toBe('Βασίλης')
      expect(inDrawer(w, 'refusal').exists()).toBe(false)
    })

    it('a 422 shows under its field, and shows again when the owner edits the box and is refused the same way', async () => {
      const w = mountApp()
      await openRow(w, 2)
      api.put.mockRejectedValue(fail(422, 'validation', 'Μη έγκυρα δεδομένα', { email: 'Το email δεν είναι έγκυρο' }))

      await inDrawer(w, 'save').trigger('click')
      await flushPromises()
      expect(w.find('.bo-drawer .bo-field.is-error .bo-field__hint').text()).toBe('Το email δεν είναι έγκυρο')
      expect(inDrawer(w, 'refusal').exists()).toBe(false) // the text is under the box, not repeated in an alert

      await w.find('.bo-drawer #staff-email').setValue('vasilis@example.org') // editing hides the stale error
      expect(w.find('.bo-drawer .bo-field.is-error .bo-field__hint').exists()).toBe(false)

      await inDrawer(w, 'save').trigger('click')
      await flushPromises()
      expect(w.find('.bo-drawer .bo-field.is-error .bo-field__hint').text()).toBe('Το email δεν είναι έγκυρο')
    })
  })

  describe('a new person', () => {
    const fillNew = async (w) => {
      await inDrawer(w, 'name').setValue('Νίκος Κ.')
      await w.find('.bo-drawer #staff-email').setValue('nikos@example.com')
      await inDrawer(w, 'new-pin').trigger('click')
    }

    it('opens an empty drawer and leaves the url alone, since there is no id to put in it', async () => {
      window.history.replaceState(null, '', '/admin/staff?q=Βα')
      const w = mountApp()
      await hook(w, 'new-person').trigger('click')
      await flushPromises()

      expect(inDrawer(w, 'name').element.value).toBe('')
      expect(w.find('.bo-drawer .bo-drawer__title').text()).toBe('Νέο άτομο')
      expect(inDrawer(w, 'delete').exists()).toBe(false)
      expect(params()).toEqual({ q: 'Βα' })
    })

    it('a successful create selects the new person: the drawer stays, on them, and the url names them', async () => {
      const w = mountApp()
      await hook(w, 'new-person').trigger('click')
      await fillNew(w)
      api.post.mockResolvedValue({ person: person({ id: 9, name: 'Νίκος Κ.', email: 'nikos@example.com', roleIds: [] }), summary: { active: 4, onShift: 0, inactive: 1 } })

      await inDrawer(w, 'save').trigger('click')
      await flushPromises()

      expect(api.post).toHaveBeenCalledTimes(1)
      expect(api.post.mock.calls[0][0]).toBe('/admin/api/staff')
      expect(api.post.mock.calls[0][1]).toMatchObject({ name: 'Νίκος Κ.', email: 'nikos@example.com' })
      expect(api.post.mock.calls[0][1].pin).toMatch(/^\d{4}$/)
      expect(params()).toEqual({ person: '9' })
      expect(w.find('.bo-drawer .bo-drawer__title').text()).toBe('Νίκος Κ.')
      expect(inDrawer(w, 'delete').exists()).toBe(true) // it is a saved person now
      expect(inDrawer(w, 'pin-told').text()).toContain('Νίκος Κ.') // the PIN the owner must pass on is still on screen
      expect(rowNames(w)).toContain('Νίκος Κ.')
      expect(w.find('.bo-header__summary').text()).toBe('4 ενεργοί · 0 στη βάρδια · 1 ανενεργοί')
    })

    it('a refused create keeps the new-person form, with its message, and writes nothing to the url', async () => {
      const w = mountApp()
      await hook(w, 'new-person').trigger('click')
      await fillNew(w)
      api.post.mockRejectedValue(fail(422, 'validation', 'Μη έγκυρα δεδομένα', { email: 'Αυτό το email χρησιμοποιείται ήδη' }))

      await inDrawer(w, 'save').trigger('click')
      await flushPromises()

      expect(w.find('.bo-drawer .bo-field.is-error .bo-field__hint').text()).toBe('Αυτό το email χρησιμοποιείται ήδη')
      expect(w.find('.bo-drawer .bo-drawer__title').text()).toBe('Νίκος Κ.')
      expect(inDrawer(w, 'delete').exists()).toBe(false)
      expect(params()).toEqual({})
      expect(rowNames(w)).toHaveLength(3)
    })

    it('cancelling throws the form away, and a reload would not bring it back', async () => {
      const w = mountApp()
      await hook(w, 'new-person').trigger('click')
      await inDrawer(w, 'name').setValue('Μισό')
      expect(drawer(w).exists()).toBe(true)
      await inDrawer(w, 'close').trigger('click')
      await flushPromises()

      expect(drawer(w).exists()).toBe(false)
      expect(params()).toEqual({})
      // "Reload": a second page load from the same url shows no drawer.
      w.unmount()
      mounted.pop()
      expect(drawer(mountApp()).exists()).toBe(false)
    })
  })

  describe('the roles tab', () => {
    it('toggling a cell writes the whole row, and the switch moves once the server has answered', async () => {
      const w = mountApp()
      await openPermissions(w)
      const cell = () => hook(w, 'cell-10-waiter')
      expect(cell().attributes('aria-checked')).toBe('false')
      api.put.mockResolvedValue({ permission: permission({ roleNames: ['supervisor', 'waiter'] }) })

      await cell().trigger('click')
      await flushPromises()

      expect(api.put).toHaveBeenCalledWith('/admin/api/permissions/10', { roleNames: ['supervisor', 'waiter'] })
      expect(cell().attributes('aria-checked')).toBe('true')
      expect(useToast().message.value).toBe('Η άδεια ενημερώθηκε')
    })

    it('shows the cell as working for exactly as long as its write is out', async () => {
      const w = mountApp()
      await openPermissions(w)
      const pending = deferred()
      api.put.mockReturnValue(pending.promise)

      await hook(w, 'cell-10-waiter').trigger('click')
      await flushPromises()
      expect(hook(w, 'cell-10-waiter').classes()).toContain('is-pending')
      expect(hook(w, 'cell-10-waiter').attributes('aria-busy')).toBe('true')
      expect(hook(w, 'cell-10-waiter').attributes('aria-checked')).toBe('false') // not moved yet
      // Only that cell: its neighbours are not waiting.
      expect(hook(w, 'cell-10-supervisor').classes()).not.toContain('is-pending')
      expect(hook(w, 'cell-11-waiter').classes()).not.toContain('is-pending')

      pending.resolve({ permission: permission({ roleNames: ['supervisor', 'waiter'] }) })
      await flushPromises()
      expect(hook(w, 'cell-10-waiter').classes()).not.toContain('is-pending')
      expect(hook(w, 'cell-10-waiter').attributes('aria-busy')).toBeUndefined()
      expect(hook(w, 'cell-10-waiter').attributes('aria-checked')).toBe('true')
    })

    it('stops showing the cell as working when its write is refused, and the switch stays where it was', async () => {
      const w = mountApp()
      await openPermissions(w)
      api.put.mockRejectedValue(fail(500, 'error', 'Κάτι πήγε στραβά'))

      await hook(w, 'cell-10-waiter').trigger('click')
      await flushPromises()

      expect(hook(w, 'cell-10-waiter').classes()).not.toContain('is-pending')
      expect(hook(w, 'cell-10-waiter').attributes('aria-checked')).toBe('false')
      expect(useToast().message.value).toBe('Κάτι πήγε στραβά')
    })

    it('creating a role adds it to the matrix and the list, and closes the form', async () => {
      const w = mountApp()
      await openRoles(w)
      await hook(w, 'add').trigger('click')
      await w.find('[data-test="form"] [data-test="name-input"]').setValue('cook')
      await w.find('[data-test="form"] [data-test="label-input"]').setValue('Μάγειρας')
      api.post.mockResolvedValue({
        role: role({ id: 7, name: 'cook', label: 'Μάγειρας', reserved: false, peopleCount: 0 }),
        roles: [...data().roles, role({ id: 7, name: 'cook', label: 'Μάγειρας', reserved: false, peopleCount: 0 })],
      })

      await w.find('[data-test="form"] [data-test="save"]').trigger('click')
      await flushPromises()

      expect(api.post).toHaveBeenCalledWith('/admin/api/roles', { name: 'cook', label: 'Μάγειρας', minimumManHours: null })
      expect(w.find('[data-test="form"]').exists()).toBe(false)
      expect(hook(w, 'role-7').exists()).toBe(true)
      expect(useToast().message.value).toBe('Ο ρόλος αποθηκεύτηκε · Μάγειρας')
      await openPermissions(w) // the new role's column is on the permissions tab now
      expect(hook(w, 'head-cook').exists()).toBe(true)
    })

    it('a 409 on a role delete shows in that role\'s form, and the role stays in the matrix', async () => {
      const w = mountApp()
      await openRoles(w)
      await hook(w, 'edit-3').trigger('click')
      api.delete.mockRejectedValue(fail(409, 'conflict', 'Ο ρόλος έχει άτομα'))

      await w.find('[data-test="form"] [data-test="delete"]').trigger('click')
      await w.find('[data-test="form"] .bo-confirm__actions .bo-btn--danger').trigger('click')
      await flushPromises()

      expect(w.find('[data-test="form"] [data-test="refusal"]').text()).toBe('Ο ρόλος έχει άτομα')
      await openPermissions(w) // the role's column is on the permissions tab now
      expect(hook(w, 'head-waiter').exists()).toBe(true)
    })

    it('clears the previous refusal before the next call, so the same refusal can appear again', async () => {
      const w = mountApp()
      await openRoles(w)
      await hook(w, 'edit-3').trigger('click')
      api.delete.mockRejectedValueOnce(fail(409, 'conflict', 'Ο ρόλος έχει άτομα'))
      const del = async () => {
        await w.find('[data-test="form"] [data-test="delete"]').trigger('click')
        await w.find('[data-test="form"] .bo-confirm__actions .bo-btn--danger').trigger('click')
        await flushPromises()
      }
      await del()
      expect(w.find('[data-test="form"] [data-test="refusal"]').exists()).toBe(true)

      const pending = deferred()
      api.delete.mockReturnValueOnce(pending.promise)
      await del()
      expect(w.find('[data-test="form"] [data-test="refusal"]').exists()).toBe(false)

      pending.reject(fail(409, 'conflict', 'Ο ρόλος έχει άτομα'))
      await flushPromises()
      expect(w.find('[data-test="form"] [data-test="refusal"]').text()).toBe('Ο ρόλος έχει άτομα')
    })

    it('a role 422 shows under its box, and shows again after the owner edits the box and is refused the same way', async () => {
      const w = mountApp()
      await openRoles(w)
      await hook(w, 'edit-3').trigger('click')
      api.put.mockRejectedValue(fail(422, 'validation', 'Μη έγκυρα δεδομένα', { label: 'Το όνομα υπάρχει ήδη' }))
      const form = () => w.find('[data-test="form"]')

      await form().find('[data-test="label-input"]').setValue('Μάγειρας')
      await form().find('[data-test="save"]').trigger('click')
      await flushPromises()
      expect(form().find('.bo-field.is-error .bo-field__hint').text()).toBe('Το όνομα υπάρχει ήδη')

      await form().find('[data-test="label-input"]').setValue('Μάγειρας 2')
      expect(form().find('.bo-field.is-error').exists()).toBe(false)
      await form().find('[data-test="save"]').trigger('click')
      await flushPromises()
      expect(form().find('.bo-field.is-error .bo-field__hint').text()).toBe('Το όνομα υπάρχει ήδη')
    })
  })
})
