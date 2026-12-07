// @vitest-environment node
import { describe, it, expect } from 'vitest'
import { readFileSync, readdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { join } from 'node:path'

describe('the forecast section and the clock', () => {
  // The section's rule: "today", the week and every label come from the payload, never from the browser's clock.
  it('never reads the browser clock anywhere in the section', () => {
    const dir = fileURLToPath(new URL('.', import.meta.url))
    const sources = readdirSync(dir).filter((f) => /\.(vue|js)$/.test(f) && !/\.test\.js$/.test(f))
    expect(sources.length).toBeGreaterThan(5)
    for (const file of sources) {
      const code = readFileSync(join(dir, file), 'utf8')
      expect(code, file).not.toMatch(/Date\.now\(|new Date\(\s*\)|performance\.now\(/)
    }
  })
})
