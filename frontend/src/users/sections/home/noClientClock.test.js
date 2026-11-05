// @vitest-environment node
import { describe, it, expect } from 'vitest'
import { readdirSync, readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

// The shift state, "today" and every time on the Home come from the payload (`serverNow`, `shift`, `minutesToday`),
// re-read after a toggle. A phone's own clock is the thing a waiter's phone gets wrong, so no source file may read it.
const here = fileURLToPath(new URL('.', import.meta.url))
const sources = readdirSync(here).filter((f) => /\.(js|vue)$/.test(f) && !/\.test\.js$/.test(f))

describe('home section: no client clock, no payroll vocabulary', () => {
  it('has sources to check', () => {
    expect(sources).toEqual(expect.arrayContaining(['useHome.js', 'HomeApp.vue', 'AppLauncher.vue', 'main.js']))
  })

  for (const file of sources) {
    it(`${file} never asks the browser what time it is`, () => {
      const text = readFileSync(resolve(here, file), 'utf8')
      expect(text).not.toMatch(/Date\.now\s*\(/)
      expect(text).not.toMatch(/new Date\s*\(\s*\)/)
      expect(text).not.toMatch(/performance\.now\s*\(/)
    })
    it(`${file} never says payslip`, () => {
      expect(readFileSync(resolve(here, file), 'utf8')).not.toMatch(/payslip|μισθοδοσ/i)
    })
  }
})
