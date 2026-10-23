import { describe, it, expect, vi } from 'vitest'
import { pushOverlay } from './overlays.js'

const escape = () => window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))

describe('overlays', () => {
  it('Escape closes only the topmost overlay, then the one below once it is gone', () => {
    const first = vi.fn()
    const second = vi.fn()
    const offFirst = pushOverlay(first)
    const offSecond = pushOverlay(second)
    escape()
    expect(second).toHaveBeenCalledTimes(1)
    expect(first).not.toHaveBeenCalled()
    offSecond()
    escape()
    expect(first).toHaveBeenCalledTimes(1)
    expect(second).toHaveBeenCalledTimes(1)
    offFirst()
  })

  it('ignores other keys and an empty stack, and unregistering twice is harmless', () => {
    const only = vi.fn()
    const off = pushOverlay(only)
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }))
    expect(only).not.toHaveBeenCalled()
    off()
    off()
    escape()
    expect(only).not.toHaveBeenCalled()
  })
})
