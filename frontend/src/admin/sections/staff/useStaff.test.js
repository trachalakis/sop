import { describe, it, expect, vi, beforeEach } from 'vitest'
import { nextTick } from 'vue'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import { t } from '../../lib/i18n.js'
import { useStaff } from './useStaff.js'

const person = (over) => ({
  id: 1, name: 'Αλέξης', email: 'alexis@example.com', phone: null, hourlyRate: 7, notes: null, isActive: true,
  roleIds: [2], lastActive: { at: null, onShift: false }, blockers: { scans: 0, shifts: 0, orders: 0, tokens: 0 }, ...over,
})
const role = (over) => ({ id: 1, name: 'webmaster', label: 'Webmaster', minimumManHours: null, peopleCount: 1, reserved: true, ...over })
const permission = (over) => ({ id: 10, path: '/admin/menus', group: 'Μενού', label: 'Μενού', description: '', roleNames: ['manager'], ...over })

function data() {
  return {
    people: [
      person(),
      person({ id: 2, name: 'Βασίλης', roleIds: [1, 2] }),
      person({ id: 3, name: 'Γιάννης', roleIds: [3], lastActive: { at: '2026-10-24T10:00:00+03:00', onShift: true } }),
      person({ id: 4, name: 'Δήμητρα', roleIds: [3], isActive: false, lastActive: { at: '2024-05-01T10:00:00+03:00', onShift: true } }),
    ],
    roles: [
      role({ id: 1, peopleCount: 1 }),
      role({ id: 2, name: 'manager', label: 'Manager', reserved: false, peopleCount: 2 }),
      role({ id: 3, name: 'waiter', label: 'Σερβιτόρος', reserved: false, peopleCount: 2 }),
    ],
    permissions: [
      permission(),
      permission({ id: 11, path: '/admin/staff', label: 'Προσωπικό', roleNames: ['manager', 'ghost'] }),
    ],
    summary: { active: 3, onShift: 1, inactive: 1 },
  }
}

const props = (over = {}) => ({ data: data(), selected: null, currentUserId: 1, reservedRoles: ['webmaster'], ...over })
const params = () => Object.fromEntries(new URLSearchParams(window.location.search))
const names = (m) => m.people.value.map((p) => p.name)
const toast = () => useToast().message.value
const fail = (status, code, message = 'msg', fields = {}) => new ApiError(status, code, message, fields)
const deferred = () => {
  let resolve, reject
  const promise = new Promise((res, rej) => { resolve = res; reject = rej })
  return { promise, resolve, reject }
}
const flush = async () => { for (let i = 0; i < 5; i++) await Promise.resolve(); await nextTick() }

