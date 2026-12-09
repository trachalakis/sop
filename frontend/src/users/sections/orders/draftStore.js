import { emptyDraft, isDraftShape } from './draft.js'
import { newClientKey } from '../../lib/clientKey.js'

export { newClientKey }

// The draft round survives a reload: it is kept per order in sessionStorage. Storage is a convenience — every access
// is wrapped, so a private window, a full quota or a blocked store leaves the page working with an in-memory draft.

export const STORAGE_PREFIX = 'sop.orders.draft.'
const keyOf = (orderId) => `${STORAGE_PREFIX}${orderId}`

function storage() {
  try {
    return typeof window !== 'undefined' ? window.sessionStorage : null
  } catch {
    return null
  }
}

/** The stored draft of an order, or an empty one (a stored value of the wrong shape is thrown away). */
export function loadDraft(orderId) {
  try {
    const raw = storage()?.getItem(keyOf(orderId))
    if (!raw) return emptyDraft()
    const value = JSON.parse(raw)
    if (isDraftShape(value)) return { ...emptyDraft(), ...value, inDoubt: value.inDoubt === true }
    storage()?.removeItem(keyOf(orderId))
  } catch {
    /* unreadable: start afresh */
  }
  return emptyDraft()
}

export function saveDraft(orderId, draft) {
  try {
    const store = storage()
    if (!store) return
    if (!draft.lines.length && !draft.families.length && !draft.note && !draft.clientKey) store.removeItem(keyOf(orderId))
    else store.setItem(keyOf(orderId), JSON.stringify(draft))
  } catch {
    /* not kept: the draft still lives in memory */
  }
}

export function clearDraft(orderId) {
  try {
    storage()?.removeItem(keyOf(orderId))
  } catch {
    /* nothing to do */
  }
}

/** A draft that has lines carries a clientKey from its first line on. */
export const withClientKey = (draft) => (draft.lines.length && !draft.clientKey ? { ...draft, clientKey: newClientKey() } : draft)
