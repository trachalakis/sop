import { euros } from './format.js'

// Labels shared by the floor's ordering screens (the waiter Orders app and My orders). Moved out of
// sections/orders/labels.js, which re-exports them.

/** Integer cents → «84,00 €». */
export const money = (cents) => euros((cents || 0) / 100)

/** 1 → 'A' … 26 → 'Z'; anything else is the number itself (the server's `OrderData::familyLabel`). */
export function familyLabel(n) {
  return Number.isInteger(n) && n >= 1 && n <= 26 ? String.fromCharCode(64 + n) : String(n)
}

/**
 * The site's name: the second half of the skeleton's «<page> | <site>» title (the props do not carry it). '' when the
 * title has no « | » or there is no document.
 */
export function siteNameOf(title = typeof document === 'undefined' ? '' : document.title) {
  const parts = String(title || '').split(' | ')
  return parts.length > 1 ? parts[parts.length - 1].trim() : ''
}
