import { describe, it, expect, afterEach } from 'vitest'
import { mount } from '@vue/test-utils'
import PersonDrawer from './PersonDrawer.vue'

const roles = [
  { id: 1, name: 'owner', label: 'Ιδιοκτήτης', minimumManHours: 0, peopleCount: 1, reserved: true },
  { id: 2, name: 'waiter', label: 'Σερβιτόρος', minimumManHours: 0, peopleCount: 2, reserved: false },
  { id: 3, name: 'bar', label: 'Μπαρ', minimumManHours: 0, peopleCount: 1, reserved: false },
]

const maria = (over = {}) => ({
  id: 10, name: 'Μαρία Κ', email: 'maria@example.com', phone: '6940000001', hourlyRate: 7.5, notes: 'Μόνο πρωί', isActive: true, roleIds: [2],
  lastActive: { at: null, onShift: false }, blockers: { scans: 0, shifts: 0, orders: 0, tokens: 0 }, ...over,
})

let wrapper
function mountDrawer(over = {}) {
  wrapper = mount(PersonDrawer, {
    props: { person: maria(), roles, isSelf: false, busy: false, fieldErrors: {}, refusal: '', ...over },
    attachTo: document.body,
  })
  return wrapper
}
afterEach(() => { if (wrapper) wrapper.unmount(); wrapper = null })

const saved = (w) => w.emitted('save')

describe('PersonDrawer: managers are the owner\'s to appoint', () => {
  const withManager = [...roles, { id: 4, name: 'manager', label: 'Διαχειριστής', minimumManHours: 0, peopleCount: 1, reserved: true }]
  const manager = () => maria({ roleIds: [4, 2] })

  it('for the owner nothing is locked: a manager is edited and deleted, and the role is given like any other', async () => {
    const w = mountDrawer({ roles: withManager, person: manager(), canManageManagers: true })
    expect(w.find('[data-test="manager-locked"]').exists()).toBe(false)
    expect(w.find('[data-test="delete"]').exists()).toBe(true)
    expect(w.find('[data-test="save"]').attributes('disabled')).toBeUndefined()
    await w.find('[data-test="role-4"]').trigger('click')
    await w.find('[data-test="save"]').trigger('click')
    expect(saved(w)[0][0].roleIds).toEqual([2])
  })

  it('for anybody else another manager is read-only: a notice, no delete, no save', () => {
    const w = mountDrawer({ roles: withManager, person: manager(), canManageManagers: false })
    expect(w.find('[data-test="manager-locked"]').text()).toBe('Μόνο ο ιδιοκτήτης μπορεί να αλλάξει ή να διαγράψει έναν διαχειριστή')
    expect(w.find('[data-test="delete"]').exists()).toBe(false)
    expect(w.find('[data-test="save"]').attributes('disabled')).toBeDefined()
  })

  it('a manager still edits their own account, but cannot take the role off', async () => {
    const w = mountDrawer({ roles: withManager, person: manager(), canManageManagers: false, isSelf: true })
    expect(w.find('[data-test="manager-locked"]').exists()).toBe(false)
    expect(w.find('[data-test="role-4"]').attributes('disabled')).toBeDefined()
    await w.find('[data-test="role-4"]').trigger('click')
    await w.find('[data-test="save"]').trigger('click')
    expect(saved(w)[0][0].roleIds).toEqual([2, 4])
  })

  it('nobody but the owner can give the role: the chip is locked on a plain person and on a new one', async () => {
    for (const person of [maria(), null]) {
      const w = mountDrawer({ roles: withManager, person, canManageManagers: false })
      expect(w.find('[data-test="role-4"]').attributes('disabled')).toBeDefined()
      expect(w.find('[data-test="role-2"]').attributes('disabled')).toBeUndefined()
      expect(w.find('[data-test="manager-locked"]').exists()).toBe(false)
      w.unmount()
    }
    wrapper = null
  })
})

