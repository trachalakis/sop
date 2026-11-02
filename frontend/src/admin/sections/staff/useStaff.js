import { ref, computed } from 'vue'
import { api } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { errorMessage } from '../../lib/errors.js'
import { filterPeople, sortPeople, statusOf } from './staff.js'

const BASE = '/admin/api'
const WEBMASTER = 'webmaster'
// Refusals the drawer or panel renders itself. Anything else (network, 5xx) is unexpected and gets a toast.
const EXPECTED = new Set([401, 403, 404, 409, 422])
const PERSON_FIELDS = ['name', 'email', 'phone', 'notes', 'isActive', 'roleIds', 'pin', 'password']

function toId(value) {
  const n = Number(value)
  return value !== null && value !== undefined && value !== '' && Number.isInteger(n) && n > 0 ? n : null
}

const blank = (value) => value === null || value === undefined || value === ''

/** A numeric string becomes a number; anything else is passed on as it is, so the server can refuse it under its field. */
const numeric = (value) => (typeof value === 'string' && value.trim() !== '' && Number.isFinite(Number(value)) ? Number(value) : value)

/** Only the form's own fields: never the id, the blockers or the activity. A rate is never null (the server refuses it); a blank one is left out. */
export function personBody(form) {
  const body = {}
  for (const key of PERSON_FIELDS) {
    if (form[key] === undefined) continue
    // pin and password are empty-means-unchanged: a blank one is dropped so the server leaves the stored secret alone.
    if ((key === 'pin' || key === 'password') && blank(form[key])) continue
    body[key] = form[key]
  }
  if (!blank(form.hourlyRate)) body.hourlyRate = numeric(form.hourlyRate)
  return body
}

/** The name is an identifier the server guards, so an update only sends it when it changed. A blank target clears it (null). */
function roleBody(form, existing) {
  const body = {}
  if (form.name !== undefined && (!existing || form.name !== existing.name)) body.name = form.name
  if (form.label !== undefined) body.label = form.label
  if (form.minimumManHours !== undefined) body.minimumManHours = blank(form.minimumManHours) ? null : numeric(form.minimumManHours)
  return body
}

function withoutPerson(summary, person) {
  const state = statusOf(person)
  return {
    active: summary.active - (state === 'inactive' ? 0 : 1),
    onShift: summary.onShift - (state === 'onShift' ? 1 : 0),
    inactive: summary.inactive - (state === 'inactive' ? 1 : 0),
  }
}

/**
 * State and API calls for the Staff page. props = { data: {people, roles, permissions, summary}, selected, currentUserId, reservedRoles }.
 * Every write answers with the records it changed, so nothing here refetches: a failed write changes no local state, and a
 * successful one is patched in from its response.
 */