describe('useStaff', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    window.history.replaceState(null, '', '/admin/staff')
    useToast().message.value = ''
  })

  describe('state from props and the url', () => {
    it('starts from the data, people in sort order, on the people tab with nothing open', () => {
      const m = useStaff(props())
      expect(names(m)).toEqual(['Αλέξης', 'Βασίλης', 'Γιάννης', 'Δήμητρα'])
      expect(m.roles.value).toHaveLength(3)
      expect(m.permissions.value).toHaveLength(2)
      expect(m.summary.value).toEqual({ active: 3, onShift: 1, inactive: 1 })
      expect(m.tab.value).toBe('people')
      expect(m.personId.value).toBeNull()
      expect(m.currentPerson.value).toBeNull()
      expect(m.busy.value).toBe(false)
    })

    it('sorts the incoming people: active first, inactive last', () => {
      const d = data()
      d.people = [d.people[3], d.people[1], d.people[0]]
      expect(names(useStaff(props({ data: d })))).toEqual(['Αλέξης', 'Βασίλης', 'Δήμητρα'])
    })

    it('?person= from the url selects that person on load', () => {
      window.history.replaceState(null, '', '/admin/staff?person=2')
      const m = useStaff(props())
      expect(m.personId.value).toBe(2)
      expect(m.currentPerson.value.name).toBe('Βασίλης')
    })

    it('a ?person= that matches nobody leaves currentPerson null, without an error', () => {
      window.history.replaceState(null, '', '/admin/staff?person=999')
      const m = useStaff(props())
      expect(m.currentPerson.value).toBeNull()
      window.history.replaceState(null, '', '/admin/staff?person=abc')
      expect(useStaff(props()).personId.value).toBeNull()
    })

    it('uses the server-validated `selected` when the url names nobody', () => {
      const m = useStaff(props({ selected: 3 }))
      expect(m.currentPerson.value.name).toBe('Γιάννης')
    })

    it('openPerson writes ?person=, closePerson clears it', async () => {
      const m = useStaff(props())
      m.openPerson(3)
      await nextTick()
      expect(params().person).toBe('3')
      expect(m.currentPerson.value.id).toBe(3)
      m.closePerson()
      await nextTick()
      expect(params().person).toBeUndefined()
      expect(m.currentPerson.value).toBeNull()
    })

    it('newPerson opens an empty drawer and drops any selected person', async () => {
      const m = useStaff(props())
      m.openPerson(3)
      m.newPerson()
      await nextTick()
      expect(m.creating.value).toBe(true)
      expect(m.currentPerson.value).toBeNull()
      expect(params().person).toBeUndefined()
      m.openPerson(2)
      expect(m.creating.value).toBe(false)
    })

    it('mirrors tab, role and q to the url; an unknown tab falls back to people', async () => {
      const m = useStaff(props())
      m.tab.value = 'roles'
      m.roleId.value = 3
      m.q.value = 'αλ'
      await nextTick()
      expect(params()).toEqual({ tab: 'roles', role: '3', q: 'αλ' })
      m.tab.value = 'people'
      await nextTick()
      expect(params().tab).toBeUndefined()
      window.history.replaceState(null, '', '/admin/staff?tab=nonsense&role=x')
      const again = useStaff(props())
      expect(again.tab.value).toBe('people')
      expect(again.roleId.value).toBeNull()
    })

    it('visiblePeople filters by status, role and search, deciding on shift by statusOf', () => {
      const m = useStaff(props())
      expect(m.visiblePeople.value.map((p) => p.id)).toEqual([1, 2, 3])
      m.status.value = 'onShift'
      expect(m.visiblePeople.value.map((p) => p.id)).toEqual([3]) // the inactive clock-out forgotten in 2024 is not on shift
      m.status.value = 'inactive'
      expect(m.visiblePeople.value.map((p) => p.id)).toEqual([4])
      m.status.value = 'all'
      m.roleId.value = 1
      expect(m.visiblePeople.value.map((p) => p.id)).toEqual([2])
      m.roleId.value = null
      m.q.value = 'γιαν'
      expect(m.visiblePeople.value.map((p) => p.id)).toEqual([3])
    })
  })

  describe('person writes', () => {
    it('a create POSTs once to /admin/api/staff, appends in sort order, takes the summary and selects the person', async () => {
      const m = useStaff(props())
      const created = person({ id: 9, name: 'Αννα', roleIds: [3] })
      api.post.mockResolvedValue({ person: created, summary: { active: 4, onShift: 1, inactive: 1 } })
      m.newPerson()
      const result = await m.savePerson({ id: null, name: 'Αννα', email: 'anna@example.com', pin: '4821', roleIds: [3], hourlyRate: 8, phone: null, notes: null, isActive: true })
      expect(result).toEqual({ ok: true })
      expect(api.post).toHaveBeenCalledTimes(1)
      expect(api.post).toHaveBeenCalledWith('/admin/api/staff', {
        name: 'Αννα', email: 'anna@example.com', pin: '4821', roleIds: [3], hourlyRate: 8, phone: null, notes: null, isActive: true,
      })
      expect(names(m)).toEqual(['Αλέξης', 'Αννα', 'Βασίλης', 'Γιάννης', 'Δήμητρα'])
      expect(m.summary.value).toEqual({ active: 4, onShift: 1, inactive: 1 })
      expect(m.personId.value).toBe(9)
      expect(m.creating.value).toBe(false)
      expect(m.currentPerson.value.id).toBe(9)
      expect(toast()).toBe(t('staff.toast.saved', { name: 'Αννα' }))
    })

    it('an update PUTs to /admin/api/staff/{id} and replaces that row only, keeping the others as they were', async () => {
      const m = useStaff(props())
      const before = [...m.people.value]
      api.put.mockResolvedValue({ person: person({ id: 2, name: 'Βασίλης Κ.', phone: '6900000000', roleIds: [2] }), summary: { active: 3, onShift: 1, inactive: 1 } })
      m.openPerson(2)
      const result = await m.savePerson({ id: 2, name: 'Βασίλης Κ.', phone: '6900000000', roleIds: [2] })
      expect(result).toEqual({ ok: true })
      expect(api.post).not.toHaveBeenCalled()
      expect(api.put).toHaveBeenCalledTimes(1)
      expect(api.put).toHaveBeenCalledWith('/admin/api/staff/2', { name: 'Βασίλης Κ.', phone: '6900000000', roleIds: [2] })
      expect(m.people.value).toHaveLength(4)
      expect(m.people.value.find((p) => p.id === 2).name).toBe('Βασίλης Κ.')
      for (const old of before.filter((p) => p.id !== 2)) expect(m.people.value).toContain(old)
      expect(m.personId.value).toBe(2) // an update leaves the drawer on the person
      expect(toast()).toBe(t('staff.toast.saved', { name: 'Βασίλης Κ.' }))
    })

    it('re-sorts when an update changes the name or deactivates the person', async () => {
      const m = useStaff(props())
      api.put.mockResolvedValue({ person: person({ id: 1, isActive: false }), summary: { active: 2, onShift: 1, inactive: 2 } })
      await m.savePerson({ id: 1, isActive: false })
      expect(names(m)).toEqual(['Βασίλης', 'Γιάννης', 'Αλέξης', 'Δήμητρα'])
    })

    it('never sends hourlyRate null, an empty rate, the id, or anything outside the form fields', async () => {
      const m = useStaff(props())
      api.put.mockResolvedValue({ person: person(), summary: data().summary })
      await m.savePerson({ id: 1, name: 'Αλέξης', hourlyRate: null, pin: '', blockers: { scans: 1 }, lastActive: {}, roleIds: [2] })
      expect(api.put.mock.calls[0][1]).toEqual({ name: 'Αλέξης', roleIds: [2] })
      expect(Object.hasOwn(api.put.mock.calls[0][1], 'hourlyRate')).toBe(false)
      await m.savePerson({ id: 1, hourlyRate: '' })
      expect(Object.hasOwn(api.put.mock.calls[1][1], 'hourlyRate')).toBe(false)
      await m.savePerson({ id: 1, hourlyRate: '8.5' })
      expect(api.put.mock.calls[2][1]).toEqual({ hourlyRate: 8.5 })
      await m.savePerson({ id: 1, hourlyRate: 0 })
      expect(api.put.mock.calls[3][1]).toEqual({ hourlyRate: 0 })
    })

    it('recounts each role\'s people from the people it now holds', async () => {
      const m = useStaff(props())
      const counts = () => Object.fromEntries(m.roles.value.map((r) => [r.id, r.peopleCount]))
      expect(counts()).toEqual({ 1: 1, 2: 2, 3: 2 })
      api.post.mockResolvedValue({ person: person({ id: 9, name: 'Αννα', roleIds: [1, 3] }), summary: data().summary })
      await m.savePerson({ id: null, name: 'Αννα' })
      expect(counts()).toEqual({ 1: 2, 2: 2, 3: 3 })
      api.put.mockResolvedValue({ person: person({ id: 2, name: 'Βασίλης', roleIds: [] }), summary: data().summary })
      await m.savePerson({ id: 2, roleIds: [] })
      expect(counts()).toEqual({ 1: 1, 2: 1, 3: 3 })
    })

    it('a 422 resolves {ok:false, fields, message}, raises no toast and leaves people and the drawer exactly as they were', async () => {
      const m = useStaff(props())
      m.openPerson(1)
      const before = m.people.value
      api.put.mockRejectedValue(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { email: 'Δώστε μια έγκυρη διεύθυνση email' }))
      const result = await m.savePerson({ id: 1, email: 'x' })
      expect(result).toEqual({ ok: false, fields: { email: 'Δώστε μια έγκυρη διεύθυνση email' }, message: 'Δώστε μια έγκυρη διεύθυνση email' })
      expect(toast()).toBe('')
      expect(m.people.value).toBe(before)
      expect(m.personId.value).toBe(1)
      expect(m.busy.value).toBe(false)
    })

    it('a 422 on a create keeps the new-person drawer open', async () => {
      const m = useStaff(props())
      m.newPerson()
      api.post.mockRejectedValue(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { pin: 'Το PIN πρέπει να αποτελείται από 4 έως 8 ψηφία' }))
      const result = await m.savePerson({ id: null, name: 'Αννα' })
      expect(result.ok).toBe(false)
      expect(result.fields).toEqual({ pin: 'Το PIN πρέπει να αποτελείται από 4 έως 8 ψηφία' })
      expect(m.creating.value).toBe(true)
      expect(m.people.value).toHaveLength(4)
    })

    it('a 409 and a 403 resolve {ok:false, message} for the drawer footer, with no toast and no change', async () => {
      const m = useStaff(props())
      m.openPerson(1)
      const before = m.people.value
      api.put.mockRejectedValueOnce(fail(409, 'conflict', 'Δεν μπορείτε να απενεργοποιήσετε τον εαυτό σας'))
      expect(await m.savePerson({ id: 1, isActive: false })).toEqual({ ok: false, fields: {}, message: 'Δεν μπορείτε να απενεργοποιήσετε τον εαυτό σας' })
      api.put.mockRejectedValueOnce(fail(403, 'forbidden', 'Δεν έχετε πρόσβαση'))
      expect(await m.savePerson({ id: 1, name: 'Χ' })).toEqual({ ok: false, fields: {}, message: 'Δεν έχετε πρόσβαση' })
      expect(toast()).toBe('')
      expect(m.people.value).toBe(before)
      expect(m.personId.value).toBe(1)
    })

    it('an unexpected failure (network, 500) resolves {ok:false} and raises a toast, changing nothing', async () => {
      const m = useStaff(props())
      m.openPerson(1)
      const before = m.people.value
      api.put.mockRejectedValueOnce(fail(0, 'network', t('common.error.network')))
      const result = await m.savePerson({ id: 1, name: 'Χ' })
      expect(result).toEqual({ ok: false, fields: {}, message: t('common.error.network') })
      expect(toast()).toBe(t('common.error.network'))
      useToast().message.value = ''
      api.put.mockRejectedValueOnce(fail(500, 'error', 'boom'))
      expect((await m.savePerson({ id: 1, name: 'Χ' })).ok).toBe(false)
      expect(toast()).toBe('boom')
      expect(m.people.value).toBe(before)
    })

    it('a 404 on update means the person is gone: the row leaves, the drawer closes, the header counts follow', async () => {
      const m = useStaff(props())
      m.openPerson(3) // on shift
      api.put.mockRejectedValue(fail(404, 'not_found', 'Το άτομο δεν βρέθηκε'))
      const result = await m.savePerson({ id: 3, name: 'Χ' })
      expect(result).toEqual({ ok: false, fields: {}, message: 'Το άτομο δεν βρέθηκε' })
      expect(m.people.value.map((p) => p.id)).toEqual([1, 2, 4])
      expect(m.personId.value).toBeNull()
      expect(m.summary.value).toEqual({ active: 2, onShift: 0, inactive: 1 })
      expect(m.roles.value.find((r) => r.id === 3).peopleCount).toBe(1)
      // the drawer is closed, so it cannot show the refusal: the toast is the only outlet
      expect(toast()).toBe('Το άτομο δεν βρέθηκε')
    })

    it('busy is true while a write is in flight and false after, even when it fails', async () => {
      const m = useStaff(props())
      const d = deferred()
      api.put.mockReturnValue(d.promise)
      const pending = m.savePerson({ id: 1, name: 'Χ' })
      expect(m.busy.value).toBe(true)
      d.reject(fail(422, 'validation', 'm', { name: 'x' }))
      await pending
      expect(m.busy.value).toBe(false)
    })
    it('a non-numeric rate string is passed through for the server to refuse, never turned into null', async () => {
      const m = useStaff(props())
      api.put.mockResolvedValue({ person: person(), summary: data().summary })
      await m.savePerson({ id: 1, hourlyRate: 'abc' })
      expect(api.put.mock.calls[0][1]).toEqual({ hourlyRate: 'abc' })
    })

    it('a create that finishes after the owner opened someone else does not pull the drawer to the new person', async () => {
      const m = useStaff(props())
      const d = deferred()
      api.post.mockReturnValue(d.promise)
      m.newPerson()
      const pending = m.savePerson({ id: null, name: 'Αννα' })
      m.openPerson(2)
      d.resolve({ person: person({ id: 9, name: 'Αννα' }), summary: data().summary })
      expect(await pending).toEqual({ ok: true })
      expect(m.people.value.some((p) => p.id === 9)).toBe(true) // it is saved and listed
      expect(m.personId.value).toBe(2) // but the drawer stays where the owner put it
    })

    it('a create that finishes while its own drawer is still open selects the new person', async () => {
      const m = useStaff(props())
      const d = deferred()
      api.post.mockReturnValue(d.promise)
      m.newPerson()
      const pending = m.savePerson({ id: null, name: 'Αννα' })
      d.resolve({ person: person({ id: 9, name: 'Αννα' }), summary: data().summary })
      await pending
      expect(m.personId.value).toBe(9)
    })

    it('a 2xx with an unreadable body resolves {ok:false}, toasts, patches nothing and does not throw', async () => {
      const m = useStaff(props())
      const before = m.people.value
      api.post.mockResolvedValueOnce({})
      expect((await m.savePerson({ id: null, name: 'Χ' })).ok).toBe(false)
      expect(toast()).toBe(t('common.error.generic'))
      api.put.mockResolvedValueOnce(null)
      expect((await m.savePerson({ id: 1, name: 'Χ' })).ok).toBe(false)
      expect(m.people.value).toBe(before)
      expect(m.busy.value).toBe(false)
    })
  })

  describe('deletePerson', () => {
    it('DELETEs, removes the row, takes the summary from the answer, recounts roles and closes the drawer on that person', async () => {
      const m = useStaff(props())
      m.openPerson(2)
      api.delete.mockResolvedValue({ summary: { active: 2, onShift: 1, inactive: 1 } })
      const result = await m.deletePerson(2)
      expect(result).toEqual({ ok: true })
      expect(api.delete).toHaveBeenCalledWith('/admin/api/staff/2')
      expect(m.people.value.map((p) => p.id)).toEqual([1, 3, 4])
      expect(m.summary.value).toEqual({ active: 2, onShift: 1, inactive: 1 })
      expect(m.personId.value).toBeNull()
      expect(m.roles.value.find((r) => r.id === 1).peopleCount).toBe(0)
      expect(toast()).toBe(t('staff.toast.deleted', { name: 'Βασίλης' }))
    })

    it('deleting someone else leaves the open drawer alone', async () => {
      const m = useStaff(props())
      m.openPerson(1)
      api.delete.mockResolvedValue({ summary: data().summary })
      await m.deletePerson(4)
      expect(m.personId.value).toBe(1)
    })

    it('a 409 leaves the person and the drawer, resolves {ok:false, message} and raises no toast', async () => {
      const m = useStaff(props())
      m.openPerson(1)
      const before = m.people.value
      api.delete.mockRejectedValue(fail(409, 'conflict', 'Το άτομο έχει ιστορικό — απενεργοποιήστε το'))
      expect(await m.deletePerson(1)).toEqual({ ok: false, fields: {}, message: 'Το άτομο έχει ιστορικό — απενεργοποιήστε το' })
      expect(m.people.value).toBe(before)
      expect(m.personId.value).toBe(1)
      expect(toast()).toBe('')
    })

    it('a 404 means it is already gone: the row leaves locally, reported as a refusal and a toast, since the drawer that would show it is closed', async () => {
      const m = useStaff(props())
      api.delete.mockRejectedValue(fail(404, 'not_found', 'Το άτομο δεν βρέθηκε'))
      const result = await m.deletePerson(4)
      expect(result.ok).toBe(false)
      expect(m.people.value.map((p) => p.id)).toEqual([1, 2, 3])
      expect(m.summary.value).toEqual({ active: 3, onShift: 1, inactive: 0 })
      expect(toast()).toBe('Το άτομο δεν βρέθηκε')
    })
  })

  describe('togglePermission', () => {
    it('PUTs the row\'s full new list (current roleNames plus the name, ghosts kept) and writes the row from the answer', async () => {
      const m = useStaff(props())
      const other = m.permissions.value[0]
      api.put.mockResolvedValue({ permission: permission({ id: 11, path: '/admin/staff', label: 'Προσωπικό', roleNames: ['manager', 'ghost', 'waiter'] }) })
      const result = await m.togglePermission(11, 'waiter', true)
      expect(result).toEqual({ ok: true })
      expect(api.put).toHaveBeenCalledTimes(1)
      expect(api.put).toHaveBeenCalledWith('/admin/api/permissions/11', { roleNames: ['manager', 'ghost', 'waiter'] })
      expect(m.permissions.value.find((p) => p.id === 11).roleNames).toEqual(['manager', 'ghost', 'waiter'])
      expect(m.permissions.value[0]).toBe(other) // the other row is untouched
      expect(toast()).toBe(t('staff.toast.permission'))
    })

    it('removing a name sends the row\'s other names, ghosts included, and nothing built from the roles list', async () => {
      const m = useStaff(props())
      api.put.mockResolvedValue({ permission: permission({ id: 11, roleNames: ['ghost'] }) })
      await m.togglePermission(11, 'manager', false)
      expect(api.put).toHaveBeenCalledWith('/admin/api/permissions/11', { roleNames: ['ghost'] })
    })

    it('never sends webmaster: toggling it makes no request, and a stored webmaster is stripped from the list', async () => {
      const d = data()
      d.permissions[0].roleNames = ['webmaster', 'manager']
      const m = useStaff(props({ data: d }))
      expect(await m.togglePermission(10, 'webmaster', false)).toEqual({ ok: false })
      expect(api.put).not.toHaveBeenCalled()
      api.put.mockResolvedValue({ permission: permission({ roleNames: ['manager', 'waiter'] }) })
      await m.togglePermission(10, 'waiter', true)
      expect(api.put).toHaveBeenCalledWith('/admin/api/permissions/10', { roleNames: ['manager', 'waiter'] })
    })

    it('does not touch the row until the server has answered (no optimistic write)', async () => {
      const m = useStaff(props())
      const d = deferred()
      api.put.mockReturnValue(d.promise)
      const pending = m.togglePermission(10, 'waiter', true)
      await flush()
      expect(m.permissions.value.find((p) => p.id === 10).roleNames).toEqual(['manager'])
      expect(m.busy.value).toBe(true)
      d.resolve({ permission: permission({ roleNames: ['manager', 'waiter'] }) })
      await pending
      expect(m.permissions.value.find((p) => p.id === 10).roleNames).toEqual(['manager', 'waiter'])
      expect(m.busy.value).toBe(false)
    })

    it('on a rejection leaves the row exactly as it was and shows a toast', async () => {
      const m = useStaff(props())
      const row = m.permissions.value.find((p) => p.id === 10)
      api.put.mockRejectedValue(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { roleNames: 'Άγνωστος ρόλος' }))
      const result = await m.togglePermission(10, 'waiter', true)
      expect(result.ok).toBe(false)
      expect(m.permissions.value.find((p) => p.id === 10)).toBe(row)
      expect(toast()).toBe('Άγνωστος ρόλος')
    })

    it('two quick clicks on the same row run one after the other, the second built from what the first left', async () => {
      const m = useStaff(props())
      const first = deferred()
      api.put.mockReturnValueOnce(first.promise)
      const a = m.togglePermission(10, 'waiter', true)
      const b = m.togglePermission(10, 'cook', true)
      await flush()
      expect(api.put).toHaveBeenCalledTimes(1) // the second waits for the first
      first.reject(fail(500, 'error', 'boom'))
      api.put.mockResolvedValueOnce({ permission: permission({ roleNames: ['manager', 'cook'] }) })
      await Promise.all([a, b])
      expect(api.put).toHaveBeenCalledTimes(2)
      // the failed click's role is not smuggled into the second request, which an optimistic write would have done
      expect(api.put.mock.calls[1]).toEqual(['/admin/api/permissions/10', { roleNames: ['manager', 'cook'] }])
      expect(m.permissions.value.find((p) => p.id === 10).roleNames).toEqual(['manager', 'cook'])
    })

    it('when the first of two quick clicks succeeds, the second builds on its answer instead of overwriting it', async () => {
      const m = useStaff(props())
      const first = deferred()
      api.put.mockReturnValueOnce(first.promise)
      const a = m.togglePermission(10, 'waiter', true)
      const b = m.togglePermission(10, 'cook', true)
      first.resolve({ permission: permission({ roleNames: ['manager', 'waiter'] }) })
      api.put.mockResolvedValueOnce({ permission: permission({ roleNames: ['manager', 'waiter', 'cook'] }) })
      await Promise.all([a, b])
      expect(api.put.mock.calls[1][1]).toEqual({ roleNames: ['manager', 'waiter', 'cook'] })
    })

    it('clicks on different rows do not wait for each other', async () => {
      const m = useStaff(props())
      api.put.mockReturnValue(new Promise(() => {}))
      m.togglePermission(10, 'waiter', true)
      m.togglePermission(11, 'waiter', true)
      await flush()
      expect(api.put).toHaveBeenCalledTimes(2)
    })

    it('turning on a name the row already holds sends the list unchanged, not a duplicate', async () => {
      const m = useStaff(props())
      api.put.mockResolvedValue({ permission: permission({ id: 11, roleNames: ['manager', 'ghost'] }) })
      await m.togglePermission(11, 'manager', true)
      expect(api.put).toHaveBeenCalledWith('/admin/api/permissions/11', { roleNames: ['manager', 'ghost'] })
    })

    it('a 409 or a 403 on a toggle leaves the row alone and toasts the server message once each', async () => {
      const m = useStaff(props())
      const row = m.permissions.value.find((p) => p.id === 10)
      const spy = vi.spyOn(globalThis, 'setTimeout')
      const toasts = () => spy.mock.calls.filter((c) => c[1] === 4000).length
      api.put.mockRejectedValueOnce(fail(409, 'conflict', 'Σύγκρουση'))
      expect(await m.togglePermission(10, 'waiter', true)).toEqual({ ok: false, fields: {}, message: 'Σύγκρουση' })
      expect(toast()).toBe('Σύγκρουση')
      expect(toasts()).toBe(1)
      api.put.mockRejectedValueOnce(fail(403, 'forbidden', 'Δεν έχετε πρόσβαση'))
      await m.togglePermission(10, 'waiter', true)
      expect(toast()).toBe('Δεν έχετε πρόσβαση')
      expect(toasts()).toBe(2)
      expect(m.permissions.value.find((p) => p.id === 10)).toBe(row)
      spy.mockRestore()
    })

    it('a 500 on a toggle raises exactly one toast', async () => {
      const m = useStaff(props())
      const spy = vi.spyOn(globalThis, 'setTimeout')
      api.put.mockRejectedValueOnce(fail(500, 'error', 'boom'))
      await m.togglePermission(10, 'waiter', true)
      expect(toast()).toBe('boom')
      expect(spy.mock.calls.filter((c) => c[1] === 4000)).toHaveLength(1)
      spy.mockRestore()
    })

    it('a 404 on a toggle keeps the row (nothing in the API deletes permission rows) and toasts', async () => {
      const m = useStaff(props())
      const row = m.permissions.value.find((p) => p.id === 10)
      api.put.mockRejectedValueOnce(fail(404, 'not_found', 'Δεν βρέθηκε'))
      expect((await m.togglePermission(10, 'waiter', true)).ok).toBe(false)
      expect(m.permissions.value.find((p) => p.id === 10)).toBe(row)
      expect(toast()).toBe('Δεν βρέθηκε')
    })

    it('an id that is not in the matrix makes no request', async () => {
      const m = useStaff(props())
      expect(await m.togglePermission(99, 'waiter', true)).toEqual({ ok: false })
      expect(api.put).not.toHaveBeenCalled()
    })
  })

  describe('role writes', () => {
    it('a create POSTs to /admin/api/roles and replaces the roles from the answer', async () => {
      const m = useStaff(props())
      const created = role({ id: 7, name: 'cook', label: 'Μάγειρας', reserved: false, peopleCount: 0 })
      api.post.mockResolvedValue({ role: created, roles: [...data().roles, created] })
      const result = await m.saveRole({ id: null, name: 'cook', label: 'Μάγειρας', minimumManHours: '' })
      expect(result).toEqual({ ok: true })
      expect(api.post).toHaveBeenCalledWith('/admin/api/roles', { name: 'cook', label: 'Μάγειρας', minimumManHours: null })
      expect(m.roles.value.map((r) => r.id)).toEqual([1, 2, 3, 7])
      expect(toast()).toBe(t('staff.toast.roleSaved', { name: 'Μάγειρας' }))
    })

    it('an update PUTs to /admin/api/roles/{id}, sends the name only when it changed, and takes the list from the answer', async () => {
      const m = useStaff(props())
      const updated = role({ id: 2, name: 'manager', label: 'Διευθυντής', reserved: false, peopleCount: 2, minimumManHours: 40 })
      api.put.mockResolvedValue({ role: updated, roles: [data().roles[0], updated, data().roles[2]] })
      await m.saveRole({ id: 2, name: 'manager', label: 'Διευθυντής', minimumManHours: '40' })
      expect(api.put).toHaveBeenCalledWith('/admin/api/roles/2', { label: 'Διευθυντής', minimumManHours: 40 })
      expect(m.roles.value.find((r) => r.id === 2).label).toBe('Διευθυντής')
      await m.saveRole({ id: 2, name: 'chief', label: 'Διευθυντής', minimumManHours: null })
      expect(api.put.mock.calls[1][1]).toEqual({ name: 'chief', label: 'Διευθυντής', minimumManHours: null })
    })

    it('a 422 and a 409 resolve {ok:false} without a toast and leave the roles as they were', async () => {
      const m = useStaff(props())
      const before = m.roles.value
      api.post.mockRejectedValueOnce(fail(422, 'validation', 'Μη έγκυρα στοιχεία', { name: 'Το όνομα χρησιμοποιείται ήδη' }))
      expect(await m.saveRole({ id: null, name: 'manager', label: 'X' })).toEqual({ ok: false, fields: { name: 'Το όνομα χρησιμοποιείται ήδη' }, message: 'Το όνομα χρησιμοποιείται ήδη' })
      api.put.mockRejectedValueOnce(fail(409, 'conflict', 'Το όνομα χρησιμοποιείται από τον κώδικα'))
      expect(await m.saveRole({ id: 1, name: 'x', label: 'W' })).toEqual({ ok: false, fields: {}, message: 'Το όνομα χρησιμοποιείται από τον κώδικα' })
      expect(toast()).toBe('')
      expect(m.roles.value).toBe(before)
    })

    it('an unexpected failure toasts', async () => {
      const m = useStaff(props())
      api.post.mockRejectedValue(fail(0, 'network', t('common.error.network')))
      expect((await m.saveRole({ id: null, name: 'cook', label: 'Μ' })).ok).toBe(false)
      expect(toast()).toBe(t('common.error.network'))
    })

    it('deleteRole replaces both roles and permissions from the answer', async () => {
      const m = useStaff(props())
      const keptRoles = [data().roles[0], data().roles[2]]
      const keptPermissions = [permission({ id: 10, roleNames: [] })]
      api.delete.mockResolvedValue({ roles: keptRoles, permissions: keptPermissions })
      const result = await m.deleteRole(2)
      expect(result).toEqual({ ok: true })
      expect(api.delete).toHaveBeenCalledWith('/admin/api/roles/2')
      expect(m.roles.value).toEqual(keptRoles)
      expect(m.permissions.value).toEqual(keptPermissions)
      expect(toast()).toBe(t('staff.toast.roleDeleted', { name: 'Manager' }))
    })

    it('deleting the role the people table is filtered on clears that filter', async () => {
      const m = useStaff(props())
      m.roleId.value = 2
      api.delete.mockResolvedValue({ roles: [data().roles[0]], permissions: [] })
      await m.deleteRole(2)
      expect(m.roleId.value).toBeNull()
    })

    it('a 409 on delete (role in use) resolves {ok:false, message}, no toast, nothing changes', async () => {
      const m = useStaff(props())
      const [roles, permissions] = [m.roles.value, m.permissions.value]
      api.delete.mockRejectedValue(fail(409, 'conflict', 'Ο ρόλος χρησιμοποιείται'))
      expect(await m.deleteRole(3)).toEqual({ ok: false, fields: {}, message: 'Ο ρόλος χρησιμοποιείται' })
      expect(m.roles.value).toBe(roles)
      expect(m.permissions.value).toBe(permissions)
      expect(toast()).toBe('')
    })

    it('a 404 on delete drops the role locally, and from the people holding it', async () => {
      const m = useStaff(props())
      api.delete.mockRejectedValue(fail(404, 'not_found', 'Ο ρόλος δεν βρέθηκε'))
      const result = await m.deleteRole(3)
      expect(result.ok).toBe(false)
      expect(m.roles.value.map((r) => r.id)).toEqual([1, 2])
      expect(m.people.value.find((p) => p.id === 3).roleIds).toEqual([])
      expect(toast()).toBe('Ο ρόλος δεν βρέθηκε')
    })
  })

  describe('role 404s', () => {
    it('a 404 on update drops the role locally, toasts, and clears the people filter on it', async () => {
      const m = useStaff(props())
      m.roleId.value = 3
      api.put.mockRejectedValue(fail(404, 'not_found', 'Ο ρόλος δεν βρέθηκε'))
      const result = await m.saveRole({ id: 3, name: 'waiter', label: 'Χ' })
      expect(result).toEqual({ ok: false, fields: {}, message: 'Ο ρόλος δεν βρέθηκε' })
      expect(m.roles.value.map((r) => r.id)).toEqual([1, 2])
      expect(m.roleId.value).toBeNull()
      expect(toast()).toBe('Ο ρόλος δεν βρέθηκε')
    })

    it('a dropped role also leaves the permission rows that still name it, so later toggles do not resend it', async () => {
      const m = useStaff(props())
      api.delete.mockRejectedValue(fail(404, 'not_found', 'Ο ρόλος δεν βρέθηκε'))
      await m.deleteRole(2) // manager
      expect(m.permissions.value.map((p) => p.roleNames)).toEqual([[], ['ghost']])
      api.put.mockResolvedValue({ permission: permission({ id: 11, roleNames: ['ghost', 'waiter'] }) })
      await m.togglePermission(11, 'waiter', true)
      expect(api.put).toHaveBeenCalledWith('/admin/api/permissions/11', { roleNames: ['ghost', 'waiter'] })
    })

    it('a 2xx with an unreadable body resolves {ok:false}, patches nothing and does not throw', async () => {
      const m = useStaff(props())
      const roles = m.roles.value
      api.post.mockResolvedValueOnce({})
      expect((await m.saveRole({ id: null, name: 'cook', label: 'Μ' })).ok).toBe(false)
      api.delete.mockResolvedValueOnce(null)
      expect((await m.deleteRole(2)).ok).toBe(false)
      expect(m.roles.value).toBe(roles)
    })
  })

  it('never refetches: no call is ever a GET', async () => {
    const m = useStaff(props())
    api.post.mockResolvedValue({ person: person({ id: 9, name: 'Ζ' }), summary: data().summary })
    api.put.mockResolvedValue({ person: person(), summary: data().summary, permission: permission() })
    api.delete.mockResolvedValue({ summary: data().summary, roles: data().roles, permissions: data().permissions })
    await m.savePerson({ id: null, name: 'Ζ' })
    await m.savePerson({ id: 1, name: 'Α' })
    await m.deletePerson(2)
    await m.togglePermission(10, 'waiter', true)
    await m.deleteRole(2)
    expect(api.get).not.toHaveBeenCalled()
  })
})
