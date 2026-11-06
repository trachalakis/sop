import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

vi.mock('../../lib/api.js', () => ({ ApiError: class extends Error {}, api: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }))

import { api } from '../../lib/api.js'
import { useTakeout, POLL_MS } from './useTakeout.js'
import { createRequestAlert, BEEP_HZ } from './requestAlert.js'
import { payloadFixture, requestRow } from './fixtures.js'

let oscillators, contexts, state
class FakeAudioContext {
  constructor() { this.state = state; this.destination = {}; this.resume = vi.fn(() => { this.state = 'running'; return Promise.resolve() }); contexts.push(this) }
  createOscillator() {
    const o = { type: '', frequency: { value: 0 }, connect: vi.fn(), start: vi.fn(), stop: vi.fn() }
    oscillators.push(o)
    return o
  }
}

beforeEach(() => {
  vi.useFakeTimers()
  api.get.mockReset(); api.post.mockReset()
  oscillators = []; contexts = []; state = 'running'
  window.AudioContext = FakeAudioContext
})
afterEach(() => { vi.useRealTimers(); delete window.AudioContext })

const withIds = (...ids) => payloadFixture({ requests: ids.map((id) => requestRow(id)) })
const poll = async (payload) => {
  api.get.mockResolvedValue(payload)
  await vi.advanceTimersByTimeAsync(POLL_MS)
}

describe('new-request alert', () => {
  it('beeps once (880 Hz, ~400 ms) when a poll brings a request id that was not there', async () => {
    const take = useTakeout(withIds(5))
    take.start()
    await poll(withIds(5, 6))
    expect(oscillators).toHaveLength(1)
    expect(oscillators[0].type).toBe('sine')
    expect(oscillators[0].frequency.value).toBe(BEEP_HZ)
    expect(oscillators[0].start).toHaveBeenCalled()
    await vi.advanceTimersByTimeAsync(400)
    expect(oscillators[0].stop).toHaveBeenCalled()
    take.stop()
  })

  it('is silent on mount, and while the same ids are merely re-read', async () => {
    const take = useTakeout(withIds(5, 6))
    take.start()
    expect(oscillators).toHaveLength(0)
    await poll(withIds(5, 6))
    await poll(withIds(6, 5))
    expect(oscillators).toHaveLength(0)
    take.stop()
  })

  it('is silent when the list shrinks', async () => {
    const take = useTakeout(withIds(5, 6))
    take.start()
    await poll(withIds(6))
    await poll(withIds())
    expect(oscillators).toHaveLength(0)
    take.stop()
  })

  it('compares ids, not counts: one gone and one new still beeps', async () => {
    const take = useTakeout(withIds(5))
    take.start()
    await poll(withIds(7))
    expect(oscillators).toHaveLength(1)
    take.stop()
  })

  it('a blocked or missing AudioContext never breaks the poll', async () => {
    window.AudioContext = class { constructor() { throw new Error('blocked') } }
    const take = useTakeout(withIds(5))
    take.start()
    await poll(withIds(5, 6))
    expect(take.requests.value.map((r) => r.id)).toEqual([5, 6])
    delete window.AudioContext
    await poll(withIds(5, 6, 7))
    expect(take.requests.value).toHaveLength(3)
    take.stop()
  })
})

describe('createRequestAlert', () => {
  it('keeps one lazily-created context and resumes it on the first user gesture', async () => {
    state = 'suspended'
    const alert = createRequestAlert()
    alert.arm()
    expect(contexts).toHaveLength(0)
    document.dispatchEvent(new Event('pointerdown'))
    expect(contexts).toHaveLength(1)
    expect(contexts[0].resume).toHaveBeenCalled()
    alert.beep(); alert.beep()
    expect(contexts).toHaveLength(1)
    expect(oscillators).toHaveLength(2)
    alert.disarm()
  })
})
