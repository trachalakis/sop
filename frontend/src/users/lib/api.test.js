import { describe, it, expect, vi, afterEach } from 'vitest'
import { api, ApiError } from './api.js'

const answer = (status, body) => ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) })

afterEach(() => { vi.unstubAllGlobals() })

describe('users api', () => {
  it('delete sends DELETE with the X-Requested-With header and no body by default', async () => {
    const fetch = vi.fn().mockResolvedValue(answer(200, { id: 3 }))
    vi.stubGlobal('fetch', fetch)
    await expect(api.delete('/orders-app/api/orders/3/payments/9')).resolves.toEqual({ id: 3 })
    const [url, init] = fetch.mock.calls[0]
    expect(url).toBe('/orders-app/api/orders/3/payments/9')
    expect(init.method).toBe('DELETE')
    expect(init.headers['X-Requested-With']).toBe('XMLHttpRequest')
    expect(init.body).toBeUndefined()
    expect(init.headers['Content-Type']).toBeUndefined()
  })

  it('delete carries a JSON body when given one', async () => {
    const fetch = vi.fn().mockResolvedValue(answer(200, {}))
    vi.stubGlobal('fetch', fetch)
    await api.delete('/x', { reason: 'typo' })
    const [, init] = fetch.mock.calls[0]
    expect(init.body).toBe('{"reason":"typo"}')
    expect(init.headers['Content-Type']).toBe('application/json')
  })

  it('a refusal becomes an ApiError with status, code, message and fields', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(answer(409, { error: { code: 'closed', message: 'Κλειστό', fields: { a: 'b' } } })))
    const error = await api.delete('/x').catch((e) => e)
    expect(error).toBeInstanceOf(ApiError)
    expect([error.status, error.code, error.message, error.fields]).toEqual([409, 'closed', 'Κλειστό', { a: 'b' }])
  })
})
