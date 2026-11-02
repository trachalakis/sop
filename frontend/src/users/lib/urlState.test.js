import { describe, it, expect } from 'vitest'
import { nextTick } from 'vue'
import { useUrlState } from './urlState.js'

describe('useUrlState (users copy)', () => {
  it('reads the initial value from the query string and writes changes back', async () => {
    window.history.replaceState(null, '', '/users-app/hours?month=2026-10')
    const { month } = useUrlState(['month'])
    expect(month.value).toBe('2026-10')

    month.value = '2026-09'
    await nextTick()
    expect(window.location.search).toBe('?month=2026-09')

    month.value = null
    await nextTick()
    expect(window.location.search).toBe('')
  })
})
