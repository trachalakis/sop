import { describe, it, expect } from 'vitest'
import { initials, avatarTone, statusOf, lastActiveText, filterPeople, sortPeople, generatePin, summaryText, rateText, groupPermissions } from './staff.js'
import { personBody } from './useStaff.js'
import el from '../../messages/el.js'

const person = (over = {}) => ({
  id: 1, name: 'Μαρία Κ.', email: 'maria@example.com', phone: '', hourlyRate: 7.5, notes: '', isActive: true,
  roleIds: [10], lastActive: { at: null, onShift: false }, blockers: { scans: 0, shifts: 0, orders: 0, tokens: 0 }, ...over,
})

describe('initials', () => {
  it('takes up to two uppercase initials, without accents', () => {
    expect(initials('Μαρία Κ.')).toBe('ΜΚ')
    expect(initials('Άννα Μαρία Παπαδοπούλου')).toBe('ΑΜ')
    expect(initials('giannis')).toBe('G')
  })
  it('gives a question mark for a blank, missing or punctuation-only name', () => {
    expect(initials('  ')).toBe('?')
    expect(initials('')).toBe('?')
    expect(initials(null)).toBe('?')
    expect(initials('- .')).toBe('?')
  })
  it('skips leading punctuation and extra whitespace', () => {
    expect(initials('  (Νίκος)   Δ.  ')).toBe('ΝΔ')
  })
})

describe('avatarTone', () => {
  it('maps the four branches', () => {
    expect(avatarTone(['webmaster'])).toBe('owner')
    expect(avatarTone(['bar_manager'])).toBe('manager')
    expect(avatarTone(['waiter'])).toBe('floor')
    expect(avatarTone(['warm_cuisine'])).toBe('kitchen')
  })
  it('gives kitchen to nobody-in-particular: no roles, or roles that match nothing', () => {
    expect(avatarTone([])).toBe('kitchen')
    expect(avatarTone(undefined)).toBe('kitchen')
    expect(avatarTone(['employee', 'terminal', 'cleaning'])).toBe('kitchen')
  })
  it('matches the live role names that contain another word', () => {
    expect(avatarTone(['assistant_waiter'])).toBe('floor')
    expect(avatarTone(['shopping_lists_manager'])).toBe('manager')
    expect(avatarTone(['reservations_manager'])).toBe('manager')
    expect(avatarTone(['bar_assistant'])).toBe('kitchen')
  })
  it('resolves several roles by rank, so the order they are listed in never changes the colour', () => {
    expect(avatarTone(['waiter', 'bar_manager'])).toBe('manager')
    expect(avatarTone(['bar_manager', 'waiter'])).toBe('manager')
    expect(avatarTone(['cleaning', 'waiter'])).toBe('floor')
    expect(avatarTone(['waiter', 'cleaning'])).toBe('floor')
    expect(avatarTone(['waiter', 'webmaster', 'bar_manager'])).toBe('owner')
    expect(avatarTone(['employee', 'webmaster'])).toBe('owner')
  })
})

describe('statusOf', () => {
  it('reads the three states', () => {
    expect(statusOf(person())).toBe('active')
    expect(statusOf(person({ lastActive: { at: '2026-10-24T08:00:00+03:00', onShift: true } }))).toBe('onShift')
    expect(statusOf(person({ isActive: false }))).toBe('inactive')
  })
  it('tests inactive first: a forgotten clock-out never makes an inactive person show as on shift', () => {
    expect(statusOf(person({ isActive: false, lastActive: { at: '2024-03-02T22:00:00+02:00', onShift: true } }))).toBe('inactive')
  })
  it('a person without a lastActive block is simply active', () => {
    expect(statusOf({ isActive: true })).toBe('active')
  })
})