export function useStaff(props) {
  const people = ref(sortPeople(props.data.people))
  const roles = ref(props.data.roles)
  const permissions = ref(props.data.permissions)
  const summary = ref(props.data.summary)
  const url = useUrlState(['tab', 'person', 'role', 'q'])
  const { show } = useToast()

  if (url.person.value === null && toId(props.selected) !== null) url.person.value = String(props.selected)

  const status = ref('all')
  const creating = ref(false)
  // Bumped whenever the drawer is pointed somewhere else, so a create that finishes late can tell it is no longer the one on screen.
  let drawerEpoch = 0
  const inFlight = ref(0)
  const busy = computed(() => inFlight.value > 0)

  const tab = computed({ get: () => (url.tab.value === 'roles' ? 'roles' : 'people'), set: (v) => { url.tab.value = v === 'roles' ? 'roles' : null } })
  const personId = computed({
    get: () => toId(url.person.value),
    set: (v) => { drawerEpoch++; url.person.value = v === null ? null : String(v); if (v !== null) creating.value = false },
  })
  const roleId = computed({ get: () => toId(url.role.value), set: (v) => { url.role.value = blank(v) ? null : String(v) } })
  const q = computed({ get: () => url.q.value ?? '', set: (v) => { url.q.value = blank(v) ? null : String(v) } })

  const visiblePeople = computed(() => filterPeople(people.value, { status: status.value, roleId: roleId.value, q: q.value }))
  const currentPerson = computed(() => (personId.value === null ? null : people.value.find((p) => p.id === personId.value) || null))

  async function run(fn) {
    inFlight.value++
    try { return await fn() } finally { inFlight.value-- }
  }

  /**
   * What the drawer or panel gets back for a write that did not go through. Unexpected failures also toast, and so does any
   * refusal the caller says has nowhere else to be shown (`always`): a 404 closes the drawer, so it cannot render its own message.
   */
  function refusal(e, always = false) {
    if (always || !EXPECTED.has(e && e.status)) show(errorMessage(e))
    return { ok: false, fields: e && e.fields && typeof e.fields === 'object' ? e.fields : {}, message: errorMessage(e) }
  }

  /** The server answers a person write with the person only, so each role's headcount is recomputed from the people (the server counts exactly these rows). */
  function recount() {
    const counts = {}
    for (const p of people.value) for (const id of p.roleIds || []) counts[id] = (counts[id] || 0) + 1
    roles.value = roles.value.map((r) => ((counts[r.id] || 0) === r.peopleCount ? r : { ...r, peopleCount: counts[r.id] || 0 }))
  }

  /* ---- navigation ---- */

  function openPerson(id) {
    creating.value = false
    personId.value = id
  }

  function closePerson() {
    creating.value = false
    personId.value = null
  }

  function newPerson() {
    personId.value = null
    creating.value = true
  }

  /* ---- people ---- */

  /** The person is gone on the server (404): drop it here too, and let the header counts follow when the server gave none. */
  function dropPerson(id, serverSummary = null) {
    const gone = people.value.find((p) => p.id === id)
    people.value = people.value.filter((p) => p.id !== id)
    if (personId.value === id) closePerson()
    if (serverSummary) summary.value = serverSummary
    else if (gone) summary.value = withoutPerson(summary.value, gone)
    recount()
  }

  /** Resolves {ok: true} or {ok: false, fields, message}; never throws. A 422 or 409 leaves everything as it was. */
  async function savePerson(form) {
    const isNew = form.id === null || form.id === undefined
    const epoch = drawerEpoch
    let answer
    try {
      answer = await run(() => (isNew ? api.post(`${BASE}/staff`, personBody(form)) : api.put(`${BASE}/staff/${form.id}`, personBody(form))))
    } catch (e) {
      const gone = !isNew && e && e.status === 404
      if (gone) dropPerson(form.id)
      return refusal(e, gone)
    }
    if (!answer || !answer.person || !answer.summary) return refusal(null) // a 2xx we cannot read: report it, patch nothing
    people.value = sortPeople([...people.value.filter((p) => p.id !== answer.person.id), answer.person])
    summary.value = answer.summary
    recount()
    if (isNew && epoch === drawerEpoch) openPerson(answer.person.id) // not if the owner has since opened someone else
    show(t('staff.toast.saved', { name: answer.person.name }))
    return { ok: true }
  }

  async function deletePerson(id) {
    const victim = people.value.find((p) => p.id === id)
    let answer
    try {
      answer = await run(() => api.delete(`${BASE}/staff/${id}`))
    } catch (e) {
      const gone = e && e.status === 404
      if (gone) dropPerson(id)
      return refusal(e, gone)
    }
    dropPerson(id, (answer && answer.summary) || null)
    show(t('staff.toast.deleted', { name: victim ? victim.name : '' }))
    return { ok: true }
  }

  /* ---- permissions ---- */

  // The server stores the whole list a row is sent, so two writes to one row must not overlap: the second is built from
  // what the first left, once it has settled. Different rows are independent.
  const tails = new Map()
  function serialized(key, fn) {
    const next = (tails.get(key) || Promise.resolve()).then(fn)
    const tail = next.catch(() => {})
    tails.set(key, tail)
    tail.then(() => { if (tails.get(key) === tail) tails.delete(key) })
    return next
  }

  /**
   * Waits for the server before the switch moves (no optimistic write, so a refusal has nothing to undo). Sends the row's full
   * new list built from its own roleNames, ghosts included, because the server drops a name the list omits. Never sends webmaster.
   */
  function togglePermission(permissionId, roleName, on) {
    if (roleName === WEBMASTER || !permissions.value.some((p) => p.id === permissionId)) return Promise.resolve({ ok: false })
    return run(() => serialized(permissionId, async () => {
      const row = permissions.value.find((p) => p.id === permissionId)
      if (!row) return { ok: false }
      const held = row.roleNames.filter((name) => name !== WEBMASTER)
      const roleNames = on ? (held.includes(roleName) ? held : [...held, roleName]) : held.filter((name) => name !== roleName)
      try {
        const { permission } = await api.put(`${BASE}/permissions/${permissionId}`, { roleNames })
        permissions.value = permissions.value.map((p) => (p.id === permission.id ? permission : p))
        show(t('staff.toast.permission'))
        return { ok: true }
      } catch (e) {
        // A matrix cell has no field to show a message under, so every failure toasts. A 404 keeps the row (unlike a person or a
        // role): nothing in the API deletes a permission row, so it can only mean the table was edited by hand.
        return refusal(e, true)
      }
    }))
  }

  /* ---- roles ---- */

  function dropRole(id) {
    const name = (roles.value.find((r) => r.id === id) || {}).name
    roles.value = roles.value.filter((r) => r.id !== id)
    if (name !== undefined) {
      permissions.value = permissions.value.map((p) => (p.roleNames.includes(name) ? { ...p, roleNames: p.roleNames.filter((n) => n !== name) } : p))
    }
    people.value = people.value.map((p) => ((p.roleIds || []).includes(id) ? { ...p, roleIds: p.roleIds.filter((x) => x !== id) } : p))
    if (roleId.value === id) roleId.value = null
  }

  async function saveRole(form) {
    const isNew = form.id === null || form.id === undefined
    const existing = isNew ? null : roles.value.find((r) => r.id === form.id) || null
    let answer
    try {
      answer = await run(() => (isNew ? api.post(`${BASE}/roles`, roleBody(form, null)) : api.put(`${BASE}/roles/${form.id}`, roleBody(form, existing))))
    } catch (e) {
      const gone = !isNew && e && e.status === 404
      if (gone) dropRole(form.id)
      return refusal(e, gone)
    }
    if (!answer || !Array.isArray(answer.roles) || !answer.role) return refusal(null)
    roles.value = answer.roles
    show(t('staff.toast.roleSaved', { name: answer.role.label }))
    return { ok: true }
  }

  /** The answer carries the permissions too: a deleted role must also leave the matrix. */
  async function deleteRole(id) {
    const victim = roles.value.find((r) => r.id === id)
    let answer
    try {
      answer = await run(() => api.delete(`${BASE}/roles/${id}`))
    } catch (e) {
      const gone = e && e.status === 404
      if (gone) dropRole(id)
      return refusal(e, gone)
    }
    if (!answer || !Array.isArray(answer.roles) || !Array.isArray(answer.permissions)) return refusal(null)
    roles.value = answer.roles
    permissions.value = answer.permissions
    if (roleId.value === id) roleId.value = null
    show(t('staff.toast.roleDeleted', { name: victim ? victim.label : '' }))
    return { ok: true }
  }

  return {
    tab, personId, roleId, q, status, creating, people, roles, permissions, summary, busy,
    visiblePeople, currentPerson,
    openPerson, closePerson, newPerson, savePerson, deletePerson, togglePermission, saveRole, deleteRole,
  }
}
