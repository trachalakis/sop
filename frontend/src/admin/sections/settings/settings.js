// Pure helpers for the Settings page. The page edits ONE document made of groups. A group the server stores (a
// "section" of `SettingsSchema`, arriving in the page props — today `reservations`, and `vat`, the one list-shaped
// section: the VAT rates, rows of their own on the server) is saved for real; every
// other group is still LAYOUT ONLY: the sample data below, held in the browser (owner decision 2026-12-13).
//
// To make another group real: add its section to the PHP `SettingsSchema`, give its cards here that group name, and
// delete it from `sample()`. Nothing else on this page changes.

export const TABS = ['shop', 'money', 'bill', 'reservations', 'apps', 'custom']

export const KEY_OK = /^[a-z][a-z0-9_]*$/

/** The sample values of the groups that are not stored yet: shop, hours[7], money, bill, apps, zones[], custom[]. */
export function sample() {
  return {
    shop: { name: '', legal: '', tax: '', street: '', town: 'Χανιά', post: '73100', phone: '+30 28210 00000', email: 'hello@example.com' },
    hours: [
      { on: false, from: '12:00', to: '01:00' },
      { on: true, from: '12:00', to: '01:00' },
      { on: true, from: '12:00', to: '01:00' },
      { on: true, from: '12:00', to: '01:00' },
      { on: true, from: '12:00', to: '01:30' },
      { on: true, from: '12:00', to: '01:30' },
      { on: true, from: '12:00', to: '00:30' },
    ],
    money: { currency: 'EUR', incVat: true, rounding: 'none', service: false, servicePct: '10', serviceWho: 'big', tips: 'shared', cardTip: true },
    // Stored (the server's `sections.vat`, a list of {id, name, rate}); empty only when a payload carries none.
    vat: [],
    bill: { header: '', footer: 'Ευχαριστούμε! Thank you — see you again.', legal: 'Δεν αποτελεί φορολογική απόδειξη.', vatBreak: true, perFamily: false, copies: '1', prefix: 'A-', next: '1041', reset: 'day' },
    apps: { prep: '20', taReset: 'day', driverCash: true, freeTable: true },
    zones: [
      { name: 'Κέντρο Χανίων', fee: '2.00', min: '10.00', free: '25.00' },
      { name: 'Νέα Χώρα', fee: '2.50', min: '10.00', free: '25.00' },
      { name: 'Άγιοι Απόστολοι', fee: '4.00', min: '15.00', free: '35.00' },
    ],
    custom: [
      { key: 'wifi_password', val: 'guest-2026' },
      { key: 'instagram', val: '' },
      { key: 'delivery_radius_km', val: '6' },
    ],
  }
}

export const clone = (o) => JSON.parse(JSON.stringify(o))

/** The document the page edits: the sample groups, with the stored sections from the server laid over them. */
export const initial = (sections = {}) => ({ ...sample(), ...clone(sections) })

/** The stored sections that differ from their last saved copy, by name. */
export const dirtySections = (now, base, stored) => stored.filter((name) => changes(now[name], base[name]) > 0)

/** A card is real when it is a stored list (its `rows` name is a stored section) or plain fields of stored groups. */
export const cardStored = (c, stored) =>
  c.rows ? stored.includes(c.rows) : (c.fields ?? []).length > 0 && c.fields.every((fd) => stored.includes(fd.g))

/** A tab is real when every card on it is; otherwise it is still (at least partly) a preview. Link-only cards hold nothing. */
export const tabStored = (tab, stored) =>
  CARDS[tab].every((c) => (!c.rows && !(c.fields ?? []).length) || cardStored(c, stored))

function flat(o, prefix, out) {
  for (const k of Object.keys(o)) {
    const v = o[k]
    const key = prefix ? `${prefix}.${k}` : k
    if (v && typeof v === 'object') flat(v, key, out)
    else out[key] = v
  }
  return out
}

/** How many leaves differ between the edited document and the last saved one (added and removed rows count per leaf). */
export function changes(now, base) {
  const a = flat(now, '', {})
  const b = flat(base, '', {})
  let n = 0
  for (const k of Object.keys(a)) if (a[k] !== b[k]) n++
  for (const k of Object.keys(b)) if (!(k in a)) n++
  return n
}

/**
 * Own-field names: one entry per row — null when fine, else 'empty' | 'invalid' | 'duplicate' (every row of a
 * duplicated name is marked).
 */
export function rowProblems(custom) {
  const names = custom.map((k) => (k.key || '').trim())
  const count = {}
  for (const n of names) if (n && KEY_OK.test(n)) count[n] = (count[n] || 0) + 1
  return names.map((n) => (!n ? 'empty' : !KEY_OK.test(n) ? 'invalid' : count[n] > 1 ? 'duplicate' : null))
}