describe('lastActiveText', () => {
  const now = new Date(2026, 9, 24, 20, 0) // 24 Oct 2026, local
  it('never clocked in', () => {
    expect(lastActiveText(null, false, now)).toBe('Ποτέ')
    expect(lastActiveText(undefined, false, now)).toBe('Ποτέ')
  })
  it('today shows the local time, zero-padded', () => {
    expect(lastActiveText(new Date(2026, 9, 24, 17, 25).toISOString(), false, now)).toBe('Σήμερα 17:25')
    expect(lastActiveText(new Date(2026, 9, 24, 7, 5).toISOString(), false, now)).toBe('Σήμερα 07:05')
  })
  it('an older day in the same year shows day and short month', () => {
    expect(lastActiveText(new Date(2026, 8, 28, 17, 25).toISOString(), false, now)).toBe('28 Σεπ')
  })
  it('yesterday just before midnight is not today, and a minute after midnight is', () => {
    expect(lastActiveText(new Date(2026, 9, 23, 23, 59).toISOString(), false, now)).toBe('23 Οκτ')
    expect(lastActiveText(new Date(2026, 9, 24, 0, 1).toISOString(), false, now)).toBe('Σήμερα 00:01')
  })
  it('a date from another year carries the year, so a 2024 scan cannot pass for last month', () => {
    expect(lastActiveText(new Date(2024, 8, 28, 17, 25).toISOString(), false, now)).toBe('28 Σεπ 2024')
  })
  it('on shift reads the on-shift label whatever the date', () => {
    expect(lastActiveText(new Date(2026, 9, 24, 17, 25).toISOString(), true, now)).toBe('Στη βάρδια')
    expect(lastActiveText(new Date(2024, 2, 2, 22, 0).toISOString(), true, now)).toBe('Στη βάρδια')
    expect(lastActiveText(null, true, now)).toBe('Στη βάρδια')
  })
  it('a moment ahead of the browser clock (skew) is still today, not a future date', () => {
    expect(lastActiveText(new Date(2026, 9, 24, 20, 3).toISOString(), false, now)).toBe('Σήμερα 20:03')
  })
  it('a future day shows its date, never "today"', () => {
    expect(lastActiveText(new Date(2026, 9, 26, 9, 0).toISOString(), false, now)).toBe('26 Οκτ')
  })
  it('an unparseable value renders as blank, never as "Invalid Date" or "never"', () => {
    for (const bad of ['garbage', '', 'NaN', {}, NaN, 0, 12345, true, false, new Date(2026, 9, 24, 17, 25), []]) {
      const text = lastActiveText(bad, false, now)
      expect(text).toBe('')
      expect(text).not.toMatch(/invalid/i)
    }
  })
  it('reads an ISO string carrying a +03:00 offset (the shape the API sends on every row) as that instant, in the browser\'s own day and clock', () => {
    const iso = '2026-10-24T17:25:00+03:00'
    const when = new Date(iso)
    const hhmm = `${String(when.getHours()).padStart(2, '0')}:${String(when.getMinutes()).padStart(2, '0')}`
    expect(lastActiveText(iso, false, when)).toBe(`Σήμερα ${hhmm}`)
    // The same instant written with Z must read identically, so the offset is honoured and not stripped.
    const older = '2026-09-28T17:25:00+03:00'
    expect(lastActiveText(older, false, now)).toBe(lastActiveText(new Date(older).toISOString(), false, now))
    expect(lastActiveText(older, false, now)).toBe(new Intl.DateTimeFormat('el', { day: 'numeric', month: 'short' }).format(new Date(older)))
  })
  it('defaults now to the current time', () => {
    const justNow = new Date().toISOString()
    expect(lastActiveText(justNow, false)).toMatch(/^Σήμερα \d\d:\d\d$/)
  })
})

