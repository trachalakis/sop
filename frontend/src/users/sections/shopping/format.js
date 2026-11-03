// Every figure the Shopping Lists page prints, in Greek. The browser's own locale is irrelevant (jsdom and half the
// phones in the kitchen answer en-GB), so every formatter pins el-GR; a calendar date is formatted from its own
// 'YYYY-MM-DD' key at UTC noon so no zone can move it. Nothing here asks the browser what day it is.
export { euros, eurosWhole } from '../../lib/format.js'

const LOCALE = 'el-GR'
const longDateFmt = new Intl.DateTimeFormat(LOCALE, { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' })
const qtyFmt = new Intl.NumberFormat(LOCALE, { maximumFractionDigits: 3, useGrouping: false })

/** «Πέμπτη 5 Νοεμβρίου» for '2026-11-05'. */
export function longDateOfKey(key) {
  const [y, m, d] = key.split('-').map(Number)
  return longDateFmt.format(new Date(Date.UTC(y, m - 1, d, 12)))
}

/** 1.5 -> «1,5», 6 -> «6»: at most three decimals (what the server keeps), never a thousands separator. */
export const qty = (n) => qtyFmt.format(n)

/** What a person typed into a quantity box -> a number, or NaN. «1,5» and «1.5» both mean one and a half. */
export function parseQty(text) {
  const s = String(text).trim().replace(',', '.')
  return /^(\d+\.?\d*|\.\d+)$/.test(s) ? Number(s) : NaN
}

/** Greek search key: no accents, no case, and the final sigma folded into the ordinary one. */
export const searchKey = (text) =>
  String(text ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/ς/g, 'σ')
