import { describe, it, expect, vi, beforeEach } from 'vitest'
import { nextTick } from 'vue'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

import { api } from '../../lib/api.js'
import { useShoppingLists } from './useShoppingLists.js'

const day = (o = {}) => ({
  serverNow: '2026-12-10T09:00:00+02:00', date: '2026-12-10', dateLabel: 'Πέμπτη 10 Δεκεμβρίου', today: '2026-12-10',
  minDate: '2026-11-05', maxDate: '2026-12-10', list: null, ...o,
})
const params = () => Object.fromEntries(new URLSearchParams(window.location.search))

describe('useShoppingLists', () => {
  beforeEach(() => { api.get.mockReset(); window.history.replaceState(null, '', '/admin/shopping-lists') })

  it('opens on the payload it was rendered with, today as the empty URL key', () => {
    const s = useShoppingLists(day())
    expect(s.data.value.date).toBe('2026-12-10')
    expect(s.isToday.value).toBe(true)
    expect(params()).toEqual({})
    expect(api.get).not.toHaveBeenCalled()
  })

  it('a page rendered on another day keeps that day in the URL', async () => {
    const s = useShoppingLists(day({ date: '2026-12-08' }))
    await nextTick() // the URL is written on the next tick
    expect(s.isToday.value).toBe(false)
    expect(params()).toEqual({ date: '2026-12-08' })
  })

  it('asks for another day, applies the answer and writes the day to the URL', async () => {
    api.get.mockResolvedValueOnce(day({ date: '2026-12-09', list: { id: 3, groups: [], total: 0, hasUnknown: false } }))
    const s = useShoppingLists(day())
    await s.setDay('2026-12-09')
    expect(api.get).toHaveBeenCalledWith('/admin/api/shopping-lists?date=2026-12-09')
    expect(s.data.value.date).toBe('2026-12-09')
    expect(s.data.value.list.id).toBe(3)
    expect(params()).toEqual({ date: '2026-12-09' })
  })

  it('asks for today with no date, so the server says which day today is', async () => {
    api.get.mockResolvedValueOnce(day())
    const s = useShoppingLists(day({ date: '2026-12-08' }))
    await s.setDay('2026-12-10')
    expect(api.get).toHaveBeenCalledWith('/admin/api/shopping-lists')
    expect(params()).toEqual({})
  })

  it('follows the day the server answered when it clamps the asked one', async () => {
    api.get.mockResolvedValueOnce(day({ date: '2026-11-05' }))
    const s = useShoppingLists(day())
    await s.setDay('2020-01-01')
    expect(s.data.value.date).toBe('2026-11-05')
    expect(params()).toEqual({ date: '2026-11-05' })
  })

  it('does nothing for the day already on screen or a garbled one', async () => {
    const s = useShoppingLists(day())
    await s.setDay('2026-12-10')
    await s.setDay('nope')
    await s.setDay('')
    expect(api.get).not.toHaveBeenCalled()
  })

  it('a failed read keeps the day on screen and says so', async () => {
    api.get.mockRejectedValueOnce(new Error('boom'))
    const s = useShoppingLists(day())
    await s.setDay('2026-12-09')
    expect(s.failed.value).toBe(true)
    expect(s.loading.value).toBe(false)
    expect(s.data.value.date).toBe('2026-12-10')
    expect(params()).toEqual({})
  })

  it('drops a slow answer when a later day was asked meanwhile', async () => {
    let first
    api.get.mockImplementationOnce(() => new Promise((resolve) => { first = resolve }))
    api.get.mockResolvedValueOnce(day({ date: '2026-12-08' }))
    const s = useShoppingLists(day())
    const slow = s.setDay('2026-12-09')
    await s.setDay('2026-12-08')
    first(day({ date: '2026-12-09' }))
    await slow
    expect(s.data.value.date).toBe('2026-12-08')
    expect(params()).toEqual({ date: '2026-12-08' })
  })
})
