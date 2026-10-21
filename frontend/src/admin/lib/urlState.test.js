import { describe, it, expect } from 'vitest'
import { nextTick } from 'vue'
import { useUrlState } from './urlState.js'

describe('useUrlState', () => {
  it('reads the initial value from the query string and writes changes back', async () => {
    window.history.replaceState(null, '', '/admin/tables?table=7')
    const { table } = useUrlState(['table'])
    expect(table.value).toBe('7')

    table.value = '9'
    await nextTick()
    expect(window.location.search).toBe('?table=9')

    table.value = null
    await nextTick()
    expect(window.location.search).toBe('')
  })
})