describe('PersonDrawer: an existing person', () => {
  it('opens with every field filled from the person', () => {
    const w = mountDrawer()
    expect(w.find('.bo-drawer__title').text()).toBe('Μαρία Κ')
    expect(w.find('[data-test="name"]').element.value).toBe('Μαρία Κ')
    expect(w.find('[data-test="email"]').element.value).toBe('maria@example.com')
    expect(w.find('[data-test="phone"]').element.value).toBe('6940000001')
    expect(w.find('[data-test="rate"]').element.value).toBe('7,50')
    expect(w.find('[data-test="notes"]').element.value).toBe('Μόνο πρωί')
    expect(w.find('[data-test="active"]').attributes('aria-checked')).toBe('true')
    expect(w.find('[data-test="pin"]').element.value).toBe('')
    expect(w.find('[data-test="pin"]').attributes('placeholder')).toBe('••••')
    expect(w.find('[data-test="role-2"]').attributes('aria-pressed')).toBe('true')
    expect(w.find('[data-test="role-3"]').attributes('aria-pressed')).toBe('false')
  })

  it('opens with null phone and notes as empty fields', () => {
    const w = mountDrawer({ person: maria({ phone: null, notes: null }) })
    expect(w.find('[data-test="phone"]').element.value).toBe('')
    expect(w.find('[data-test="notes"]').element.value).toBe('')
  })

  it('the role grid is multi-select, tracks aria-pressed, and counts the people in each role', async () => {
    const w = mountDrawer()
    expect(w.find('[data-test="role-1"]').text()).toContain('1 άτομο')
    expect(w.find('[data-test="role-2"]').text()).toContain('2 άτομα')
    expect(w.find('[data-test="role-2"]').text()).toContain('Σερβιτόρος')
    await w.find('[data-test="role-3"]').trigger('click')
    expect(w.find('[data-test="role-2"]').attributes('aria-pressed')).toBe('true')
    expect(w.find('[data-test="role-3"]').attributes('aria-pressed')).toBe('true')
    await w.find('[data-test="role-2"]').trigger('click')
    expect(w.find('[data-test="role-2"]').attributes('aria-pressed')).toBe('false')
    expect(w.find('[data-test="role-3"]').attributes('aria-pressed')).toBe('true')
    await w.find('[data-test="save"]').trigger('click')
    expect(saved(w)[0][0].roleIds).toEqual([3])
  })

  it('saves once with exactly the form fields, and no pin when none was generated', async () => {
    const w = mountDrawer({ person: maria({ roleIds: [3] }) })
    await w.find('[data-test="name"]').setValue('  Μαρία Κ.  ')
    await w.find('[data-test="phone"]').setValue('')
    await w.find('[data-test="rate"]').setValue('9,5')
    await w.find('[data-test="role-2"]').trigger('click') // picked after Μπαρ, sent in the order of the role list
    await w.find('[data-test="active"]').trigger('click')
    await w.find('[data-test="save"]').trigger('click')
    expect(saved(w)).toHaveLength(1)
    expect(saved(w)[0][0]).toEqual({
      id: 10, name: 'Μαρία Κ.', email: 'maria@example.com', phone: '', hourlyRate: 9.5, notes: 'Μόνο πρωί', isActive: false, roleIds: [2, 3],
    })
    expect('pin' in saved(w)[0][0]).toBe(false)
  })

  it('"Νέο PIN" puts four digits in the box, tells the owner to pass it on, and sends it with the save', async () => {
    const w = mountDrawer()
    expect(w.find('[data-test="pin-told"]').text()).toBe('')
    await w.find('[data-test="new-pin"]').trigger('click')
    const shown = w.find('[data-test="pin"]').element.value
    expect(shown).toMatch(/^[1-9]\d{3}$/)
    expect(w.find('[data-test="pin-told"]').text()).toBe('Πείτε το στον/στην Μαρία Κ — δεν εμφανίζεται ξανά')
    await w.find('[data-test="save"]').trigger('click')
    expect(saved(w)).toHaveLength(1)
    expect(saved(w)[0][0].pin).toBe(shown)
  })

  it('a new PIN is not sent again once the server has answered, but stays on screen to be read out', async () => {
    const w = mountDrawer()
    await w.find('[data-test="new-pin"]').trigger('click')
    const shown = w.find('[data-test="pin"]').element.value
    await w.find('[data-test="save"]').trigger('click')
    await w.setProps({ person: maria({ name: 'Μαρία Κ' }) }) // the saved person comes back as a new object
    expect(w.find('[data-test="pin"]').element.value).toBe(shown)
    await w.find('[data-test="save"]').trigger('click')
    expect(saved(w)).toHaveLength(2)
    expect(saved(w)[0][0].pin).toBe(shown)
    expect('pin' in saved(w)[1][0]).toBe(false)
  })

  it('a typed PIN is sent on save, and clearing the box omits the key again', async () => {
    const w = mountDrawer({ person: maria() })
    await w.find('[data-test="pin"]').setValue('12345')
    await w.find('[data-test="save"]').trigger('click')
    expect(saved(w)[0][0].pin).toBe('12345')

    await w.find('[data-test="pin"]').setValue('  ')
    await w.find('[data-test="save"]').trigger('click')
    expect('pin' in saved(w)[1][0]).toBe(false)
  })

  it('typing clears the told line, which belongs to generated PINs only', async () => {
    const w = mountDrawer({ person: maria() })
    await w.find('[data-test="new-pin"]').trigger('click')
    expect(w.find('[data-test="pin-told"]').text()).not.toBe('')
    await w.find('[data-test="pin"]').setValue('9876')
    expect(w.find('[data-test="pin-told"]').text()).toBe('')
  })

  it('the edit drawer hints that an empty box keeps the current PIN', () => {
    const w = mountDrawer({ person: maria() })
    expect(w.text()).toContain('αφήστε το κενό')
  })

  it('a typed password is sent on save; empty or cleared omits the key; a person switch clears it', async () => {
    const w = mountDrawer({ person: maria() })
    await w.find('[data-test="save"]').trigger('click')
    expect('password' in saved(w)[0][0]).toBe(false)

    await w.find('[data-test="password"]').setValue('καινούριος8')
    await w.find('[data-test="save"]').trigger('click')
    expect(saved(w)[1][0].password).toBe('καινούριος8')

    await w.find('[data-test="password"]').setValue('   ')
    await w.find('[data-test="save"]').trigger('click')
    expect('password' in saved(w)[2][0]).toBe(false)

    await w.find('[data-test="password"]').setValue('διαρροή123')
    await w.setProps({ person: { ...maria(), id: 99, name: 'Άλλος' } })
    expect(w.find('[data-test="password"]').element.value).toBe('')
  })

  it('a new person needs no password, and the field says it is optional', () => {
    const w = mountDrawer({ person: null })
    expect(w.text()).toContain('Κωδικός πρόσβασης')
    expect(w.text()).toContain('προαιρετικ')
  })

  it('shows the password as plain text so the admin can read what they set', () => {
    const w = mountDrawer({ person: maria() })
    expect(w.find('[data-test="password"]').attributes('type')).toBe('text')
  })

  it('typing a PIN satisfies the new-person checklist without generating', async () => {
    const w = mountDrawer({ person: null })
    await w.find('[data-test="name"]').setValue('Νέος')
    await w.find('[data-test="email"]').setValue('n@x.gr')
    expect(w.find('[data-test="save"]').attributes('disabled')).toBeDefined()
    await w.find('[data-test="pin"]').setValue('4321')
    expect(w.find('[data-test="save"]').attributes('disabled')).toBeUndefined()
    await w.find('[data-test="save"]').trigger('click')
    expect(saved(w)[0][0].pin).toBe('4321')
  })

  it('is not wiped by an unrelated change to the list: a new object with the same id and the same values leaves the draft and the pending PIN alone', async () => {
    const w = mountDrawer()
    await w.find('[data-test="name"]').setValue('Μαρία Κοκκίνου')
    await w.find('[data-test="role-3"]').trigger('click')
    await w.find('[data-test="new-pin"]').trigger('click')
    const shown = w.find('[data-test="pin"]').element.value
    await w.setProps({ person: maria() }) // e.g. somebody else was saved, or a filter changed: the list hands over a fresh object
    expect(w.find('[data-test="name"]').element.value).toBe('Μαρία Κοκκίνου')
    expect(w.find('[data-test="role-3"]').attributes('aria-pressed')).toBe('true')
    expect(w.find('[data-test="pin"]').element.value).toBe(shown)
    await w.find('[data-test="save"]').trigger('click')
    expect(saved(w)[0][0]).toMatchObject({ name: 'Μαρία Κοκκίνου', roleIds: [2, 3], pin: shown })
  })

  it('a refused save keeps the generated PIN pending for the retry', async () => {
    const w = mountDrawer()
    await w.find('[data-test="new-pin"]').trigger('click')
    const shown = w.find('[data-test="pin"]').element.value
    await w.find('[data-test="save"]').trigger('click')
    await w.setProps({ fieldErrors: { email: 'Δώστε μια έγκυρη διεύθυνση email' } })
    await w.find('[data-test="save"]').trigger('click')
    expect(saved(w)).toHaveLength(2)
    expect(saved(w)[1][0].pin).toBe(shown)
  })

  it('shows the digits of a PIN only for the person it was made for', async () => {
    const w = mountDrawer()
    await w.find('[data-test="new-pin"]').trigger('click')
    await w.setProps({ person: maria({ id: 11, name: 'Νίκος' }) })
    expect(w.find('[data-test="pin"]').element.value).toBe('')
    expect(w.find('[data-test="pin"]').attributes('placeholder')).toBe('••••')
    expect(w.find('[data-test="pin-told"]').text()).toBe('')
  })

  it('never renders a stored PIN: the box shows the mask, whatever the person carries', () => {
    const w = mountDrawer({ person: maria({ pin: '4821', password: '$2y$10$abc' }) })
    expect(w.find('[data-test="pin"]').element.value).toBe('')
    expect(w.find('[data-test="pin"]').attributes('placeholder')).toBe('••••')
    expect(w.text()).not.toContain('4821')
  })

  it('cannot clear the hourly rate: a blank box is put back on leaving it, and a save with it blank keeps the saved rate', async () => {
    const w = mountDrawer()
    const rate = w.find('[data-test="rate"]')
    await rate.setValue('')
    await rate.trigger('change')
    expect(rate.element.value).toBe('7,50')
    await rate.setValue('   ')
    await w.find('[data-test="save"]').trigger('click')
    expect(saved(w)[0][0].hourlyRate).toBe(7.5)
    expect(w.find('#staff-rate-hint').text()).toBe('Δεν μπορεί να αδειάσει — γράψτε 0 αν δεν πληρώνεται')
  })

  it('sends a rate it cannot read as the text typed, so the server can refuse it under the field', async () => {
    const w = mountDrawer()
    await w.find('[data-test="rate"]').setValue('δώδεκα')
    await w.find('[data-test="save"]').trigger('click')
    expect(saved(w)[0][0].hourlyRate).toBe('δώδεκα')
  })

  it('renders a server refusal under its own field, tied to the input with aria-describedby', async () => {
    const w = mountDrawer({ fieldErrors: { email: 'Δώστε μια έγκυρη διεύθυνση email', hourlyRate: 'Το ωρομίσθιο πρέπει να είναι αριθμός' } })
    const email = w.find('[data-test="email"]')
    const hint = w.find('#staff-email-hint')
    expect(hint.text()).toBe('Δώστε μια έγκυρη διεύθυνση email')
    expect(email.attributes('aria-describedby')).toBe('staff-email-hint')
    expect(email.attributes('aria-invalid')).toBe('true')
    expect(w.find('[data-test="rate"]').attributes('aria-describedby')).toBe('staff-rate-hint')
    expect(w.find('#staff-rate-hint').text()).toBe('Το ωρομίσθιο πρέπει να είναι αριθμός')
    expect(w.find('[data-test="name"]').attributes('aria-invalid')).toBe('false')
    expect(w.find('#staff-name-hint').exists()).toBe(false)
  })

  it('drops a field error as soon as that field is edited, and shows it again for a new answer', async () => {
    const w = mountDrawer({ fieldErrors: { email: 'Δώστε μια έγκυρη διεύθυνση email' } })
    await w.find('[data-test="email"]').setValue('maria@example.org')
    expect(w.find('#staff-email-hint').text()).toBe('Αυτό είναι το όνομα χρήστη για τη σύνδεση')
    expect(w.find('[data-test="email"]').attributes('aria-invalid')).toBe('false')
    await w.setProps({ fieldErrors: { email: 'Αυτό το email χρησιμοποιείται ήδη' } })
    expect(w.find('#staff-email-hint').text()).toBe('Αυτό το email χρησιμοποιείται ήδη')
  })

  it('ties the Save button to the hint that says what is missing', async () => {
    const w = mountDrawer({ person: null })
    const hint = w.find('[data-test="hint"]')
    expect(hint.attributes('id')).toBeTruthy()
    expect(w.find('[data-test="save"]').attributes('aria-describedby')).toBe(hint.attributes('id'))
    await w.find('[data-test="name"]').setValue('Νίκος')
    await w.find('[data-test="email"]').setValue('n@example.com')
    await w.find('[data-test="new-pin"]').trigger('click')
    expect(w.find('[data-test="save"]').attributes('aria-describedby')).toBeUndefined()
  })

  it('keeps the PIN announcement region in the page from the start, so filling it is announced', async () => {
    const w = mountDrawer()
    const region = w.find('[data-test="pin-told"]')
    expect(region.attributes('role')).toBe('status')
    await w.find('[data-test="new-pin"]').trigger('click')
    expect(w.find('[data-test="pin-told"]').element).toBe(region.element)
    expect(region.text()).toContain('Μαρία Κ')
  })

  it('shows a refusal with no field (and an error for a field the form has no box for) as an alert', () => {
    const w = mountDrawer({ refusal: 'Το άτομο είναι ο τελευταίος ενεργός ιδιοκτήτης', fieldErrors: { isActive: 'Η κατάσταση πρέπει να είναι ναι ή όχι' } })
    const alert = w.find('[data-test="refusal"]')
    expect(alert.attributes('role')).toBe('alert')
    expect(alert.text()).toContain('Το άτομο είναι ο τελευταίος ενεργός ιδιοκτήτης')
    expect(alert.text()).toContain('Η κατάσταση πρέπει να είναι ναι ή όχι')
    expect(mountDrawer().find('[data-test="refusal"]').exists()).toBe(false)
  })

  it('asks inline before deleting, with the spec wording, and emits delete only when confirmed', async () => {
    const w = mountDrawer()
    expect(w.find('[role="alertdialog"]').exists()).toBe(false)
    await w.find('[data-test="delete"]').trigger('click')
    expect(w.find('[role="alertdialog"] .bo-confirm__title').text()).toBe('Διαγραφή Μαρία Κ; Οι πωλήσεις του/της μένουν στις αναφορές.')
    expect(w.emitted('delete')).toBeUndefined()
    const [confirm, keep] = w.findAll('.bo-confirm__actions button')
    expect(confirm.text()).toBe('Διαγραφή')
    expect(keep.text()).toBe('Διατήρηση')
    await keep.trigger('click')
    expect(w.find('[role="alertdialog"]').exists()).toBe(false)
    expect(w.emitted('delete')).toBeUndefined()
    await w.find('[data-test="delete"]').trigger('click')
    await w.find('.bo-confirm__actions button').trigger('click')
    expect(w.emitted('delete')).toEqual([[10]])
  })

  it('takes the delete question away when the server answers with a refusal', async () => {
    const w = mountDrawer()
    await w.find('[data-test="delete"]').trigger('click')
    expect(w.find('[role="alertdialog"]').exists()).toBe(true)
    await w.setProps({ refusal: 'Το άτομο έχει ιστορικό και δεν διαγράφεται' })
    expect(w.find('[role="alertdialog"]').exists()).toBe(false)
    expect(w.find('[data-test="refusal"]').text()).toContain('ιστορικό')
  })

  it('for the signed-in person hides Διαγραφή, disables the active switch, and says why', () => {
    const w = mountDrawer({ isSelf: true })
    expect(w.find('[data-test="delete"]').exists()).toBe(false)
    expect(w.find('[data-test="active"]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="self-hint"]').text()).toBe('Δεν μπορείτε να απενεργοποιήσετε ή να διαγράψετε τον εαυτό σας')
    expect(mountDrawer({ isSelf: false }).find('[data-test="self-hint"]').exists()).toBe(false)
    expect(mountDrawer({ isSelf: false }).find('[data-test="active"]').attributes('disabled')).toBeUndefined()
  })

  it('disables save and delete while a write is in flight', () => {
    const w = mountDrawer({ busy: true })
    expect(w.find('[data-test="save"]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="delete"]').attributes('disabled')).toBeDefined()
  })

  it('keeps Αποθήκευση off for an existing person whose name has been blanked, and says what is missing', async () => {
    const w = mountDrawer()
    expect(w.find('[data-test="save"]').attributes('disabled')).toBeUndefined()
    await w.find('[data-test="name"]').setValue('   ')
    expect(w.find('[data-test="save"]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="hint"]').text()).toBe('Λείπουν: Όνομα')
  })

  it('does not require an email of an existing person (legacy rows have none and must stay editable)', async () => {
    const w = mountDrawer({ person: maria({ email: '' }) })
    expect(w.find('[data-test="save"]').attributes('disabled')).toBeUndefined()
    await w.find('[data-test="save"]').trigger('click')
    expect(saved(w)[0][0].email).toBe('')
  })

  it('subtitles the drawer with the roles and the last shift, reading an inactive forgotten clock-out as a date', () => {
    const live = mountDrawer({ person: maria({ lastActive: { at: '2026-10-24T10:00:00+03:00', onShift: true } }) })
    expect(live.find('.bo-drawer__kicker').text()).toBe('Σερβιτόρος · Στη βάρδια')
    live.unmount()
    const never = mountDrawer()
    expect(never.find('.bo-drawer__kicker').text()).toBe('Σερβιτόρος · δεν έχει χτυπήσει κάρτα')
    never.unmount()
    const stale = mountDrawer({ person: maria({ isActive: false, lastActive: { at: '2024-03-01T22:00:00+02:00', onShift: true } }) })
    expect(stale.find('.bo-drawer__kicker').text()).not.toContain('Στη βάρδια')
    expect(stale.find('.bo-drawer__kicker').text()).toContain('τελευταία βάρδια')
  })

  it('is a form: editing changes nothing outside until save, closing emits close alone, and a new answer from the server replaces the edits', async () => {
    const w = mountDrawer()
    await w.find('[data-test="name"]').setValue('Άλλο όνομα')
    expect(w.find('.bo-drawer__title').text()).toBe('Άλλο όνομα')
    await w.find('[data-test="close"]').trigger('click')
    expect(w.emitted('close')).toHaveLength(1)
    expect(saved(w)).toBeUndefined()
    expect(w.emitted('delete')).toBeUndefined()
    await w.setProps({ person: maria({ name: 'Μαρία Κ', phone: '6999999999' }) })
    expect(w.find('[data-test="name"]').element.value).toBe('Μαρία Κ')
    expect(w.find('[data-test="phone"]').element.value).toBe('6999999999')
  })

  it('closes from the header button too', async () => {
    const w = mountDrawer()
    await w.find('.bo-drawer__header button').trigger('click')
    expect(w.emitted('close')).toHaveLength(1)
  })
})

