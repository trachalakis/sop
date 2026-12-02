// @vitest-environment node
import { describe, it, expect } from 'vitest'
import { readFileSync, readdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { join } from 'node:path'

describe('the orders section and the clock', () => {
  // The section's rule: no figure is ever read from the browser's clock. Every relative number is the payload's.
  it('never reads the browser clock anywhere in the section', () => {
    const dir = fileURLToPath(new URL('.', import.meta.url))
    const sources = readdirSync(dir).filter((f) => /\.(vue|js)$/.test(f) && !/\.test\.js$/.test(f))
    expect(sources.length).toBeGreaterThan(2)
    for (const file of sources) {
      const code = readFileSync(join(dir, file), 'utf8')
      expect(code, file).not.toMatch(/Date\.now\(|new Date\(\s*\)|performance\.now\(/)
    }
  })
  it('never reads the browser clock in the bill printer it uses', () => {
    const code = readFileSync(fileURLToPath(new URL('../../lib/billPrinter.js', import.meta.url)), 'utf8')
    expect(code).not.toMatch(/Date\.now\(|new Date\(\s*\)|performance\.now\(/)
  })
})