describe('filterPeople', () => {
  const people = [
    person({ id: 1, name: 'Μαρία Κ.', email: 'maria@example.com', roleIds: [10] }),
    person({ id: 2, name: 'Νίκος Δ.', email: 'nikos@example.com', roleIds: [10, 20], lastActive: { at: '2026-10-24T08:00:00+03:00', onShift: true } }),
    person({ id: 3, name: 'Ελένη Σ.', email: 'ΕΛΕΝΗ@example.com', roleIds: [20], isActive: false }),
    person({ id: 4, name: 'Παύλος Α.', email: 'pavlos@example.com', roleIds: [], isActive: false, lastActive: { at: '2024-03-02T22:00:00+02:00', onShift: true } }),
  ]
  const ids = (list) => list.map((p) => p.id)

  it('"all" is every active person, on shift or not, and no inactive one', () => {
    expect(ids(filterPeople(people, { status: 'all' }))).toEqual([1, 2])
  })
  it('"onShift" is the active people on shift, so the inactive forgotten clock-out is excluded', () => {
    expect(ids(filterPeople(people, { status: 'onShift' }))).toEqual([2])
  })
  it('"inactive" is the inactive people', () => {
    expect(ids(filterPeople(people, { status: 'inactive' }))).toEqual([3, 4])
  })
  it('filters by role, with the id as a number or the string a select gives', () => {
    expect(ids(filterPeople(people, { status: 'all', roleId: 20 }))).toEqual([2])
    expect(ids(filterPeople(people, { status: 'all', roleId: '10' }))).toEqual([1, 2])
    expect(ids(filterPeople(people, { status: 'inactive', roleId: 20 }))).toEqual([3])
  })
  it('an empty role means every role', () => {
    expect(ids(filterPeople(people, { status: 'all', roleId: null }))).toEqual([1, 2])
    expect(ids(filterPeople(people, { status: 'all', roleId: '' }))).toEqual([1, 2])
  })
  it('searches name and email ignoring case and accents', () => {
    expect(ids(filterPeople(people, { status: 'inactive', q: 'ελενη' }))).toEqual([3])
    expect(ids(filterPeople(people, { status: 'inactive', q: 'ΕΛΈΝΗ' }))).toEqual([3])
    expect(ids(filterPeople(people, { status: 'all', q: 'NIKOS@' }))).toEqual([2])
    expect(ids(filterPeople(people, { status: 'all', q: 'μαρια' }))).toEqual([1])
    expect(ids(filterPeople(people, { status: 'all', q: '  μαρια  ' }))).toEqual([1])
  })
  it('combines the three, and a search that matches nobody gives an empty list', () => {
    expect(ids(filterPeople(people, { status: 'all', roleId: 10, q: 'νικος' }))).toEqual([2])
    expect(filterPeople(people, { status: 'all', q: 'zzz' })).toEqual([])
  })
  it('defaults to the active people, tolerates a missing email and returns a new array', () => {
    expect(ids(filterPeople(people))).toEqual([1, 2])
    const result = filterPeople([person({ id: 9, email: null })], { status: 'all', q: 'μαρια' })
    expect(ids(result)).toEqual([9])
    expect(filterPeople(people, { status: 'all' })).not.toBe(people)
  })
})

describe('sortPeople', () => {
  it('puts the active first, then orders by name in Greek, accents ignored', () => {
    const sorted = sortPeople([
      person({ id: 1, name: 'Ζωή', isActive: false }),
      person({ id: 2, name: 'Νίκος' }),
      person({ id: 3, name: 'Άννα' }),
      person({ id: 4, name: 'Βασίλης' }),
      person({ id: 5, name: 'Αλέξης', isActive: false }),
    ])
    expect(sorted.map((p) => p.id)).toEqual([3, 4, 2, 5, 1])
  })
  it('does not reorder the array it is given', () => {
    const input = [person({ id: 1, name: 'Ζωή', isActive: false }), person({ id: 2, name: 'Νίκος' })]
    const sorted = sortPeople(input)
    expect(input.map((p) => p.id)).toEqual([1, 2])
    expect(sorted).not.toBe(input)
  })
})

describe('generatePin', () => {
  it('spans 1000 to 9999', () => {
    expect(generatePin(() => 0)).toBe('1000')
    expect(generatePin(() => 0.9999)).toBe('9999')
    expect(generatePin(() => 0.5)).toBe('5500')
  })
  it('never exceeds four digits even from a random source that returns 1', () => {
    expect(generatePin(() => 1)).toBe('9999')
  })
  it('is always four digits with the default source', () => {
    for (let i = 0; i < 200; i += 1) expect(generatePin()).toMatch(/^[1-9]\d{3}$/)
  })
})

describe('summaryText', () => {
  it('fills the three counts', () => {
    expect(summaryText({ active: 44, onShift: 3, inactive: 13 })).toBe('44 ενεργοί · 3 στη βάρδια · 13 ανενεργοί')
  })
  it('reads missing counts as zero', () => {
    expect(summaryText({})).toBe('0 ενεργοί · 0 στη βάρδια · 0 ανενεργοί')
  })
})

