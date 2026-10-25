import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import RolesPanel from './RolesPanel.vue'

const roles = [
  { id: 1, name: 'webmaster', label: 'Ιδιοκτήτης', minimumManHours: null, peopleCount: 1, reserved: true },
  { id: 2, name: 'waiter', label: 'Σερβιτόρος', minimumManHours: 25, peopleCount: 7, reserved: true },
  { id: 3, name: 'bar', label: 'Μπαρ', minimumManHours: 20, peopleCount: 0, reserved: false },
  { id: 4, name: 'warm_cuisine', label: 'Ζεστή κουζίνα', minimumManHours: null, peopleCount: 12, reserved: false },
]

function mountPanel(over = {}) {
  return mount(RolesPanel, { props: { roles, busy: false, ...over } })
}

const line = (w, id) => w.find(`[data-test="role-${id}"]`)
const form = (w) => w.find('[data-test="form"]')
const button = (w, name) => w.find(`[data-test="${name}"]`)

async function edit(w, id) {
  await w.find(`[data-test="edit-${id}"]`).trigger('click')
  return form(w)
}

describe('RolesPanel', () => {
  it('lists every role with its label, its code name and its person count through plural()', () => {
    const w = mountPanel()
    expect(w.findAll('[data-test^="role-"]').filter((l) => /^role-\d+$/.test(l.attributes('data-test')))).toHaveLength(4)
    expect(line(w, 2).find('[data-test="label"]').text()).toBe('Σερβιτόρος')
    expect(line(w, 2).find('[data-test="code"]').text()).toBe('waiter')
    expect(line(w, 1).find('[data-test="count"]').text()).toBe('1 άτομο')
    expect(line(w, 2).find('[data-test="count"]').text()).toBe('7 άτομα')
    expect(line(w, 3).find('[data-test="count"]').text()).toBe('0 άτομα')
  })

  it('reads a role with nobody differently from one with people, and a role with people and no grants like any other', () => {
    const w = mountPanel()
    expect(line(w, 3).classes()).toContain('is-zero')
    expect(line(w, 4).classes()).not.toContain('is-zero')
    expect(line(w, 4).find('[data-test="count"]').text()).toBe('12 άτομα')
    expect(line(w, 4).text()).not.toContain('Καμία άδεια') // the panel is not told what is granted; the matrix column says it
  })

  it('shows the four-point explainer of how roles work', () => {
    const w = mountPanel()
    expect(w.find('[data-test="how"] h2').text()).toBe('Πώς δουλεύουν οι ρόλοι')
    const points = w.findAll('[data-test="how"] p').map((p) => p.text())
    expect(points).toHaveLength(4)
    expect(points[1]).toBe('Ο webmaster βλέπει τα πάντα και δεν περιορίζεται.')
    expect(points[2]).toBe('Ό,τι δεν εμφανίζεται εδώ είναι κλειστό για όλους εκτός από τον webmaster.')
  })

  it('offers no switch: the design\'s manager PIN override card is not built', () => {
    expect(mountPanel().find('[role="switch"]').exists()).toBe(false)
  })

  it('NEWCHECK offers no switch at all (the override card is a switch)', () => {
    expect(mountPanel().find('[role="switch"]').exists()).toBe(false)
  })

  it('opens the form of one role at a time', async () => {
    const w = mountPanel()
    expect(form(w).exists()).toBe(false)
    await edit(w, 3)
    expect(w.findAll('[data-test="form"]')).toHaveLength(1)
    expect(line(w, 3).element.parentElement.contains(form(w).element)).toBe(true)
    await edit(w, 4)
    expect(w.findAll('[data-test="form"]')).toHaveLength(1)
    expect(line(w, 4).element.parentElement.contains(form(w).element)).toBe(true)
    expect(button(w, 'cancel').exists()).toBe(true)
    await button(w, 'cancel').trigger('click')
    expect(form(w).exists()).toBe(false)
  })

  it('fills the form with the role\'s own values', async () => {
    const w = mountPanel()
    await edit(w, 3)
    expect(w.find('[data-test="label-input"]').element.value).toBe('Μπαρ')
    expect(w.find('[data-test="name-input"]').element.value).toBe('bar')
    expect(w.find('[data-test="hours-input"]').element.value).toBe('20')
  })

  it('shows a reserved role\'s code name read-only with the reason, and offers no delete', async () => {
    const w = mountPanel()
    await edit(w, 2)
    const name = w.find('[data-test="name-input"]')
    expect(name.element.value).toBe('waiter')
    expect(name.attributes('readonly')).toBeDefined()
    expect(form(w).text()).toContain('Το όνομα χρησιμοποιείται από τον κώδικα και δεν αλλάζει')
    expect(button(w, 'delete').exists()).toBe(false)
    // its label and hours stay editable
    expect(w.find('[data-test="label-input"]').attributes('readonly')).toBeUndefined()
    expect(w.find('[data-test="hours-input"]').attributes('readonly')).toBeUndefined()
  })

  it('lets the name of a role that is not reserved be edited, with no reason shown', async () => {
    const w = mountPanel()
    await edit(w, 3)
    expect(w.find('[data-test="name-input"]').attributes('readonly')).toBeUndefined()
    expect(form(w).text()).not.toContain('δεν αλλάζει')
  })

  it('emits save with only that role\'s form when its label is edited', async () => {
    const w = mountPanel()
    await edit(w, 3)
    await w.find('[data-test="label-input"]').setValue('  Μπαρ & καφές ')
    await button(w, 'save').trigger('click')
    expect(w.emitted('save')).toEqual([[{ id: 3, name: 'bar', label: 'Μπαρ & καφές', minimumManHours: 20 }]])
    expect(w.emitted('delete')).toBeUndefined()
  })

  it('sends a reserved role\'s unchanged code name along with its edited hours', async () => {
    const w = mountPanel()
    await edit(w, 2)
    await w.find('[data-test="hours-input"]').setValue('30,5')
    await button(w, 'save').trigger('click')
    expect(w.emitted('save')).toEqual([[{ id: 2, name: 'waiter', label: 'Σερβιτόρος', minimumManHours: 30.5 }]])
  })

  it('sends a blank hours box as null, and leaves what is not a number for the server to refuse', async () => {
    const w = mountPanel()
    await edit(w, 3)
    await w.find('[data-test="hours-input"]').setValue('  ')
    await button(w, 'save').trigger('click')
    expect(w.emitted('save')[0][0].minimumManHours).toBeNull()
    await w.find('[data-test="hours-input"]').setValue('abc')
    await button(w, 'save').trigger('click')
    expect(w.emitted('save')[1][0].minimumManHours).toBe('abc')
  })

  it('also saves on Enter in a field', async () => {
    const w = mountPanel()
    await edit(w, 3)
    await w.find('[data-test="label-input"]').setValue('Μπαρ 2')
    await w.find('[data-test="label-input"]').trigger('keydown.enter')
    expect(w.emitted('save')).toHaveLength(1)
  })

  it('will not save a role without a label, and says what is missing', async () => {
    const w = mountPanel()
    await edit(w, 3)
    await w.find('[data-test="label-input"]').setValue('   ')
    expect(button(w, 'save').attributes('disabled')).toBeDefined()
    expect(form(w).text()).toContain('Λείπουν: Όνομα')
    await button(w, 'save').trigger('click')
    expect(w.emitted('save')).toBeUndefined()
  })

  it('reveals empty name, label and hours fields for a new role and emits save with id null', async () => {
    const w = mountPanel()
    expect(form(w).exists()).toBe(false)
    await button(w, 'add').trigger('click')
    expect(w.find('[data-test="name-input"]').element.value).toBe('')
    expect(w.find('[data-test="name-input"]').attributes('readonly')).toBeUndefined()
    expect(w.find('[data-test="label-input"]').element.value).toBe('')
    expect(w.find('[data-test="hours-input"]').element.value).toBe('')
    expect(button(w, 'save').attributes('disabled')).toBeDefined()
    expect(form(w).text()).toContain('Λείπουν: Κωδικό όνομα, Όνομα')
    expect(button(w, 'delete').exists()).toBe(false)

    await w.find('[data-test="name-input"]').setValue('sous_chef')
    await w.find('[data-test="label-input"]').setValue('Σου σεφ')
    await button(w, 'save').trigger('click')
    expect(w.emitted('save')).toEqual([[{ id: null, name: 'sous_chef', label: 'Σου σεφ', minimumManHours: null }]])
  })

  it('swaps an open edit for the new-role form and back', async () => {
    const w = mountPanel()
    await edit(w, 3)
    await button(w, 'add').trigger('click')
    expect(w.findAll('[data-test="form"]')).toHaveLength(1)
    expect(w.find('[data-test="name-input"]').element.value).toBe('')
    await edit(w, 4)
    expect(w.find('[data-test="name-input"]').element.value).toBe('warm_cuisine')
  })

  it('asks inline before deleting, and emits nothing until it is confirmed', async () => {
    const w = mountPanel()
    await edit(w, 3)
    await button(w, 'delete').trigger('click')
    expect(w.find('[role="alertdialog"]').text()).toContain('Διαγραφή του ρόλου Μπαρ;')
    expect(w.emitted('delete')).toBeUndefined()
    const keep = w.findAll('[role="alertdialog"] button').find((b) => b.text() === 'Διατήρηση')
    await keep.trigger('click')
    expect(w.find('[role="alertdialog"]').exists()).toBe(false)
    expect(w.emitted('delete')).toBeUndefined()
    await button(w, 'delete').trigger('click')
    await w.findAll('[role="alertdialog"] button').find((b) => b.text() === 'Διαγραφή').trigger('click')
    expect(w.emitted('delete')).toEqual([[3]])
    expect(w.emitted('save')).toBeUndefined()
  })

  it('still offers delete for a role that has people: the server owns that refusal', async () => {
    const w = mountPanel()
    await edit(w, 4)
    expect(button(w, 'delete').exists()).toBe(true)
    await button(w, 'delete').trigger('click')
    await w.findAll('[role="alertdialog"] button').find((b) => b.text() === 'Διαγραφή').trigger('click')
    expect(w.emitted('delete')).toEqual([[4]])
  })

  it('renders a refusal passed back, in the form it belongs to, as text', async () => {
    const w = mountPanel()
    await edit(w, 4)
    await button(w, 'delete').trigger('click')
    await w.findAll('[role="alertdialog"] button').find((b) => b.text() === 'Διαγραφή').trigger('click')
    await w.setProps({ refusal: 'Ο ρόλος έχει 12 άτομα <b>και</b> δεν διαγράφεται' })
    const alert = form(w).find('[role="alert"]')
    expect(alert.text()).toBe('Ο ρόλος έχει 12 άτομα <b>και</b> δεν διαγράφεται')
    expect(alert.find('b').exists()).toBe(false)
    expect(button(w, 'delete').exists()).toBe(true)
  })

  it('renders a field error under its field and the others in the alert', async () => {
    const w = mountPanel()
    await button(w, 'add').trigger('click')
    await w.find('[data-test="name-input"]').setValue('Bad Name')
    await w.find('[data-test="label-input"]').setValue('X')
    await button(w, 'save').trigger('click')
    await w.setProps({ fieldErrors: { name: 'Το όνομα δεν είναι έγκυρο', other: 'Κάτι άλλο' } })
    expect(w.find('[data-test="name-input"]').attributes('aria-invalid')).toBe('true')
    expect(form(w).text()).toContain('Το όνομα δεν είναι έγκυρο')
    expect(form(w).find('[role="alert"]').text()).toBe('Κάτι άλλο')
    // editing the box makes its old error stale
    await w.find('[data-test="name-input"]').setValue('good_name')
    expect(form(w).text()).not.toContain('Το όνομα δεν είναι έγκυρο')
  })

  it('does not show a refusal left over from an earlier attempt in a form that has not tried anything', async () => {
    const w = mountPanel({ refusal: 'Παλιά άρνηση' })
    await edit(w, 3)
    expect(form(w).text()).not.toContain('Παλιά άρνηση')
    expect(form(w).find('[role="alert"]').exists()).toBe(false)
  })

  it('closes the form when the save comes back as that role with the new values', async () => {
    const w = mountPanel()
    await edit(w, 3)
    await w.find('[data-test="label-input"]').setValue('Μπαρ 2')
    await button(w, 'save').trigger('click')
    expect(form(w).exists()).toBe(true) // waiting for the server
    await w.setProps({ roles: roles.map((r) => (r.id === 3 ? { ...r, label: 'Μπαρ 2' } : r)) })
    expect(form(w).exists()).toBe(false)
    expect(line(w, 3).find('[data-test="label"]').text()).toBe('Μπαρ 2')
  })

  it('keeps the form open when the roles change for some other reason while a save is out', async () => {
    const w = mountPanel()
    await edit(w, 3)
    await w.find('[data-test="label-input"]').setValue('Μπαρ 2')
    await button(w, 'save').trigger('click')
    await w.setProps({ roles: roles.map((r) => (r.id === 4 ? { ...r, peopleCount: 11 } : r)) })
    expect(form(w).exists()).toBe(true)
  })

  it('closes a new-role form when the role appears, and an edit form when its role is gone', async () => {
    const w = mountPanel()
    await button(w, 'add').trigger('click')
    await w.find('[data-test="name-input"]').setValue('sous_chef')
    await w.find('[data-test="label-input"]').setValue('Σου σεφ')
    await button(w, 'save').trigger('click')
    await w.setProps({ roles: [...roles, { id: 9, name: 'sous_chef', label: 'Σου σεφ', minimumManHours: null, peopleCount: 0, reserved: false }] })
    expect(form(w).exists()).toBe(false)
    expect(line(w, 9).exists()).toBe(true)

    await edit(w, 3)
    await w.setProps({ roles: roles.filter((r) => r.id !== 3) })
    expect(form(w).exists()).toBe(false)
  })

  it('keeps the draft when the roles are replaced by an unrelated update with the same values', async () => {
    const w = mountPanel()
    await edit(w, 3)
    await w.find('[data-test="label-input"]').setValue('Μπαρ 2')
    await w.setProps({ roles: roles.map((r) => ({ ...r })) })
    expect(w.find('[data-test="label-input"]').element.value).toBe('Μπαρ 2')
  })

  it('disables save and delete while a write is in flight', async () => {
    const w = mountPanel({ busy: true })
    await edit(w, 3)
    expect(button(w, 'save').attributes('disabled')).toBeDefined()
    expect(button(w, 'delete').attributes('disabled')).toBeDefined()
  })

  it('disables the delete confirmation while a write is in flight', async () => {
    const w = mountPanel()
    await edit(w, 3)
    await button(w, 'delete').trigger('click')
    await w.setProps({ busy: true })
    const buttons = w.findAll('[role="alertdialog"] button')
    expect(buttons).toHaveLength(2)
    for (const b of buttons) expect(b.attributes('disabled')).toBeDefined()
  })

  it('labels each edit button with its role so thirteen of them can be told apart', () => {
    const w = mountPanel()
    expect(w.find('[data-test="edit-3"]').attributes('aria-label')).toBe('Επεξεργασία ρόλου: Μπαρ')
  })

  it('carries no inline style, and renders a hostile label as text', () => {
    const w = mountPanel({ roles: [{ ...roles[2], label: '<img src=x onerror=alert(1)>' }] })
    expect(w.html()).not.toMatch(/\sstyle=/)
    expect(w.find('img').exists()).toBe(false)
    expect(line(w, 3).find('[data-test="label"]').text()).toBe('<img src=x onerror=alert(1)>')
  })
})
