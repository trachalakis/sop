import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import EditorDrawer from './EditorDrawer.vue'
import { useRota } from './useRota.js'
import { payload } from './fixtures.js'

// Opens a real editor over the fixture payload, so the cost and warnings are the composable's own.
function open(draftPatch = {}, { edit = null } = {}) {
  window.history.replaceState(null, '', '/admin/rota')
  const r = useRota(payload())
  if (edit) r.openEdit(edit)
  else r.openNew(2, 1020)
  r.setDraft(draftPatch)
  const w = mount(EditorDrawer, {
    props: { draft: r.draft.value, editor: r.editor.value, people: r.people.value, roles: r.roles.value, dayLabel: 'Δευτέρα 9 Νοεμβρίου', saving: false, refusal: '' },
  })
  return w
}
const warnings = (w) => w.find('.bo-rota-warnings').exists() ? w.find('.bo-rota-warnings').text() : ''

describe('EditorDrawer', () => {
  it('prices an assigned shift as hours x rate and warns of nothing for a matching role', () => {
    // 12:00-15:00, clear of her own 17:00-23:00 shift, so all three hours are paid.
    const w = open({ userId: 7, in: 720, out: 900 })
    expect(w.find('.bo-rota-cost').text()).toContain('3 πληρωμένες ώρες × €10,00')
    expect(w.find('.bo-rota-cost').text()).toContain('€30,00')
    expect(w.find('.bo-rota-warnings').exists()).toBe(false)
    expect(w.find('[data-test="save"]').attributes('disabled')).toBeUndefined()
  })

  it('warns when the person does not have the assigned role', () => {
    const w = open({ userId: 7, roleId: 3 })
    expect(warnings(w)).toContain('Ελένη Μαρινάκη δεν έχει τον ρόλο «Μπαρ»')
  })

  it('warns of a shift under an hour or over fourteen, and both block Save', () => {
    const short = open({ userId: 7, in: 1020, out: 1050 })
    expect(warnings(short)).toContain('Λιγότερο από μία ώρα')
    expect(short.find('[data-test="save"]').attributes('disabled')).toBeDefined()
    const w = open({ userId: 7, in: 720, out: 1620 })
    expect(warnings(w)).toContain('Περισσότερες από 14 ώρες')
    expect(w.find('[data-test="save"]').attributes('disabled')).toBeDefined()
  })

  it('says so when the person has no hourly rate', () => {
    const w = open({ userId: 8 })
    expect(w.find('.bo-rota-cost').text()).toContain('χωρίς ωρομίσθιο')
  })

  it('offers to-fill and the shift\'s inactive person, and asks to confirm before removing', async () => {
    const w = open({}, { edit: 2 })
    expect(w.findAll('.bo-rota-person').map((x) => x.text())).toContain('Προς συμπλήρωση')
    expect(w.findAll('.bo-rota-person').map((x) => x.text()).join('|')).not.toContain('Παύλος')
    const inactive = open({ userId: 9 }, { edit: 2 })
    expect(inactive.findAll('.bo-rota-person').map((x) => x.text()).join('|')).toContain('Παύλος Κρης')

    await w.find('[data-test="remove"]').trigger('click')
    expect(w.emitted('remove')).toBeUndefined()
    expect(w.text()).toContain('Να διαγραφεί αυτή η βάρδια από το πρόγραμμα;')
    await w.findAll('.bo-confirm .bo-btn--danger')[0].trigger('click')
    expect(w.emitted('remove')).toHaveLength(1)
  })

  it('keeps the saved shift\'s inactive person on offer after choosing someone else', () => {
    window.history.replaceState(null, '', '/admin/rota')
    const r = useRota(payload())
    r.openNew(3, 1020)
    r.setDraft({ userId: 8 }) // the draft names Νίκος now; the saved shift named Παύλος (inactive)
    const props = { draft: r.draft.value, editor: r.editor.value, people: r.people.value, roles: r.roles.value, dayLabel: 'x', saving: false, refusal: '' }
    expect(mount(EditorDrawer, { props }).findAll('.bo-rota-person').map((x) => x.text()).join('|')).not.toContain('Παύλος')
    expect(mount(EditorDrawer, { props: { ...props, savedUserId: 9 } }).findAll('.bo-rota-person').map((x) => x.text()).join('|')).toContain('Παύλος Κρης')
  })

  it('does not offer Remove on a new shift', () => {
    expect(open({ userId: 7 }).find('[data-test="remove"]').exists()).toBe(false)
  })

  it('steps the times by fifteen minutes and emits patches', async () => {
    const w = open({ userId: 7 })
    await w.find('[data-test="out-up"]').trigger('click')
    expect(w.emitted('patch')[0]).toEqual([{ out: 1335 }])
    await w.find('[data-test="in-down"]').trigger('click')
    expect(w.emitted('patch')[1]).toEqual([{ in: 1005 }])
  })

  it('shows a refusal beside Save', () => {
    const w = mount(EditorDrawer, {
      props: { draft: { id: null, userId: null, roleId: 2, in: 1020, out: 1320 }, editor: { person: null, role: null, warnings: [], cost: null, nextDay: false }, people: [], roles: [{ id: 2, label: 'Σερβιτόρος' }], dayLabel: 'x', saving: false, refusal: 'Πολύ μεγάλη βάρδια' },
    })
    expect(w.find('.bo-rota-footer-hint').text()).toBe('Πολύ μεγάλη βάρδια')
  })
})