describe('the staff copy', () => {
  const leaves = (node, path = 'staff') => Object.entries(node).flatMap(([key, value]) => {
    const here = `${path}.${key}`
    if (typeof value === 'string') return [[here, value]]
    if (value && typeof value === 'object') {
      return 'one' in value && 'other' in value ? [[`${here}.one`, value.one], [`${here}.other`, value.other]] : leaves(value, here)
    }
    return [[here, value]]
  })

  it('every leaf is a non-empty string, so t() never falls back to a key name', () => {
    for (const [path, value] of leaves(el.staff)) {
      expect(typeof value, path).toBe('string')
      expect(value.length, path).toBeGreaterThan(0)
    }
  })
  it('carries the toast keys the composable needs', () => {
    expect(el.staff.toast).toEqual({
      saved: 'Αποθηκεύτηκε · {name}', deleted: 'Διαγράφηκε · {name}',
      roleSaved: 'Ο ρόλος αποθηκεύτηκε · {name}', roleDeleted: 'Ο ρόλος διαγράφηκε · {name}', permission: 'Η άδεια ενημερώθηκε',
    })
  })
  it('the person count has both plural forms', () => {
    expect(el.staff.roles.people).toEqual({ one: '{n} άτομο', other: '{n} άτομα' })
  })
})

describe('rateText', () => {
  it('writes a rate with two decimals and a comma', () => {
    expect(rateText(7.5)).toBe('7,50')
    expect(rateText(12)).toBe('12,00')
    expect(rateText(0)).toBe('0,00')
    expect(rateText('9.1')).toBe('9,10')
  })
  it('is blank for no rate, never "NaN" or "0,00" for a missing one', () => {
    expect(rateText(null)).toBe('')
    expect(rateText(undefined)).toBe('')
    expect(rateText('')).toBe('')
    expect(rateText('abc')).toBe('')
  })
})

describe('groupPermissions', () => {
  const row = (id, group, over = {}) => ({ id, path: `/p/${id}`, group, label: `L${id}`, description: '', roleNames: [], ...over })

  it('keeps the server\'s order: the groups in the order they first arrive, the rows in the order given', () => {
    const groups = groupPermissions([row(1, 'Β'), row(2, 'Α'), row(3, 'Β'), row(4, 'Α'), row(5, 'Γ')])
    expect(groups.map((g) => g.name)).toEqual(['Β', 'Α', 'Γ'])
    expect(groups.map((g) => g.rows.map((r) => r.id))).toEqual([[1, 3], [2, 4], [5]])
  })

  it('knows no group names of its own: whatever the server calls a group is the heading', () => {
    expect(groupPermissions([row(1, 'Νέα ομάδα')]).map((g) => g.name)).toEqual(['Νέα ομάδα'])
  })

  it('files a row with no group under the local fallback heading and labels a row with no label by its path', () => {
    const [group] = groupPermissions([row(5, undefined, { label: '' })])
    expect(group.name).toBe(el.staff.roles.otherGroup)
    expect(group.rows[0].label).toBe('/p/5')
  })

  it('a row with no group joins the fallback heading wherever it falls, once', () => {
    const groups = groupPermissions([row(1, 'Α'), row(2, undefined), row(3, 'Α'), row(4, '')])
    expect(groups.map((g) => g.name)).toEqual(['Α', el.staff.roles.otherGroup])
    expect(groups.map((g) => g.rows.map((r) => r.id))).toEqual([[1, 3], [2, 4]])
  })

  it('returns nothing for nothing', () => {
    expect(groupPermissions([])).toEqual([])
    expect(groupPermissions(undefined)).toEqual([])
  })
})

describe('personBody — the HTTP payload the save actually sends', () => {
  const base = { id: 7, name: 'Α', email: 'a@x.gr', phone: '', notes: '', isActive: true, roleIds: [1] }

  it('includes a typed password (the seam that silently dropped it)', () => {
    expect(personBody({ ...base, password: 'μυστικό123' }).password).toBe('μυστικό123')
  })

  it('drops a blank or absent password and a blank or absent pin, so empty means unchanged', () => {
    expect('password' in personBody({ ...base, password: '' })).toBe(false)
    expect('password' in personBody(base)).toBe(false)
    expect('pin' in personBody({ ...base, pin: '' })).toBe(false)
  })

  it('sends a typed pin and password together', () => {
    const body = personBody({ ...base, pin: '4321', password: 'μυστικό123' })
    expect(body.pin).toBe('4321')
    expect(body.password).toBe('μυστικό123')
  })
})
