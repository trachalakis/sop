// @vitest-environment node
import { describe, it, expect } from 'vitest'
import { readdirSync, readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

// Every month, day and time on My orders comes from the payload (the server's Athens `serverNow`, month keys and
// labels, each order's `day` and `time`). A phone's own clock is the thing nobody sets right, so no source file of
// this section may read it.
const here = fileURLToPath(new URL('.', import.meta.url))
const sources = readdirSync(here).filter((f) => /\.(js|vue)$/.test(f) && !/\.test\.js$/.test(f))

describe('staff-orders section: no client clock', () => {
  it('has sources to check', () => {
    expect(sources).toEqual(expect.arrayContaining(['main.js', 'StaffOrdersApp.vue', 'useStaffOrders.js', 'useStaffPrint.js', 'OrderTab.vue', 'HistoryTab.vue', 'SentView.vue', 'cart.js', 'cartStore.js', 'fixtures.js']))
  })

  for (const file of sources) {
    it(`${file} never asks the browser what time it is`, () => {
      const text = readFileSync(resolve(here, file), 'utf8')
      expect(text).not.toMatch(/Date\.now\s*\(/)
      expect(text).not.toMatch(/new Date\s*\(\s*\)/)
      expect(text).not.toMatch(/performance\.now\s*\(/)
    })
  }

  it('its copy says nothing about money saved or pay deductions (owner decision 2026-12-09)', async () => {
    const { default: el } = await import('../../messages/el.js')
    expect(JSON.stringify(el.staffOrders)).not.toMatch(/γλιτώσ|εξοικονόμ|μισθ|πληρωμή σας|παρακρατ|αφαιρούνται/i)
  })
})
