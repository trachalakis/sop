// @vitest-environment node
import { describe, it, expect } from 'vitest'
import { readdirSync, readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

// "5 min ago", "1ω 10λ", "since 20:48" all come from payload timestamps and the payload's `serverNow`, re-read on the
// poll. A tablet's own clock is the thing a restaurant gets wrong, so no source file of this section may read it.
const here = fileURLToPath(new URL('.', import.meta.url))
const sources = readdirSync(here).filter((f) => /\.(js|vue)$/.test(f) && !/\.test\.js$/.test(f))

describe('orders section: no client clock', () => {
  it('has sources to check', () => {
    expect(sources).toEqual(expect.arrayContaining(['useOrders.js', 'labels.js', 'OrdersApp.vue', 'Board.vue', 'TableTile.vue', 'OpenTable.vue', 'TableDetail.vue', 'draft.js', 'draftStore.js', 'MenuView.vue', 'OptionsSheet.vue', 'ReviewPanel.vue', 'useOrdersPrint.js', 'ChangeItem.vue', 'MoveTable.vue', 'change.js', 'money.js', 'billTicket.js', 'PaymentView.vue', 'PaySheet.vue', 'PrintBill.vue', 'TicketPreview.vue']))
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
