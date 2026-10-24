import { describe, it, expect, vi, afterEach } from 'vitest'
import { errorMessage, quietly } from './errors.js'
import { api, ApiError } from './api.js'

const GENERIC = 'Κάτι πήγε στραβά. Δοκιμάστε ξανά.'
const NETWORK = 'Δεν ήταν δυνατή η επικοινωνία με τον διακομιστή'

afterEach(() => vi.unstubAllGlobals())

describe('errorMessage', () => {
  it('a 422 gives the first field message, ahead of the generic body message', () => {
    const e = new ApiError(422, 'validation', 'Μη έγκυρα στοιχεία', { email: 'Το email χρησιμοποιείται ήδη', pin: 'Το PIN δεν είναι έγκυρο' })
    expect(errorMessage(e)).toBe('Το email χρησιμοποιείται ήδη')
  })
  it('a 409 has a message and no fields, and gives the message', () => {
    expect(errorMessage(new ApiError(409, 'conflict', 'Το άτομο έχει βάρδιες.'))).toBe('Το άτομο έχει βάρδιες.')
  })
  it('an empty fields object falls through to the message, and a blank field text is skipped', () => {
    expect(errorMessage({ message: 'Μήνυμα', fields: {} })).toBe('Μήνυμα')
    expect(errorMessage({ message: 'Μήνυμα', fields: { name: '' } })).toBe('Μήνυμα')
  })
  it('a field holding a list of messages gives the first of them', () => {
    expect(errorMessage({ fields: { name: ['Πρώτο', 'Δεύτερο'] } })).toBe('Πρώτο')
  })
  it('an error with neither fields nor message, or no error at all, gives the generic text', () => {
    expect(errorMessage({})).toBe(GENERIC)
    expect(errorMessage(new Error(''))).toBe(GENERIC)
    expect(errorMessage(null)).toBe(GENERIC)
    expect(errorMessage(undefined)).toBe(GENERIC)
  })
  it('a rejected fetch, read through the real api client, gives the network text', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')))
    const e = await api.get('/admin/api/staff').catch((err) => err)
    expect(e.code).toBe('network')
    expect(errorMessage(e)).toBe(NETWORK)
  })
  it('an error flagged as a network failure gives the network text even when its own message is blank', () => {
    expect(errorMessage({ code: 'network', message: '' })).toBe(NETWORK)
  })
})

describe('quietly', () => {
  it('awaits the promise it is given: a no-op would never ask the thenable for its result', async () => {
    const asked = vi.fn((resolve, reject) => reject(new Error('refused')))
    await expect(quietly({ then: asked })).resolves.toBeUndefined()
    expect(asked).toHaveBeenCalledTimes(1)
  })
  it('does not settle before the promise it awaits has settled', async () => {
    let finished = false
    const slow = new Promise((resolve) => setTimeout(() => { finished = true; resolve() }, 20))
    await quietly(slow)
    expect(finished).toBe(true)
  })
  it('swallows the rejection, so nothing is unhandled and the caller can await it', async () => {
    const refused = Promise.reject(new Error('refused'))
    await expect(quietly(refused)).resolves.toBeUndefined()
  })
  it('resolves to nothing for a promise that succeeds', async () => {
    await expect(quietly(Promise.resolve('value'))).resolves.toBeUndefined()
  })
})
