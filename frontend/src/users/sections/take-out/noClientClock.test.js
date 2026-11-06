// @vitest-environment node
import { describe, it, expect } from 'vitest'
import { readdirSync, readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

// The waiting time on every card, the day summary and the header clock come from the payload's `serverNow` and each
// order's `createdAt`, re-read on the poll. A tablet's own clock is the thing a restaurant gets wrong, so no source file
// of this section may read it.
const here = fileURLToPath(new URL('.', import.meta.url))
const sources = readdirSync(here).filter((f) => /\.(js|vue)$/.test(f) && !/\.test\.js$/.test(f))

describe('take-out section: no client clock', () => {
  it('has sources to check', () => {
    expect(sources).toEqual(expect.arrayContaining(['useTakeout.js', 'useTakeoutPrint.js', 'TakeoutApp.vue', 'OrderCard.vue', 'waiting.js']))
  })

  for (const file of sources) {
    it(`${file} never asks the browser what time it is`, () => {
      const text = readFileSync(resolve(here, file), 'utf8')
      expect(text).not.toMatch(/Date\.now\s*\(/)
      expect(text).not.toMatch(/new Date\s*\(\s*\)/)
      expect(text).not.toMatch(/performance\.now\s*\(/)
    })
  }
})
