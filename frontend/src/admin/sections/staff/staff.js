import { t } from '../../lib/i18n.js'
import { normalize } from '../../lib/text.js'

/** Up to two uppercase initials (two words give two letters, accents dropped); "?" when the name has no letter or digit to take one from. */
export function initials(name) {
  const letters = String(name ?? '')
    .split(/\s+/)
    .map((word) => word.replace(/^[^\p{L}\p{N}]+/u, ''))
    .filter(Boolean)
    .slice(0, 2)
    .map((word) => Array.from(word)[0].toLocaleUpperCase('el'))
  return letters.length ? letters.join('') : '?'
}

// Highest rank wins, so the colour depends on which roles a person holds and never on the order they are listed in.
const TONE_RANK = { owner: 3, manager: 2, floor: 1, kitchen: 0 }

function toneOfRole(name) {
  const role = String(name ?? '')
  if (role === 'webmaster') return 'owner'
  if (role.includes('manager')) return 'manager'
  if (role.includes('waiter')) return 'floor'
  return 'kitchen'
}

/** The avatar colour for the roles a person holds: owner, manager, floor, or kitchen for everything else (and for no role). */
export function avatarTone(roleNames) {
  return (roleNames || []).map(toneOfRole).reduce((best, tone) => (TONE_RANK[tone] > TONE_RANK[best] ? tone : best), 'kitchen')
}

/**
 * Inactive is tested first. `lastActive.onShift` is the time clock taken literally (a latest scan with no check-out),
 * so an inactive person with a forgotten clock-out reports onShift: true; they must still read as inactive.
 */
export function statusOf(person) {
  if (!person.isActive) return 'inactive'
  if (person.lastActive && person.lastActive.onShift) return 'onShift'
  return 'active'
}

const pad = (n) => String(n).padStart(2, '0')
const dayAndMonth = new Intl.DateTimeFormat('el', { day: 'numeric', month: 'short' })
const dayMonthYear = new Intl.DateTimeFormat('el', { day: 'numeric', month: 'short', year: 'numeric' })

const sameDay = (a, b) => a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate()

/**
 * When a person last clocked in, as one short phrase. "Today" is the browser's local calendar day, compared by date and not by
 * order, so a scan a few minutes ahead of this browser's clock is still today. A future day or an earlier one shows its date
 * (with the year once it is not this year). A value that is not a date renders as blank: "never" would claim something
 * we do not know, and "Invalid Date" must not reach the screen.
 */
export function lastActiveText(at, onShift, now = new Date()) {
  if (onShift) return t('staff.last.onShift')
  if (at === null || at === undefined) return t('staff.last.never')
  const date = new Date(at)
  if (typeof at === 'object' || Number.isNaN(date.getTime())) return ''
  if (sameDay(date, now)) return t('staff.last.today', { time: `${pad(date.getHours())}:${pad(date.getMinutes())}` })
  return (date.getFullYear() === now.getFullYear() ? dayAndMonth : dayMonthYear).format(date)
}

/**
 * People for the table. status: 'all' is every active person (on shift or not), 'onShift' those on shift, 'inactive' the rest;
 * roleId is a number, or the string a <select> gives, and empty means every role; q matches name or email ignoring accents and case.
 */
export function filterPeople(people, { status = 'all', roleId = null, q = '' } = {}) {
  const needle = normalize(q)
  const role = roleId === null || roleId === undefined || roleId === '' ? null : Number(roleId)
  return people.filter((p) => {
    const state = statusOf(p)
    if (status === 'inactive' ? state !== 'inactive' : state === 'inactive') return false
    if (status === 'onShift' && state !== 'onShift') return false
    if (role !== null && !(p.roleIds || []).includes(role)) return false
    return needle === '' || normalize(p.name).includes(needle) || normalize(p.email).includes(needle)
  })
}

/** Active people first, then by name in Greek order. Returns a new array. */
export function sortPeople(people) {
  return [...people].sort((a, b) => (b.isActive - a.isActive) || String(a.name).localeCompare(String(b.name), 'el'))
}

/** A four-digit PIN, 1000 to 9999, so it never starts with a zero. `random` returns [0, 1) and is injectable for tests. */
export function generatePin(random = Math.random) {
  return String(Math.min(9999, 1000 + Math.floor(random() * 9000)))
}

/** The header line: active, on-shift and inactive counts from the server's {active, onShift, inactive}. */
export function summaryText(summary) {
  return t('staff.summary', { a: Number(summary.active) || 0, s: Number(summary.onShift) || 0, i: Number(summary.inactive) || 0 })
}

/** An hourly rate as the table and form show it: two decimals and a comma. Blank when there is no rate (null, empty, not a number). */
export function rateText(rate) {
  if (rate === null || rate === undefined || String(rate).trim() === '') return ''
  const n = Number(rate)
  return Number.isFinite(n) ? n.toFixed(2).replace('.', ',') : ''
}

/** The catalog's group names, in display order (PermissionCatalog::groups()). The last one is where a path the catalog does not know goes. */
export const PERMISSION_GROUPS = ['Εφαρμογές', 'Διαχείριση', 'Άλλα']
const OTHER_GROUP = PERMISSION_GROUPS[PERMISSION_GROUPS.length - 1]

/**
 * Permission rows grouped for the matrix: [{name, rows}] in catalog order, a group that has no rows left out, rows in the order given.
 * A row with no group goes under the last one and one with no label is labelled by its path, so a path added by a new feature shows up.
 * A group the catalog has never heard of is kept, between the known ones and the last.
 */
export function groupPermissions(permissions) {
  const byGroup = new Map()
  for (const row of permissions || []) {
    const name = row.group ? String(row.group) : OTHER_GROUP
    if (!byGroup.has(name)) byGroup.set(name, [])
    byGroup.get(name).push({ ...row, label: row.label ? String(row.label) : String(row.path ?? ''), description: row.description || '', roleNames: row.roleNames || [] })
  }
  const known = PERMISSION_GROUPS.slice(0, -1)
  const extra = [...byGroup.keys()].filter((name) => !PERMISSION_GROUPS.includes(name))
  return [...known, ...extra, OTHER_GROUP].filter((name) => byGroup.has(name)).map((name) => ({ name, rows: byGroup.get(name) }))
}
