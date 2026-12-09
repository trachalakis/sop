import { describe, it, expect, vi, afterEach } from 'vitest'
import { loadCart, saveCart, forgetCart, withClientKey, STORAGE_KEY } from './cartStore.js'
import { emptyCart, addPlain } from './cart.js'
import { staffMenu } from './fixtures.js'

const menu = staffMenu()
const plate = menu.sections[0].items[0]

afterEach(() => {
  vi.restoreAllMocks()
  window.sessionStorage.clear()
})

describe('cartStore', () => {
  it('round-trips a cart under one namespaced key; an empty keyless cart is removed', () => {
    const cart = withClientKey(addPlain(emptyCart(), plate))
    saveCart(cart)
    expect(Object.keys(window.sessionStorage)).toEqual([STORAGE_KEY])
    expect(loadCart(menu)).toEqual(cart)
    saveCart(emptyCart())
    expect(window.sessionStorage.getItem(STORAGE_KEY)).toBeNull()
  })

  it('a stored value of the wrong shape, or unreadable JSON, is an empty cart', () => {
    window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify({ lines: [{ itemId: 'x' }] }))
    expect(loadCart(menu)).toEqual(emptyCart())
    expect(window.sessionStorage.getItem(STORAGE_KEY)).toBeNull()
    window.sessionStorage.setItem(STORAGE_KEY, '{')
    expect(loadCart(menu)).toEqual(emptyCart())
  })

  it('a throwing store breaks nothing', () => {
    vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => { throw new Error('blocked') })
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => { throw new Error('quota') })
    vi.spyOn(Storage.prototype, 'removeItem').mockImplementation(() => { throw new Error('blocked') })
    expect(loadCart(menu)).toEqual(emptyCart())
    expect(() => saveCart(addPlain(emptyCart(), plate))).not.toThrow()
    expect(() => forgetCart()).not.toThrow()
  })

  it('withClientKey: only a cart with lines gets a key, and keeps the one it has', () => {
    expect(withClientKey(emptyCart()).clientKey).toBeNull()
    const keyed = withClientKey(addPlain(emptyCart(), plate))
    expect(keyed.clientKey).toMatch(/^[0-9a-f-]{36}$/)
    expect(withClientKey(keyed)).toBe(keyed)
  })
})
