import { emptyDraft, isDraftShape } from './draft.js'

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

/** A version-4 UUID from the platform's random source — never from a clock or Math.random. */
export function newClientKey() {
  const c = typeof globalThis !== 'undefined' ? globalThis.crypto : undefined
  if (c && typeof c.randomUUID === 'function') return c.randomUUID()
  const bytes = new Uint8Array(16)
  c.getRandomValues(bytes)
  bytes[6] = (bytes[6] & 0x0f) | 0x40
  bytes[8] = (bytes[8] & 0x3f) | 0x80
  const hex = [...bytes].map((b) => b.toString(16).padStart(2, '0')).join('')
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`
}

/** A draft that has lines carries a clientKey from its first line on. */
export const withClientKey = (draft) => (draft.lines.length && !draft.clientKey ? { ...draft, clientKey: newClientKey() } : draft)
