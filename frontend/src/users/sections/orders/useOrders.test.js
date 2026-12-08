import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useOrders, POLL_MS } from './useOrders.js'
import { boardFixture, orderFixture, NOW, iso } from './fixtures.js'

const deferred = () => { let resolve, reject; const promise = new Promise((a, b) => { resolve = a; reject = b }); return { promise, resolve, reject } }
const flush = () => new Promise((r) => setTimeout(r, 0))

beforeEach(() => {
  window.history.replaceState(null, '', '/orders-app/')
  api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); api.delete.mockReset()
})
afterEach(() => vi.useRealTimers())

describe('useOrders: board and poll', () => {
  it('starts from the page payload and re-reads the board, and the open order, every ~15 s', async () => {
    vi.useFakeTimers()
    const o = useOrders(boardFixture())
    expect(o.board.value.orders).toHaveLength(5)
    api.get.mockImplementation((url) => Promise.resolve(url.endsWith('/data') ? boardFixture({ serverNow: iso(21, 30) }) : orderFixture({ serverNow: iso(21, 30) })))
    await o.openOrder(7)
    o.start()
    api.get.mockClear()
    await vi.advanceTimersByTimeAsync(POLL_MS)
    expect(POLL_MS).toBe(15000)
    expect(api.get).toHaveBeenCalledWith('/orders-app/api/data')
    expect(api.get).toHaveBeenCalledWith('/orders-app/api/orders/7')
    expect(o.board.value.serverNow).toBe(iso(21, 30))
    o.stop()
  })

  it('a failed poll keeps the board and raises the quiet stale flag; a good one lowers it', async () => {
    const o = useOrders(boardFixture())
    api.get.mockRejectedValueOnce(new ApiError(0, 'network', 'offline'))
    await o.refresh()
    expect(o.stale.value).toBe(true)
    expect(o.board.value.orders).toHaveLength(5)
    api.get.mockResolvedValueOnce(boardFixture())
    await o.refresh()
    expect(o.stale.value).toBe(false)
  })
})

describe('useOrders: the open order', () => {
  it('openOrder reads it and puts ?order= in the URL; setView adds ?view=; closeOrder clears both', async () => {
    const o = useOrders(boardFixture())
    api.get.mockResolvedValue(orderFixture())
    await o.openOrder(7)
    expect(api.get).toHaveBeenCalledWith('/orders-app/api/orders/7')
    expect(o.order.value.id).toBe(7)
    o.setView('pay')
    await flush()
    expect(o.view.value).toBe('pay')
    expect(window.location.search).toBe('?order=7&view=pay')
    o.setView('nonsense')
    expect(o.view.value).toBeNull()
    o.closeOrder()
    await flush()
    expect(o.order.value).toBeNull()
    expect(window.location.search).toBe('')
  })

  it('a 404 on the order clears it and ?order=', async () => {
    const o = useOrders(boardFixture())
    api.get.mockRejectedValue(new ApiError(404, 'not_found', 'Δεν βρέθηκε'))
    await o.openOrder(99)
    await flush()
    expect(o.order.value).toBeNull()
    expect(window.location.search).toBe('')
  })

  it('first load with ?order= fetches it; a garbled id is cleared', async () => {
    window.history.replaceState(null, '', '/orders-app/?order=7&view=menu')
    api.get.mockResolvedValue(orderFixture())
    const o = useOrders(boardFixture())
    o.start()
    await flush()
    expect(api.get).toHaveBeenCalledWith('/orders-app/api/orders/7')
    expect(o.order.value.id).toBe(7)
    expect(o.view.value).toBe('menu')
    o.stop()

    window.history.replaceState(null, '', '/orders-app/?order=abc')
    api.get.mockClear()
    const p = useOrders(boardFixture())
    p.start()
    await flush()
    expect(api.get).not.toHaveBeenCalled()
    expect(window.location.search).toBe('')
    p.stop()
  })
})

