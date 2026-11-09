// @vitest-environment node
import { describe, it, expect } from 'vitest'
import { readFileSync, readdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { join } from 'node:path'

describe('the rota section and the clock', () => {
  // The section's rule: no figure is ever read from the browser's clock. "Today" is the payload's `serverNow`/`date.today`.
  it('never reads the browser clock anywhere in the section', () => {
    const dir = fileURLToPath(new URL('.', import.meta.url))
    const sources = readdirSync(dir).filter((f) => /\.(vue|js)$/.test(f) && !/\.test\.js$/.test(f) && f !== 'fixtures.js')
    expect(sources.length).toBeGreaterThanOrEqual(3)
    for (const file of sources) {
      const code = readFileSync(join(dir, file), 'utf8')
      expect(code, file).not.toMatch(/Date\.now\(|new Date\(|performance\.now\(/)
    }
  })
})
