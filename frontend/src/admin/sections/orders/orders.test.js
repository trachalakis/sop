import { describe, it, expect } from 'vitest'
import {
  eur, eur0, statusPill, kpiCards, rowView, emptyNote, moreLabel, shownNote, shiftDay, dayFullOf,
} from './orders.js'

const kpis = (o = {}) => ({
  orders: 12, sales: 1262.4, averageOrder: 126.24, notPaid: 0, paidCount: 10, unpaidCount: 0, voidedCount: 0, ...o,
})
const row = (o = {}) => ({
  id: 5, no: '#5', kind: 'table', where: 'Τραπέζι 4', waiter: 'Μαρία', items: 3, total: 24.5, status: 'paid',
  createdAt: '2026-10-31T20:15:00+02:00', tradingDay: '2026-10-31', ...o,
})

describe('money', () => {
  it('formats cents and rounded euros', () => {
    expect(eur(24.5)).toBe('€24.50')
    expect(eur(0)).toBe('€0.00')
    expect(eur0(1262.4)).toBe('€1,262')
    expect(eur0(0.4)).toBe('€0')
  })
})

describe('statusPill', () => {
  it('maps each status to text and tone', () => {
    expect(statusPill('paid')).toEqual({ text: 'Πληρωμένη', tone: 'ok' })
    expect(statusPill('unpaid')).toEqual({ text: 'Ανεξόφλητη', tone: 'warn' })
    expect(statusPill('voided')).toEqual({ text: 'Ακυρωμένη', tone: 'muted' })
  })
})

describe('kpiCards', () => {
  it('builds the four cards for one day', () => {
    const c = kpiCards(kpis(), true)
    expect(c.map((x) => x.label)).toEqual(['Παραγγελίες', 'Πωλήσεις', 'Μέση αξία', 'Ανεξόφλητες'])
    expect(c[0].value).toBe('12')
    expect(c[0].note).toBe('μέχρι τώρα σήμερα')
    expect(c[1].value).toBe('€1,262')
    expect(c[1].note).toBe('10 πληρωμένες παραγγελίες')
    expect(c[2].value).toBe('€126.24')
    expect(c[2].note).toBe('ανά πληρωμένη παραγγελία')
    expect(c[3]).toMatchObject({ value: '—', note: 'όλα εξοφλημένα', tone: 'muted' })
  })
  it('names voided orders and the unpaid sum', () => {
    const c = kpiCards(kpis({ voidedCount: 2, unpaidCount: 3, notPaid: 80, paidCount: 1 }), true)
    expect(c[0].note).toBe('2 ακυρωμένες, εκτός πωλήσεων')
    expect(c[1].note).toBe('1 πληρωμένη παραγγελία')
    expect(c[3]).toMatchObject({ value: '€80.00', note: '3 ανοιχτές · εκτός πωλήσεων', tone: 'warn' })
  })
  it('words a past day and dashes a missing average', () => {
    const c = kpiCards(kpis(), false)
    expect(c[0].note).toBe('εκείνη την ημέρα')
    expect(c[2].note).toBe('ανά πληρωμένη παραγγελία')
    expect(kpiCards(kpis({ averageOrder: null, paidCount: 0 }), true)[2].value).toBe('—')
  })
})

describe('day keys', () => {
  it('shifts across months and years without a clock', () => {
    expect(shiftDay('2026-10-31', 1)).toBe('2026-11-01')
    expect(shiftDay('2026-01-01', -1)).toBe('2025-12-31')
    expect(shiftDay('2026-03-29', 1)).toBe('2026-03-30') // the DST night
  })
  it('names a day in full', () => {
    expect(dayFullOf('2026-10-31')).toBe('Σάββατο 31 Οκτωβρίου 2026')
    expect(dayFullOf('nope')).toBe('')
  })
})

describe('rowView', () => {
  it('shows the time of an order of the day', () => {
    const v = rowView(row())
    expect(v).toMatchObject({ no: '#5', where: 'Τραπέζι 4', waiter: 'Μαρία', items: '3', total: '€24.50', time: '20:15', nextDay: false, tint: false, totalMuted: false })
    expect(v.status.tone).toBe('ok')
  })
  it('flags an after-midnight order as the next calendar day', () => {
    const v = rowView(row({ createdAt: '2026-10-31T00:30:00+02:00', tradingDay: '2026-10-30' }))
    expect(v.time).toBe('00:30')
    expect(v.nextDay).toBe(true)
  })
  it('tints unpaid and mutes voided', () => {
    expect(rowView(row({ status: 'unpaid' })).tint).toBe(true)
    expect(rowView(row({ status: 'voided' })).totalMuted).toBe(true)
  })
})

describe('copy helpers', () => {
  it('empty note by kind', () => {
    expect(emptyNote('all')).toMatch(/Δεν καταγράφηκε/)
    expect(emptyNote('table')).toMatch(/Δοκιμάστε/)
  })
  it('more label is capped at the page size', () => {
    expect(moreLabel(100, 40, 40)).toBe('Εμφάνιση 40 ακόμη')
    expect(moreLabel(50, 40, 40)).toBe('Εμφάνιση 10 ακόμη')
  })
  it('shown note', () => {
    expect(shownNote(40, 100)).toMatch(/εμφανίζονται 40 από 100/)
    expect(shownNote(1, 1)).toMatch(/1 παραγγελία$/)
    expect(shownNote(5, 5)).toMatch(/5 παραγγελίες$/)
  })
})
