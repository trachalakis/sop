import { describe, it, expect } from 'vitest'
import { normalize } from './text.js'

describe('normalize', () => {
  it('lower-cases and strips accents', () => {
    expect(normalize('Σαλάτες')).toBe('σαλατεσ')
    expect(normalize('  Σαλάτα ')).toBe('σαλατα')
  })

  it('folds the final sigma', () => {
    expect(normalize('Ελιές')).toBe(normalize('ελιεσ'))
  })

  it('returns an empty string for null and undefined', () => {
    expect(normalize(null)).toBe('')
    expect(normalize(undefined)).toBe('')
  })
})
