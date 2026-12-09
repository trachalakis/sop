import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import HistoryTab from './HistoryTab.vue'
import { payload, emptyPayload } from './fixtures.js'

const nb = (s) => s.replace(/ /g, ' ')
const open = (p = payload(), month = null) => mount(HistoryTab, { props: { thisMonth: p.thisMonth, months: p.months, allTime: p.allTime, month } })

describe('HistoryTab', () => {
  it('tiles: this month so far beside the all-time total with its first month — no saved figure', () => {
    const w = open(payload(), '2026-12')
    expect(nb(w.find('[data-testid="tile-month"]').text())).toBe('Δεκέμβριος μέχρι σήμερα7,30 €2 παραγγελίες')
    expect(nb(w.find('[data-testid="tile-all"]').text())).toBe('Συνολικά9,80 €3 παραγγελίες · Πρώτη παραγγελία: Νοέμβριος 2026')
    expect(w.text()).not.toMatch(/εξοικονόμ|γλιτώσ|μισθ/i)
  })

  it('one row per payload month, newest first, the open one listing its orders as the server wrote them', () => {
    const w = open(payload(), '2026-12')
    const rows = w.findAll('[data-testid="month"]')
    expect(rows.map((r) => nb(r.text()))).toEqual(['Δεκέμβριος 20262 παραγγελίες · μέχρι σήμερα7,30 €▴', 'Νοέμβριος 20261 παραγγελία2,50 €▾'])
    expect(rows.map((r) => r.attributes('aria-expanded'))).toEqual(['true', 'false'])
    const orders = w.findAll('[data-testid="past-order"]')
    expect(orders.map((o) => nb(o.text()))).toEqual(['Τρί 817:202× Πιάτο ημέρας, Νερό 500 ml6,30 €', 'Δευ 112:30Freddo espresso1,00 €'])
  })

  it('a tap opens a month (emitting its key) and a tap on the open one closes it', async () => {
    const w = open(payload(), '2026-12')
    const rows = w.findAll('[data-testid="month"]')
    await rows[1].trigger('click')
    await rows[0].trigger('click')
    expect(w.emitted('month')).toEqual([['2026-11'], [null]])
  })

  it('opens the current month by default when it has orders, and not otherwise', () => {
    expect(open(payload(), null).emitted('month')).toEqual([['2026-12']])
    expect(open(payload(), '2026-11').emitted('month')).toBeUndefined()
    const quiet = payload({ thisMonth: { key: '2027-01', label: 'Ιανουάριος 2027', orders: 0, total: 0 } })
    expect(open(quiet, null).emitted('month')).toBeUndefined()
  })

  it('an empty history shows a friendly empty state', () => {
    const w = open(emptyPayload())
    expect(w.find('[data-testid="history-empty"]').text()).toContain('Δεν έχετε παραγγείλει ακόμα')
    expect(w.findAll('[data-testid="month"]')).toHaveLength(0)
    expect(w.emitted('month')).toBeUndefined()
  })
})
