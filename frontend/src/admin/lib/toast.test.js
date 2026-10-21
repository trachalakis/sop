import { describe, it, expect, vi } from 'vitest'
import { useToast } from './toast.js'

describe('useToast', () => {
  it('shows the last message and clears it after the delay', () => {
    vi.useFakeTimers()
    const { message, show } = useToast()
    show('Ένα')
    show('Δύο')
    expect(message.value).toBe('Δύο')
    vi.advanceTimersByTime(4000)
    expect(message.value).toBe('')
    vi.useRealTimers()
  })
})