/** The save bar's list: [{kind, name}] in row order; a duplicated name is reported once per extra row. */
export function problems(custom) {
  const seen = {}
  const out = []
  for (const k of custom) {
    const name = (k.key || '').trim()
    if (!name) { out.push({ kind: 'empty', name }); continue }
    if (!KEY_OK.test(name)) { out.push({ kind: 'invalid', name }); continue }
    if (seen[name]) out.push({ kind: 'duplicate', name })
    seen[name] = true
  }
  return out
}

const mins = (t) => {
  const [h, m] = String(t || '0:0').split(':')
  return Number(h) * 60 + (Number(m) || 0)
}

/** Length of a day's service; `to` at or before `from` means it runs past midnight (still one day). */
export function span(from, to) {
  const past = mins(to) <= mins(from)
  const d = mins(to) - mins(from) + (past ? 24 * 60 : 0)
  return { hours: Math.floor(d / 60), minutes: d % 60, pastMidnight: past }
}

// The fixed fields per card. `hint` / `suffix` / `ph` / `on` / `off` say which copy keys exist under
// `settings.f.<g>.<k>`; a toggle without its own words reads Yes / No.
const text = (g, k, extra = {}) => ({ type: 'text', g, k, kind: 'text', width: '320px', ...extra })
const area = (g, k, extra = {}) => ({ type: 'area', g, k, rows: 2, ...extra })
const select = (g, k, opts, extra = {}) => ({ type: 'select', g, k, opts, ...extra })
const toggle = (g, k, extra = {}) => ({ type: 'toggle', g, k, ...extra })

export const CARDS = {
  shop: [
    { id: 'shop', fields: [
      text('shop', 'name', { hint: true }),
      text('shop', 'legal', { hint: true }),
      text('shop', 'tax', { hint: true, width: '220px' }),
      text('shop', 'street'),
      text('shop', 'town', { width: '220px' }),
      text('shop', 'post', { width: '140px' }),
      text('shop', 'phone', { kind: 'tel', width: '220px' }),
      text('shop', 'email', { kind: 'email' }),
    ] },
    { id: 'hours', rows: 'hours' },
    { id: 'rest', links: [['tables', '/admin/tables'], ['staff', '/admin/staff'], ['languages', '/admin/languages'], ['menus', '/admin/menus']] },
  ],
  money: [
    { id: 'currency', fields: [
      select('money', 'currency', ['EUR', 'GBP', 'USD'], { hint: true }),
      toggle('money', 'incVat', { hint: true, on: true, off: true }),
      select('money', 'rounding', ['none', '5', '10'], { hint: true }),
    ] },
    { id: 'vat', rows: 'vat' },
    { id: 'service', fields: [
      toggle('money', 'service', { hint: true, on: true, off: true }),
      text('money', 'servicePct', { kind: 'number', width: '110px', hint: true, suffix: true }),
      select('money', 'serviceWho', ['all', 'big', 'terrace']),
      select('money', 'tips', ['shared', 'waiter', 'none'], { hint: true }),
      toggle('money', 'cardTip'),
    ] },
  ],
  bill: [
    { id: 'billText', fields: [
      area('bill', 'header', { hint: true, ph: true }),
      area('bill', 'footer', { hint: true }),
      text('bill', 'legal', { hint: true, width: '100%' }),
      toggle('bill', 'vatBreak'),
      toggle('bill', 'perFamily'),
      text('bill', 'copies', { kind: 'number', width: '100px', suffix: true }),
    ] },
    { id: 'numbering', fields: [
      text('bill', 'prefix', { width: '120px', hint: true }),
      text('bill', 'next', { kind: 'number', width: '160px' }),
      select('bill', 'reset', ['day', 'year', 'never']),
    ], links: [['printers', '/admin/printers']] },
  ],
  reservations: [
    { id: 'reservations', fields: [
      // Stored (PHP SettingsSchema `reservations`): whole numbers travel as numbers, times as 'HH:MM'.
      select('reservations', 'length', [90, 120, 150, 180], { hint: true }),
      text('reservations', 'first', { kind: 'time', width: '130px', hint: true }),
      text('reservations', 'last', { kind: 'time', width: '130px', hint: true }),
      select('reservations', 'slot', [15, 30, 60]),
      text('reservations', 'ahead', { kind: 'number', width: '110px', suffix: true }),
      text('reservations', 'hold', { kind: 'number', width: '110px', hint: true, suffix: true }),
    ] },
  ],
  apps: [
    { id: 'takeaway', fields: [
      text('apps', 'prep', { kind: 'number', width: '110px', hint: true, suffix: true }),
      select('apps', 'taReset', ['day', 'never']),
    ] },
    { id: 'zones', rows: 'zones' },
    { id: 'tables', fields: [
      toggle('apps', 'driverCash', { on: true, off: true }),
      toggle('apps', 'freeTable', { off: true }),
    ] },
  ],
  custom: [{ id: 'custom', rows: 'custom' }],
}
