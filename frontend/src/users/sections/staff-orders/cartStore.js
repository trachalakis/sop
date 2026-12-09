import { emptyCart, isCartShape, pruneToMenu } from './cart.js'
import { newClientKey } from '../../lib/clientKey.js'

// The cart survives a reload: its lines, its note and its clientKey (so a send that got no answer is retried as a
// replay of the same key). Kept under ONE sessionStorage key. Storage is a convenience — every access is wrapped, so
// a private window, a full quota or a blocked store leaves the page working with an in-memory cart.

export const STORAGE_KEY = 'sop.staffOrders.cart'

function storage() {
  try {
    return typeof window !== 'undefined' ? window.sessionStorage : null
  } catch {
    return null
  }
}

/** The stored cart, pruned to `menu` (a stored value of the wrong shape is thrown away), or an empty one. */
export function loadCart(menu) {
  try {
    const raw = storage()?.getItem(STORAGE_KEY)
    if (!raw) return emptyCart()
    const value = JSON.parse(raw)
    if (isCartShape(value)) return pruneToMenu({ ...emptyCart(), ...value, inDoubt: value.inDoubt === true }, menu)
    storage()?.removeItem(STORAGE_KEY)
  } catch {
    /* unreadable: start afresh */
  }
  return emptyCart()
}

export function saveCart(cart) {
  try {
    const store = storage()
    if (!store) return
    if (!cart.lines.length && !cart.note && !cart.clientKey) store.removeItem(STORAGE_KEY)
    else store.setItem(STORAGE_KEY, JSON.stringify(cart))
  } catch {
    /* not kept: the cart still lives in memory */
  }
}

export function forgetCart() {
  try {
    storage()?.removeItem(STORAGE_KEY)
  } catch {
    /* nothing to do */
  }
}

/** A cart that has lines carries a clientKey from its first line on. */
export const withClientKey = (cart) => (cart.lines.length && !cart.clientKey ? { ...cart, clientKey: newClientKey() } : cart)
