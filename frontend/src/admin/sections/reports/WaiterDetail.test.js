import { describe, it, expect, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import WaiterDetail from './WaiterDetail.vue'
import HourChart from './HourChart.vue'
import CategoryBars from './CategoryBars.vue'
import CancellationList from './CancellationList.vue'
import OpenTables from './OpenTables.vue'
import KpiRow from './KpiRow.vue'

// The API's own payload, `waiters`. Nothing here coincides with anything else it could be mistaken for:
//  - The selected waiter (id 12) is neither the first row nor the last, and no id is a position. They hold 32% of the
//    team's money, 30% of its tables and 31% of its guests, so a card that took another card's share, or the team's
//    figure for its own, prints a different string.
//  - `sampleSize` (14) is not their table count (17), and the team's (41) is not the team's table count (57), so a
//    sample cannot pass for a total.
//  - The six cards carry both kinds: four shares and two averages.
//  - The last waiter's `users` row is gone (`name: ''`, and here the id IS in the payload) and their share is so small
//    that it must say so rather than print 0%.
const list = [
  { id: 7, name: 'Μαρία', sales: 1780, tables: 24, guests: 70, share: 0.4329 },
  { id: 12, name: 'Νίκος', sales: 1320.5, tables: 17, guests: 52, share: 0.3212 },
  { id: 31, name: 'Ελένη', sales: 1010, tables: 15, guests: 43, share: 0.2456 },
  { id: 54, name: '', sales: 1.2, tables: 1, guests: 1, share: 0.0003 },
]
const team = { sales: 4111.7, tables: 57, guests: 166, cancelledAmount: 210.4 }

const hours = [
  { hour: 12, sales: 100, tables: 2, guests: 6, days: 1 },
  { hour: 13, sales: 300, tables: 5, guests: 14, days: 1 },
  { hour: 14, sales: 0, tables: 0, guests: 0, days: 1 },
]
const categories = [
  { id: 3, name: 'Κρέατα', sales: 700, share: 0.53 },
  { id: 5, name: 'Ποτά', sales: 620.5, share: 0.47 },
]
const cancellations = {
  rows: [
    { time: '2026-10-20T21:14:00+03:00', item: 'Μπριζόλα', table: '12', waiter: 'Νίκος', reason: 'Λάθος παραγγελία', amount: 18.5 },
    { time: '2026-10-19T20:02:00+03:00', item: 'Μοσχαρίσια', table: '4', waiter: 'Νίκος', reason: 'Καθυστέρηση', amount: 18 },
  ],
  reasons: [{ reason: 'Λάθος παραγγελία', count: 2 }],
  otherCount: 1,
  totalCount: 3001,
}
const openTables = {
  count: 2,
  total: 96.5,
  guests: 5,
  rows: [
    { id: 901, table: '7', waiter: 'Νίκος', guests: 2, minutes: 34, total: 40 },
    { id: 902, table: '9', waiter: 'Νίκος', guests: 3, minutes: 65, total: 56.5 },
  ],
}

const selected = {
  id: 12,
  name: 'Νίκος',
  kpis: {
    sales: { value: 1320.5, team: 4111.7, kind: 'share' },
    tables: { value: 17, team: 57, kind: 'share' },
    guests: { value: 52, team: 166, kind: 'share' },
    perTable: { value: 70.25, team: 62.4, kind: 'average' },
    perGuest: { value: 22, team: 24, kind: 'average' },
    cancelledAmount: { value: 36.5, team: 210.4, kind: 'share' },
  },
  hours,
  pace: {
    tableMinutes: { value: 47.6, team: 63.2, sampleSize: 14, teamSampleSize: 41 },
    itemsPerGuest: { value: 4.26, team: 3.84 },
    drinksShare: { value: 0.2874, team: 0.3351 },
  },
  categories,
  cancellations,
  openTables,
}

// A waiter who sold nothing in the period: nobody to divide by, so every figure is an empty one.
const quiet = {
  id: 61,
  name: 'Γιώργος',
  kpis: {
    sales: { value: 0, team: 4111.7, kind: 'share' },
    tables: { value: 0, team: 57, kind: 'share' },
    guests: { value: 0, team: 166, kind: 'share' },
    perTable: { value: 0, team: 62.4, kind: 'average' },
    perGuest: { value: 0, team: 24, kind: 'average' },
    cancelledAmount: { value: 0, team: 210.4, kind: 'share' },
  },
  hours: [],
  pace: {
    tableMinutes: { value: 0, team: 63.2, sampleSize: 0, teamSampleSize: 41 },
    itemsPerGuest: { value: 0, team: 3.84 },
    drinksShare: { value: 0, team: 0.3351 },
  },
  categories: [],
  cancellations: { rows: [], reasons: [], otherCount: 0, totalCount: 0 },
  openTables: { count: 0, total: 0, guests: 0, rows: [] },
}

// The same waiter in a period where the TEAM sold nothing either: every share is 0 / 0.
const nothingAtAll = {
  ...quiet,
  kpis: Object.fromEntries(Object.entries(quiet.kpis).map(([k, v]) => [k, { ...v, team: 0 }])),
  pace: {
    tableMinutes: { value: 0, team: 0, sampleSize: 0, teamSampleSize: 0 },
    itemsPerGuest: { value: 0, team: 0 },
    drinksShare: { value: 0, team: 0 },
  },
}

let wrapper
afterEach(() => wrapper?.unmount())
const mountDetail = (over = {}) => {
  wrapper = mount(WaiterDetail, {
    props: { list, selected, periodText: 'Αυτόν τον μήνα', hourNote: 'Μέσος όρος ανά ώρα και ημέρα', hovered: null, ...over },
  })
  return wrapper
}
const people = (w) => w.findAll('[data-test="who"]')
const part = (el, name) => el.find(`[data-test="${name}"]`)
const cards = (w) => w.findAll('[data-test="kpi"]')
const paces = (w) => w.findAll('[data-test="pace"]')
const noBrokenFigure = (text) => {
  for (const bad of ['NaN', 'Infinity', 'undefined', 'null']) expect(text, bad).not.toContain(bad)
}

describe('WaiterDetail: the picker', () => {
  it('lists every waiter in the order handed over with sales, tables, guests and a share bar', () => {
    const w = mountDetail()
    expect(people(w)).toHaveLength(4)
    expect(people(w).map((p) => part(p, 'who-name').text())).toEqual(['Μαρία', 'Νίκος', 'Ελένη', '#54'])
    expect(people(w).map((p) => part(p, 'who-sales').text())).toEqual(['€1.780', '€1.321', '€1.010', '€1'])
    expect(people(w).map((p) => part(p, 'who-sub').text())).toEqual([
      '24 τραπέζια · 70 πελάτες',
      '17 τραπέζια · 52 πελάτες',
      '15 τραπέζια · 43 πελάτες',
      // The plural follows each printed number, in each of the two nouns.
      '1 τραπέζι · 1 πελάτης',
    ])
    // The bar is each waiter's sales against the biggest waiter's, not their share.
    expect(people(w).map((p) => part(p, 'who-fill').attributes('style'))).toEqual(['width: 100%;', 'width: 74%;', 'width: 57%;', 'width: 0%;'])
  })

  it('says each waiter\'s share is of the team, and that a small one is small rather than zero', () => {
    const w = mountDetail()
    expect(people(w).map((p) => part(p, 'who-share').text())).toEqual(['43% της ομάδας', '32% της ομάδας', '25% της ομάδας', '<0,1% της ομάδας'])
  })

  it('names the denominator under the list: waiter-attributed sales, not the headline', () => {
    const w = mountDetail()
    expect(part(w, 'picker-note').text()).toBe('Μερίδιο επί των πωλήσεων των σερβιτόρων, όχι επί του συνόλου')
  })

  it('has no note under a list with nobody in it: a denominator for no shares', () => {
    const w = mountDetail({ list: [], selected: null })
    expect(part(w, 'picker-note').exists()).toBe(false)
  })

  it('marks exactly the selected waiter with aria-pressed, by id and not by position', () => {
    const w = mountDetail()
    expect(people(w).map((p) => p.attributes('aria-pressed'))).toEqual(['false', 'true', 'false', 'false'])
    expect(people(w).every((p) => p.element.tagName === 'BUTTON' && p.attributes('type') === 'button')).toBe(true)
  })

  it('follows the selection: the pressed row moves with `selected`, including to the last and the first', async () => {
    const w = mountDetail()
    await w.setProps({ selected: { ...selected, id: 54, name: '' } })
    expect(people(w).map((p) => p.attributes('aria-pressed'))).toEqual(['false', 'false', 'false', 'true'])
    await w.setProps({ selected: { ...selected, id: 7, name: 'Μαρία' } })
    expect(people(w).map((p) => p.attributes('aria-pressed'))).toEqual(['true', 'false', 'false', 'false'])
  })

  it('presses nothing when the selected waiter sold nothing and so is not in the list', () => {
    const w = mountDetail({ selected: quiet })
    expect(people(w).map((p) => p.attributes('aria-pressed'))).toEqual(['false', 'false', 'false', 'false'])
  })

  it('emits pick ONCE with the clicked waiter\'s own id: not the position, not the first row\'s, not the selected one\'s', async () => {
    const w = mountDetail()
    await people(w)[2].trigger('click')
    expect(w.emitted('pick')).toHaveLength(1)
    expect(w.emitted('pick')[0]).toEqual([31])
  })

  it('emits each row\'s own id whichever is clicked, the deleted waiter\'s included', async () => {
    const w = mountDetail()
    for (const i of [3, 0, 2, 1]) await people(w)[i].trigger('click')
    expect(w.emitted('pick').map((e) => e[0])).toEqual([54, 7, 31, 12])
  })

  it('shows a waiter whose users row is gone as #id, here where the id is known', () => {
    const w = mountDetail()
    expect(part(people(w)[3], 'who-name').text()).toBe('#54')
    expect(w.text()).not.toContain('Διαγραμμένος σερβιτόρος')
  })
})

describe('WaiterDetail: the six cards', () => {
  it('renders the six cards in the design\'s order, with the waiter\'s OWN figure in the value slot', () => {
    const w = mountDetail()
    expect(w.findComponent(KpiRow).exists()).toBe(true)
    expect(cards(w)).toHaveLength(6)
    expect(cards(w).map((c) => part(c, 'label').text())).toEqual([
      'Πωλήσεις',
      'Τραπέζια',
      'Πελάτες',
      'Πωλήσεις ανά τραπέζι',
      'Πωλήσεις ανά πελάτη',
      'Ακυρώσεις μετά την αποστολή',
    ])
    expect(cards(w).map((c) => part(c, 'value').text())).toEqual(['€1.320,50', '17', '52', '€70,25', '€22,00', '€36,50'])
  })

  it('a share card says "% of team" and an average card says it is compared with the team\'s average: two different sentences', () => {
    const w = mountDetail()
    const chips = cards(w).map((c) => part(c, 'delta').text())
    // sales 1.320,5 / 4.111,7; tables 17 / 57; guests 52 / 166; cancelled 36,5 / 210,4.
    expect(chips[0]).toBe('32% της ομάδας')
    expect(chips[1]).toBe('30% της ομάδας')
    expect(chips[2]).toBe('31% της ομάδας')
    expect(chips[5]).toBe('17% της ομάδας')
    // 70,25 against 62,40 is +13%; 22 against 24 is -8%. Neither is a share, so neither says "της ομάδας".
    expect(chips[3]).toBe('+13%')
    expect(chips[4]).toBe('-8%')
    expect(cards(w).map((c) => part(c, 'vs').text())).toEqual([
      'ομάδα €4.111,70',
      'ομάδα 57',
      '3,1 ανά τραπέζι',
      'μέσος όρος της ομάδας €62,40',
      '52 πελάτες σε τραπέζια με φαγητό · μέσος όρος της ομάδας €24,00',
      '2,8% των παραπάνω πωλήσεων',
    ])
    expect(w.text()).not.toContain('+13% της ομάδας')
  })

  it('names the denominator of sales per guest on its own card, as the overview does, and only there', () => {
    // The overview's card says "N πελάτες σε τραπέζια με φαγητό" so that 28,23 is not read against the legacy page's 28,7.
    // This card has the same label and said nothing: the population is the waiter's own head count, by the covers rule.
    const one = { ...selected, kpis: { ...selected.kpis, guests: { value: 1, team: 166, kind: 'share' } } }
    const vs = (w) => cards(w).map((c) => part(c, 'vs').text())
    expect(vs(mountDetail({ selected: one }))[4]).toBe('1 πελάτης σε τραπέζι με φαγητό · μέσος όρος της ομάδας €24,00')
    expect(vs(mountDetail())[4]).toBe('52 πελάτες σε τραπέζια με φαγητό · μέσος όρος της ομάδας €24,00')
    // Not the per-table card, which is over tables.
    expect(vs(mountDetail())[3]).toBe('μέσος όρος της ομάδας €62,40')
  })

  it('does not gender a person it is told nothing about: no card, and no note, says "του σερβιτόρου"', () => {
    const w = mountDetail({ selected: { ...selected, name: 'Ελένη Κωνσταντινίδου' } })
    expect(w.text()).not.toMatch(/του σερβιτόρου|της σερβιτόρας/)
    expect(w.text()).toContain('των παραπάνω πωλήσεων')
  })

  it('decides share or average from the card\'s `kind`, not from which card it is', () => {
    const flipped = {
      ...selected,
      kpis: {
        ...selected.kpis,
        sales: { ...selected.kpis.sales, kind: 'average' },
        perTable: { ...selected.kpis.perTable, kind: 'share' },
      },
    }
    const w = mountDetail({ selected: flipped })
    const chips = cards(w).map((c) => part(c, 'delta').text())
    // sales as an average is a comparison of 1.320,50 with 4.111,70: -68%; perTable as a share is 70,25 of 62,40 = 113%.
    expect(chips[0]).toBe('-68%')
    expect(chips[3]).toBe('113% της ομάδας')
    expect(part(cards(w)[0], 'vs').text()).toBe('μέσος όρος της ομάδας €4.111,70')
    expect(part(cards(w)[3], 'vs').text()).toBe('ομάδα €62,40')
  })

  it('colours an average by whether it is good (more per table), and a share neutral', () => {
    const w = mountDetail()
    const tone = (i) => part(cards(w)[i], 'delta').classes()
    expect(tone(3)).toContain('bo-chip--success')
    expect(tone(4)).toContain('bo-chip--red')
    for (const i of [0, 1, 2, 5]) expect(tone(i).filter((c) => c.startsWith('bo-chip--')), `card ${i}`).toEqual([])
  })

  it('never prints a share that is not zero as 0%', () => {
    const tiny = {
      ...selected,
      kpis: { ...selected.kpis, sales: { value: 1.2, team: 4111.7, kind: 'share' }, tables: { value: 1, team: 5000, kind: 'share' } },
    }
    const w = mountDetail({ selected: tiny })
    // 1,2 / 4.111,7 is 0,029%: under the marker. 1 / 5.000 is 0,02%: under it too.
    expect(part(cards(w)[0], 'delta').text()).toBe('<0,1% της ομάδας')
    expect(part(cards(w)[1], 'delta').text()).toBe('<0,1% της ομάδας')
    const small = { ...selected, kpis: { ...selected.kpis, guests: { value: 3, team: 1000, kind: 'share' } } }
    // 0,3% rounds to 0% as a whole number, and is shown with its decimal.
    expect(part(mountDetail({ selected: small }).findAll('[data-test="kpi"]')[2], 'delta').text()).toBe('0,3% της ομάδας')
  })

  it('names the denominator of every share as waiter-attributed sales, under the cards', () => {
    const w = mountDetail()
    expect(part(w, 'note').text()).toBe('Μερίδιο επί των πωλήσεων των σερβιτόρων, όχι επί του συνόλου')
  })

  it('compares a waiter who holds every order with 100% and still prints their own figures', () => {
    // Only here do own and team coincide: the assertion is that the share is 100%, which the other fixtures cannot tell.
    const alone = {
      ...selected,
      kpis: Object.fromEntries(Object.entries(selected.kpis).map(([k, v]) => [k, { ...v, team: v.value }])),
    }
    const w = mountDetail({ list: [{ ...list[1], share: 1 }], selected: alone })
    expect(cards(w).map((c) => part(c, 'delta').text()).filter((x) => x.includes('της ομάδας'))).toEqual(['100% της ομάδας', '100% της ομάδας', '100% της ομάδας', '100% της ομάδας'])
    expect(part(w.findAll('[data-test="who"]')[0], 'who-share').text()).toBe('100% της ομάδας')
  })

  it('says there is no comparison for a per-table figure over no tables, instead of a fall of 100%', () => {
    const w = mountDetail({ selected: quiet })
    const chips = cards(w).map((c) => part(c, 'delta').text())
    expect(chips[3]).toBe('χωρίς σύγκριση')
    expect(chips[4]).toBe('χωρίς σύγκριση')
    expect(w.text()).not.toContain('-100%')
  })
})

describe('WaiterDetail: service pace', () => {
  it('shows three pace measures and not the fourth, which the schema cannot record', () => {
    const w = mountDetail()
    expect(paces(w)).toHaveLength(3)
    expect(paces(w).map((p) => part(p, 'pace-label').text())).toEqual(['Μέσος χρόνος τραπεζιού', 'Είδη ανά πελάτη', 'Ποτά στις πωλήσεις'])
    expect(w.text()).not.toMatch(/πρώτη παραγγελία|first order/i)
    expect(w.find('section[aria-label="Ρυθμός εξυπηρέτησης"]').exists()).toBe(true)
  })

  it('prints the waiter\'s own figure and, beneath it, the team\'s', () => {
    const w = mountDetail()
    expect(paces(w).map((p) => part(p, 'pace-value').text())).toEqual(['48λ', '4,3', '29%'])
    expect(paces(w).map((p) => part(p, 'pace-value').classes('bo-rep-wd__pace-value--none'))).toEqual([false, false, false])
    expect(paces(w).map((p) => part(p, 'pace-team').text())).toEqual(['ομάδα 1ω 03λ', 'ομάδα 3,8', 'ομάδα 34%'])
  })

  it('says the table time is a SAMPLE, for the waiter and for the team, and that it is not their table count', () => {
    const w = mountDetail()
    const first = paces(w)[0]
    expect(part(first, 'pace-sample').text()).toBe('μετρήθηκε σε 14 τραπέζια')
    expect(part(first, 'pace-team-sample').text()).toBe('ομάδα 41 τραπέζια')
    // 17 tables and 57 team tables are in the cards: the sample sizes are other numbers, and are the ones printed.
    expect(first.text()).not.toContain('17 τραπέζια')
    expect(first.text()).not.toContain('57 τραπέζια')
  })

  it('invents no sample size for the two measures that are not samples', () => {
    const w = mountDetail()
    for (const i of [1, 2]) {
      expect(part(paces(w)[i], 'pace-sample').exists(), `pace ${i}`).toBe(false)
      expect(part(paces(w)[i], 'pace-team-sample').exists(), `pace ${i}`).toBe(false)
    }
  })

  it('agrees the sample\'s noun with the printed number', () => {
    const one = { ...selected, pace: { ...selected.pace, tableMinutes: { value: 12, team: 30, sampleSize: 1, teamSampleSize: 1 } } }
    const w = mountDetail({ selected: one })
    expect(part(paces(w)[0], 'pace-sample').text()).toBe('μετρήθηκε σε 1 τραπέζι')
    expect(part(paces(w)[0], 'pace-team-sample').text()).toBe('ομάδα 1 τραπέζι')
    const big = { ...selected, pace: { ...selected.pace, tableMinutes: { value: 12, team: 30, sampleSize: 1884, teamSampleSize: 1884 } } }
    expect(part(mountDetail({ selected: big }).findAll('[data-test="pace"]')[0], 'pace-sample').text()).toBe('μετρήθηκε σε 1.884 τραπέζια')
  })

  it('ROUNDS an average table time rather than flooring it: 47,6 is 48λ, and 119,9 is 2ω 00λ and not 1ω 59λ', () => {
    const w = mountDetail({
      selected: { ...selected, pace: { ...selected.pace, tableMinutes: { value: 119.9, team: 47.6, sampleSize: 14, teamSampleSize: 41 } } },
    })
    expect(part(paces(w)[0], 'pace-value').text()).toBe('2ω 00λ')
    expect(part(paces(w)[0], 'pace-team').text()).toBe('ομάδα 48λ')
  })

  it('agrees each sample\'s noun with ITS OWN number: a sample of 1 against a team of 5, and the other way round', () => {
    // Both at 1 (or both large) cannot tell which count feeds which noun; only a pair that disagrees can.
    const pair = (sampleSize, teamSampleSize) => ({ ...selected, pace: { ...selected.pace, tableMinutes: { value: 12, team: 30, sampleSize, teamSampleSize } } })
    const a = mountDetail({ selected: pair(1, 5) })
    expect(part(paces(a)[0], 'pace-sample').text()).toBe('μετρήθηκε σε 1 τραπέζι')
    expect(part(paces(a)[0], 'pace-team-sample').text()).toBe('ομάδα 5 τραπέζια')
    a.unmount()
    const b = mountDetail({ selected: pair(5, 1) })
    expect(part(paces(b)[0], 'pace-sample').text()).toBe('μετρήθηκε σε 5 τραπέζια')
    expect(part(paces(b)[0], 'pace-team-sample').text()).toBe('ομάδα 1 τραπέζι')
  })

  it('says "not measured" where no table of theirs could be timed, rather than printing a duration of zero', () => {
    const w = mountDetail({ selected: quiet })
    const first = paces(w)[0]
    expect(part(first, 'pace-value').text()).toBe('χωρίς μέτρηση')
    // The words are marked, so they may wrap; no other row of this waiter is, and a measured one never is.
    expect(paces(w).map((p) => part(p, 'pace-value').classes('bo-rep-wd__pace-value--none'))).toEqual([true, false, false])
    expect(part(first, 'pace-sample').exists()).toBe(false)
    // The team was measured, over 41 tables, and says so.
    expect(part(first, 'pace-team').text()).toBe('ομάδα 1ω 03λ')
    expect(part(first, 'pace-team-sample').text()).toBe('ομάδα 41 τραπέζια')
  })

  it('says "not measured" for a team with no timed table too', () => {
    const w = mountDetail({ selected: nothingAtAll })
    expect(part(paces(w)[0], 'pace-team').text()).toBe('ομάδα χωρίς μέτρηση')
    expect(part(paces(w)[0], 'pace-team-sample').exists()).toBe(false)
  })

  it('never prints a measured figure that is not zero as zero', () => {
    const tiny = {
      ...selected,
      pace: {
        tableMinutes: { value: 0.4, team: 0.3, sampleSize: 3, teamSampleSize: 9 },
        itemsPerGuest: { value: 0.03, team: 0.04 },
        drinksShare: { value: 0.0002, team: 0.003 },
      },
    }
    const w = mountDetail({ selected: tiny })
    expect(paces(w).map((p) => part(p, 'pace-value').text())).toEqual(['<1λ', '<0,1', '<0,1%'])
    expect(paces(w).map((p) => part(p, 'pace-team').text())).toEqual(['ομάδα <1λ', 'ομάδα <0,1', 'ομάδα 0,3%'])
  })
})

describe('WaiterDetail: the panels it reuses', () => {
  it('hands the waiter\'s hours to the shared chart, says it is theirs, and passes `hovered` straight through', () => {
    const w = mountDetail({ hovered: 13 })
    const chart = w.findAllComponents(HourChart)
    expect(chart).toHaveLength(1)
    expect(chart[0].props('buckets')).toEqual(hours)
    expect(chart[0].props('hovered')).toBe(13)
    expect(chart[0].props('note')).toBe('Μόνο Νίκος · Μέσος όρος ανά ώρα και ημέρα')
    expect(chart[0].props('emptyLabel')).toBe('Δεν υπάρχουν πωλήσεις ανά ώρα για αυτή την περίοδο')
  })

  it('re-emits the chart\'s hovered hour as its own update:hovered, once, with the hour', async () => {
    const w = mountDetail()
    await w.findAll('[data-test="bar"]')[1].trigger('click')
    expect(w.emitted('update:hovered')).toHaveLength(1)
    expect(w.emitted('update:hovered')[0]).toEqual([13])
  })

  it('hands the categories to the shared bars, titled for the waiter\'s own sales', () => {
    const w = mountDetail()
    const bars = w.findAllComponents(CategoryBars)
    expect(bars).toHaveLength(1)
    expect(bars[0].props('rows')).toEqual(categories)
    expect(bars[0].props('title')).toBe('Πωλήσεις ανά κατηγορία')
    expect(bars[0].props('subtitle')).toBe('Μόνο Νίκος · ποσοστό επί των παραπάνω πωλήσεων')
  })

  it('hands the cancellations to the shared list WITH the true total, because the cap applies here too', () => {
    const w = mountDetail()
    const list_ = w.findAllComponents(CancellationList)
    expect(list_).toHaveLength(1)
    expect(list_[0].props('rows')).toEqual(cancellations.rows)
    expect(list_[0].props('reasons')).toEqual(cancellations.reasons)
    expect(list_[0].props('otherCount')).toBe(1)
    expect(list_[0].props('totalCount')).toBe(3001)
    expect(part(w, 'capped').text()).toBe('Εμφανίζονται τα 2 πιο πρόσφατα από 3.001')
    // The summary counts the true total, and the money is the card's.
    expect(list_[0].props('summary')).toBe('3.001 είδη · €36,50')
  })

  it('has no cancellation summary where there is nothing cancelled', () => {
    const w = mountDetail({ selected: quiet })
    expect(w.findComponent(CancellationList).props('summary')).toBe('')
    expect(part(w, 'summary').exists()).toBe(false)
  })

  it('hands the open tables to the shared panel, labelled with whose they are', () => {
    const w = mountDetail()
    const open = w.findAllComponents(OpenTables)
    expect(open).toHaveLength(1)
    expect(open[0].props('data')).toEqual(openTables)
    expect(open[0].props('waiterName')).toBe('Νίκος')
    expect(part(w, 'live').text()).toBe('Μόνο Νίκος')
  })

  it('does not show a waiter with nothing open as "0 open orders"', () => {
    const w = mountDetail({ selected: quiet })
    expect(w.findComponent(OpenTables).exists()).toBe(true)
    expect(part(w, 'empty').exists()).toBe(true)
    expect(w.text()).not.toMatch(/0 παραγγελίες/)
    expect(part(w, 'tile').exists()).toBe(false)
  })
})

describe('WaiterDetail: the heading', () => {
  it('titles the page with the waiter and the period it is measured over', () => {
    const w = mountDetail()
    expect(part(w, 'title').text()).toBe('Νίκος')
    expect(part(w, 'period').text()).toBe('Αυτόν τον μήνα')
  })

  it('prints a deleted waiter as #id, in the heading and in every panel that names them', () => {
    const w = mountDetail({ selected: { ...selected, id: 54, name: '' } })
    expect(part(w, 'title').text()).toBe('#54')
    expect(w.findComponent(HourChart).props('note')).toBe('Μόνο #54 · Μέσος όρος ανά ώρα και ημέρα')
    expect(w.findComponent(CategoryBars).props('subtitle')).toBe('Μόνο #54 · ποσοστό επί των παραπάνω πωλήσεων')
    expect(part(w, 'live').text()).toBe('Μόνο #54')
  })
})

describe('WaiterDetail: nobody selected', () => {
  it('renders the empty state, and no cards, chart, pace or live panel', () => {
    const w = mountDetail({ selected: null })
    expect(part(w, 'empty').text()).toBe('Επιλέξτε σερβιτόρο για να δείτε τα στοιχεία')
    expect(cards(w)).toHaveLength(0)
    expect(w.findComponent(KpiRow).exists()).toBe(false)
    for (const c of [HourChart, CategoryBars, CancellationList, OpenTables]) expect(w.findComponent(c).exists(), c.__name).toBe(false)
    expect(paces(w)).toHaveLength(0)
    expect(part(w, 'title').exists()).toBe(false)
    expect(w.text()).not.toMatch(/ζωντανά|0 παραγγελ/)
    // The list is still there to pick from, and nothing in it is pressed.
    expect(people(w)).toHaveLength(4)
    expect(people(w).map((p) => p.attributes('aria-pressed'))).toEqual(['false', 'false', 'false', 'false'])
    noBrokenFigure(w.text())
  })

  it('says there is nobody to pick, rather than "pick somebody", when the list is empty too', () => {
    const w = mountDetail({ list: [], selected: null })
    expect(part(w, 'empty').text()).toBe('Δεν υπάρχουν πωλήσεις σερβιτόρων για αυτή την περίοδο')
    expect(people(w)).toHaveLength(0)
    expect(cards(w)).toHaveLength(0)
  })

  it('still lets the owner pick when a waiter is chosen and then nobody is', async () => {
    const w = mountDetail()
    await w.setProps({ selected: null })
    await flushPromises()
    await people(w)[0].trigger('click')
    expect(w.emitted('pick')[0]).toEqual([7])
  })
})

describe('WaiterDetail: a waiter with no sales', () => {
  it('renders zeroes and a 0% share, with no NaN, Infinity or null anywhere in the output', () => {
    const w = mountDetail({ selected: quiet })
    expect(cards(w).map((c) => part(c, 'value').text())).toEqual(['€0,00', '0', '0', '€0,00', '€0,00', '€0,00'])
    expect(cards(w).slice(0, 3).map((c) => part(c, 'delta').text())).toEqual(['0% της ομάδας', '0% της ομάδας', '0% της ομάδας'])
    expect(part(cards(w)[5], 'delta').text()).toBe('0% της ομάδας')
    // No tables, so no guests per table to divide: 0, not NaN.
    expect(part(cards(w)[2], 'vs').text()).toBe('0,0 ανά τραπέζι')
    // And nothing divides by a zero own-sales figure for the cancelled card.
    expect(part(cards(w)[5], 'vs').text()).toBe('0,0% των παραπάνω πωλήσεων')
    expect(paces(w).map((p) => part(p, 'pace-value').text())).toEqual(['χωρίς μέτρηση', '0,0', '0%'])
    noBrokenFigure(w.text())
  })

  it('does not call a waiter who sold nothing but cancelled something "0,0%" of their sales: there is nothing to compare with', () => {
    const allCancelled = {
      ...quiet,
      kpis: { ...quiet.kpis, cancelledAmount: { value: 18, team: 210.4, kind: 'share' } },
    }
    const w = mountDetail({ selected: allCancelled })
    expect(part(cards(w)[5], 'value').text()).toBe('€18,00')
    expect(part(cards(w)[5], 'vs').text()).toBe('χωρίς σύγκριση')
    expect(part(cards(w)[5], 'delta').text()).toBe('9% της ομάδας')
    expect(w.text()).not.toContain('0,0% των πωλήσεων')
    noBrokenFigure(w.text())
  })

  it('prints 0% for a share of a team that sold nothing either, from the guard and not from 0 / 0', () => {
    const w = mountDetail({ list: [], selected: nothingAtAll })
    expect(cards(w).slice(0, 3).map((c) => part(c, 'delta').text())).toEqual(['0% της ομάδας', '0% της ομάδας', '0% της ομάδας'])
    expect(part(cards(w)[5], 'delta').text()).toBe('0% της ομάδας')
    expect(cards(w).map((c) => part(c, 'vs').text())).toEqual([
      'ομάδα €0,00',
      'ομάδα 0',
      '0,0 ανά τραπέζι',
      'μέσος όρος της ομάδας €0,00',
      '0 πελάτες σε τραπέζια με φαγητό · μέσος όρος της ομάδας €0,00',
      '0,0% των παραπάνω πωλήσεων',
    ])
    expect(paces(w).map((p) => part(p, 'pace-team').text())).toEqual(['ομάδα χωρίς μέτρηση', 'ομάδα 0,0', 'ομάδα 0%'])
    noBrokenFigure(w.text())
  })

  it('prints 0% rather than a share of nothing when the team total is zero but the waiter\'s figure is not', () => {
    // Not a payload the API can send (a waiter's sales are part of the team's), and so the one place the guard is the
    // only thing between a division by zero and the screen: 2 / 0 is Infinity, which the percentage formatter would
    // turn into "<0,1%" if the guard did not hand it a zero first.
    const odd = {
      ...selected,
      kpis: { ...selected.kpis, tables: { value: 2, team: 0, kind: 'share' }, cancelledAmount: { value: 5, team: 0, kind: 'share' } },
    }
    const w = mountDetail({ selected: odd })
    expect(part(cards(w)[1], 'delta').text()).toBe('0% της ομάδας')
    expect(part(cards(w)[5], 'delta').text()).toBe('0% της ομάδας')
    noBrokenFigure(w.text())
  })

  it('prints the same zeroes for a payload whose numbers arrive as strings or nulls, without a NaN', () => {
    const odd = {
      ...quiet,
      kpis: Object.fromEntries(Object.entries(quiet.kpis).map(([k, v]) => [k, { ...v, value: null, team: '0' }])),
    }
    const w = mountDetail({ list: [{ ...list[0], share: null, sales: null, tables: null, guests: null }], selected: odd })
    noBrokenFigure(w.text())
  })

  it('renders every other state of this component without a NaN either', () => {
    for (const over of [{}, { selected: null }, { selected: { ...selected, id: 54, name: '' } }, { list: [] }]) {
      noBrokenFigure(mountDetail(over).text())
      wrapper.unmount()
      wrapper = undefined
    }
  })
})
