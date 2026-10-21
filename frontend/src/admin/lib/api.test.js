import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { api, ApiError } from './api.js'

function mockFetch(status, body, ok = status < 400) {
  return vi.fn().mockResolvedValue({
    ok, status,
    json: () => (body === undefined ? Promise.reject(new Error('no body')) : Promise.resolve(body)),
  })
}

describe('api', () => {
  beforeEach(() => { vi.stubGlobal('location', { assign: vi.fn() }) })
  afterEach(() => { vi.unstubAllGlobals() })

  it('sends JSON with the expected headers and returns the parsed body', async () => {
    const fetch = mockFetch(201, { table: { id: 1 } })
    vi.stubGlobal('fetch', fetch)
    const data = await api.post('/admin/api/tables', { name: 'A' })
    expect(data).toEqual({ table: { id: 1 } })
    const [url, init] = fetch.mock.calls[0]
    expect(url).toBe('/admin/api/tables')
    expect(init.method).toBe('POST')
    expect(init.credentials).toBe('same-origin')
    expect(init.headers['Content-Type']).toBe('application/json')
    expect(init.headers['X-Requested-With']).toBe('XMLHttpRequest')
    expect(init.body).toBe('{"name":"A"}')
  })

  it('returns null for 204', async () => {
    vi.stubGlobal('fetch', mockFetch(204, undefined))
    expect(await api.delete('/admin/api/tables/1')).toBeNull()
  })

  it('throws ApiError with code, message and fields from the error body', async () => {
    vi.stubGlobal('fetch', mockFetch(409, { error: { code: 'conflict', message: 'Υπάρχει ήδη', fields: { name: 'Υπάρχει ήδη' } } }))
    const err = await api.put('/admin/api/tables/1', { name: 'A' }).catch((e) => e)
    expect(err).toBeInstanceOf(ApiError)
    expect(err.status).toBe(409)
    expect(err.code).toBe('conflict')
    expect(err.message).toBe('Υπάρχει ήδη')
    expect(err.fields).toEqual({ name: 'Υπάρχει ήδη' })
  })

  it('redirects to /login on 401', async () => {
    vi.stubGlobal('fetch', mockFetch(401, { error: { code: 'unauthenticated', message: '' } }))
    await api.get('/admin/api/tables').catch(() => {})
    expect(window.location.assign).toHaveBeenCalledWith('/login')
  })

  it('wraps a network failure', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')))
    const err = await api.get('/admin/api/tables').catch((e) => e)
    expect(err.code).toBe('network')
    expect(err.message).toBe('Δεν ήταν δυνατή η επικοινωνία με τον διακομιστή')
  })
})
