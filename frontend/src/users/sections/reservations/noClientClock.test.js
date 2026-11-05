// @vitest-environment node
import { describe, it, expect } from 'vitest'
import { readdirSync, readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

// The now line, "is this today" and every relative time on this section come from the payload's `serverNow`, re-read
// on the poll. A phone's own clock is the thing a restaurant tablet gets wrong, so no source file may read it.
const here = fileURLToPath(new URL('.', import.meta.url))
const sources = readdirSync(here).filter((f) => /\.(js|vue)$/.test(f) && !/\.test\.js$/.test(f))

describe('reservations section: no client clock, no payroll vocabulary', () => {
  it('has sources to check', () => {
    expect(sources).toEqual(expect.arrayContaining(['useReservations.js', 'Timeline.vue', 'BookingBlock.vue', 'BookingDrawer.vue', 'ReservationsApp.vue', 'overlap.js', 'time.js']))
  })

  for (const file of readdirSync(here).filter((f) => /\.(js|vue)$/.test(f) && !/\.test\.js$/.test(f))) {
    it(`${file} never asks the browser what time it is`, () => {
      const text = readFileSync(resolve(here, file), 'utf8')
      expect(text).not.toMatch(/Date\.now\s*\(/)
      expect(text).not.toMatch(/new Date\s*\(\s*\)/)
      expect(text).not.toMatch(/performance\.now\s*\(/)
      expect(text).not.toMatch(/Date\.UTC\s*\(\s*\)/)
    })
    it(`${file} never says payslip`, () => {
      expect(readFileSync(resolve(here, file), 'utf8')).not.toMatch(/payslip|μισθοδοσ/i)
    })
  }
})