describe('useOrders: write', () => {
  it('applies an order answer, re-reads the board and returns the data', async () => {
    const o = useOrders(boardFixture())
    api.get.mockResolvedValueOnce(orderFixture())
    await o.openOrder(7)
    api.put.mockResolvedValue(orderFixture({ adults: 5, printLineIds: [1] }))
    api.get.mockResolvedValue(boardFixture())
    const out = await o.write('put', '/orders/7/guests', { adults: 5, children: 2 })
    expect(api.put).toHaveBeenCalledWith('/orders-app/api/orders/7/guests', { adults: 5, children: 2 })
    expect(out.ok).toBe(true)
    expect(out.data.printLineIds).toEqual([1])
    expect(o.order.value.adults).toBe(5)
    expect(api.get).toHaveBeenCalledWith('/orders-app/api/data')
  })

  it('drops a stale order poll that lands after a write', async () => {
    const o = useOrders(boardFixture())
    api.get.mockResolvedValueOnce(orderFixture())
    await o.openOrder(7)
    const slowOrder = deferred()
    const slowBoard = deferred()
    api.get.mockImplementation((url) => (url.endsWith('/data') ? slowBoard.promise : slowOrder.promise))
    const polled = o.refresh()
    api.get.mockImplementation(() => Promise.resolve(boardFixture())) // the write's own board re-read
    api.put.mockResolvedValue(orderFixture({ adults: 6 }))
    await o.write('put', '/orders/7/guests', { adults: 6, children: 2 })
    slowOrder.resolve(orderFixture({ adults: 4 })) // read before the write
    slowBoard.resolve(boardFixture({ serverNow: iso(20, 0) }))
    await polled
    expect(o.order.value.adults).toBe(6)
    expect(o.board.value.serverNow).toBe(NOW)
  })

  it('returns a refusal without throwing and leaves the order', async () => {
    const o = useOrders(boardFixture())
    api.get.mockResolvedValueOnce(orderFixture())
    await o.openOrder(7)
    api.put.mockRejectedValue(new ApiError(422, 'validation', 'Μη έγκυρος αριθμός ατόμων', { adults: 'x' }))
    const out = await o.write('put', '/orders/7/guests', { adults: 0, children: 0 })
    expect(out).toEqual({ ok: false, status: 422, code: 'validation', message: 'Μη έγκυρος αριθμός ατόμων', fields: { adults: 'x' } })
    expect(o.order.value.id).toBe(7)
  })

  it('a 409 closed clears the order, re-reads the board and still returns the refusal', async () => {
    const o = useOrders(boardFixture())
    api.get.mockResolvedValueOnce(orderFixture())
    await o.openOrder(7)
    api.delete.mockRejectedValue(new ApiError(409, 'closed', 'Το τραπέζι έκλεισε'))
    api.get.mockResolvedValue(boardFixture())
    const out = await o.write('delete', '/orders/7/payments/91')
    expect(out.ok).toBe(false)
    expect(out.code).toBe('closed')
    expect(o.order.value).toBeNull()
    expect(api.get).toHaveBeenCalledWith('/orders-app/api/data')
  })
})

describe('useOrders: createOrder', () => {
  it('posts the body (reservationId only when given) and the created order opens without a second read', async () => {
    const o = useOrders(boardFixture())
    api.post.mockResolvedValue(orderFixture({ id: 40 }))
    api.get.mockResolvedValue(boardFixture())
    const out = await o.createOrder({ tableId: 101, adults: 2, children: 0, reservationId: null })
    expect(api.post).toHaveBeenCalledWith('/orders-app/api/orders', { tableId: 101, adults: 2, children: 0 })
    expect(out).toMatchObject({ ok: true, order: { id: 40 } })
    api.get.mockClear()
    await o.openOrder(40)
    expect(api.get).not.toHaveBeenCalledWith('/orders-app/api/orders/40')
    expect(o.order.value.id).toBe(40)

    await o.createOrder({ tableId: 102, adults: 2, children: 0, reservationId: 9 })
    expect(api.post).toHaveBeenLastCalledWith('/orders-app/api/orders', { tableId: 102, adults: 2, children: 0, reservationId: 9 })
  })

  it('409 taken: returns the refusal and re-reads the board', async () => {
    const o = useOrders(boardFixture())
    api.post.mockRejectedValue(new ApiError(409, 'taken', 'Το τραπέζι έχει ήδη ανοιχτή παραγγελία'))
    api.get.mockResolvedValue(boardFixture())
    const out = await o.createOrder({ tableId: 101, adults: 2, children: 0 })
    expect(out).toMatchObject({ ok: false, status: 409, code: 'taken', message: 'Το τραπέζι έχει ήδη ανοιχτή παραγγελία' })
    expect(api.get).toHaveBeenCalledWith('/orders-app/api/data')
  })
})
