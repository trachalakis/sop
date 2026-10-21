import { describe, it, expect, vi } from 'vitest'
import { t, plural } from './i18n.js'

describe('i18n', () => {
  it('returns Greek strings and interpolates params', () => {
    expect(t('common.save')).toBe('Αποθήκευση')
    expect(t('tables.toast.saved', { name: 'Τ1' })).toBe('Αποθηκεύτηκε · Τ1')
  })
  it('returns the key and warns once for a missing key', () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
    expect(t('nope.missing')).toBe('nope.missing')
    t('nope.missing')
    expect(warn).toHaveBeenCalledTimes(1)
    warn.mockRestore()
  })
  it('picks the plural form', () => {
    expect(plural('tables.count', 1)).toBe('1 τραπέζι')
    expect(plural('tables.count', 4)).toBe('4 τραπέζια')
  })
})