describe('PersonDrawer: a new person', () => {
  it('is titled as new, has no delete, and opens with no roles and active on', () => {
    const w = mountDrawer({ person: null })
    expect(w.find('.bo-drawer__title').text()).toBe('Νέο άτομο')
    expect(w.find('[data-test="delete"]').exists()).toBe(false)
    expect(w.find('[data-test="name"]').element.value).toBe('')
    expect(w.find('[data-test="pin"]').element.value).toBe('')
    expect(w.find('[data-test="pin"]').attributes('placeholder')).toBe('••••')
    expect(w.find('[data-test="active"]').attributes('aria-checked')).toBe('true')
    expect(w.findAll('[aria-pressed="true"]')).toHaveLength(0)
  })

  it('keeps Αποθήκευση disabled until name, email and PIN are all filled, and names what is missing', async () => {
    const w = mountDrawer({ person: null })
    const save = () => w.find('[data-test="save"]').attributes('disabled')
    const hint = () => w.find('[data-test="hint"]').text()
    expect(save()).toBeDefined()
    expect(hint()).toBe('Λείπουν: Όνομα, Email, PIN')
    await w.find('[data-test="name"]').setValue('Νίκος')
    expect(save()).toBeDefined()
    expect(hint()).toBe('Λείπουν: Email, PIN')
    await w.find('[data-test="email"]').setValue('nikos@example.com')
    expect(save()).toBeDefined()
    expect(hint()).toBe('Λείπουν: PIN')
    await w.find('[data-test="new-pin"]').trigger('click')
    expect(save()).toBeUndefined()
    expect(hint()).toBe('')
  })

  it('counts a name or email of spaces as not filled, but does not judge the email', async () => {
    const w = mountDrawer({ person: null })
    await w.find('[data-test="new-pin"]').trigger('click')
    await w.find('[data-test="name"]').setValue('   ')
    await w.find('[data-test="email"]').setValue('nikos@example.com')
    expect(w.find('[data-test="save"]').attributes('disabled')).toBeDefined()
    await w.find('[data-test="name"]').setValue('Νίκος')
    await w.find('[data-test="email"]').setValue('   ')
    expect(w.find('[data-test="save"]').attributes('disabled')).toBeDefined()
    await w.find('[data-test="email"]').setValue('όχι-email')
    expect(w.find('[data-test="save"]').attributes('disabled')).toBeUndefined()
  })

  it('saves a person with no id, the PIN, and a blank rate left out of the payload (never \'\' or null: the server refuses a non-number)', async () => {
    const w = mountDrawer({ person: null })
    await w.find('[data-test="name"]').setValue(' Νίκος ')
    await w.find('[data-test="email"]').setValue(' nikos@example.com ')
    await w.find('[data-test="role-3"]').trigger('click')
    await w.find('[data-test="new-pin"]').trigger('click')
    const pin = w.find('[data-test="pin"]').element.value
    await w.find('[data-test="save"]').trigger('click')
    expect(saved(w)).toHaveLength(1)
    expect(saved(w)[0][0]).toEqual({
      id: null, name: 'Νίκος', email: 'nikos@example.com', phone: '', notes: '', isActive: true, roleIds: [3], pin,
    })
    expect(Object.hasOwn(saved(w)[0][0], 'hourlyRate')).toBe(false)
  })

  it('a person saved with no rate and a blank box still omits the key', async () => {
    const w = mountDrawer({ person: maria({ hourlyRate: null }) })
    expect(w.find('[data-test="rate"]').element.value).toBe('')
    await w.find('[data-test="save"]').trigger('click')
    expect(Object.hasOwn(saved(w)[0][0], 'hourlyRate')).toBe(false)
  })

  it('a rate typed into a new person\'s box is sent as a number', async () => {
    const w = mountDrawer({ person: null })
    await w.find('[data-test="name"]').setValue('Νίκος')
    await w.find('[data-test="email"]').setValue('nikos@example.com')
    await w.find('[data-test="new-pin"]').trigger('click')
    await w.find('[data-test="rate"]').setValue('8,5')
    await w.find('[data-test="save"]').trigger('click')
    expect(saved(w)[0][0].hourlyRate).toBe(8.5)
  })

  it('closing a new person emits close and nothing else: nothing was written, so there is nothing to delete', async () => {
    const w = mountDrawer({ person: null })
    await w.find('[data-test="name"]').setValue('Νίκος')
    await w.find('[data-test="close"]').trigger('click')
    expect(w.emitted('close')).toHaveLength(1)
    expect(w.emitted('delete')).toBeUndefined()
    expect(saved(w)).toBeUndefined()
  })

  it('once the person is created the drawer keeps showing the PIN that was made, and gains a delete', async () => {
    const w = mountDrawer({ person: null })
    await w.find('[data-test="name"]').setValue('Νίκος')
    await w.find('[data-test="email"]').setValue('nikos@example.com')
    await w.find('[data-test="new-pin"]').trigger('click')
    const pin = w.find('[data-test="pin"]').element.value
    await w.setProps({ person: maria({ id: 12, name: 'Νίκος', email: 'nikos@example.com', roleIds: [] }) })
    expect(w.find('[data-test="pin"]').element.value).toBe(pin)
    expect(w.find('[data-test="pin-told"]').text()).toContain('Νίκος')
    expect(w.find('[data-test="delete"]').exists()).toBe(true)
    await w.find('[data-test="save"]').trigger('click')
    expect('pin' in saved(w)[0][0]).toBe(false)
  })
})
