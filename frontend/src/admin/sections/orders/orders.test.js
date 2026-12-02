import { describe, it, expect } from 'vitest'
import {
  eur, eur0, statusPill, kpiCards, rowView, emptyNote, moreLabel, shownNote, rangeLine, tradingDayOf,
} from './orders.js'

const NOW = '2026-10-31T21:30:00+02:00'
const kpis = (o = {}) => ({
  orders: 12, sales: 1262.4, averageOrder: 126.24, salesPerDay: null, notPaid: 0, paidCount: 10,
  unpaidCount: 0, voidedCount: 0, tradingDays: 1, ...o,
})
const single = { singleDay: true, toToday: true, from: '2026-10-31', to: '2026-10-31', days: 1 }
const span = { singleDay: false, toToday: true, from: '2026-10-25', to: '2026-10-31', days: 7 }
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
    const c = kpiCards(kpis(), single)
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
    const c = kpiCards(kpis({ voidedCount: 2, unpaidCount: 3, notPaid: 80, paidCount: 1 }), single)
    expect(c[0].note).toBe('2 ακυρωμένες, εκτός πωλήσεων')
    expect(c[1].note).toBe('1 πληρωμένη παραγγελία')
    expect(c[3]).toMatchObject({ value: '€80.00', note: '3 ανοιχτές · εκτός πωλήσεων', tone: 'warn' })
  })
  it('adds the per-day note on a range and dashes a missing average', () => {
    const c = kpiCards(kpis({ salesPerDay: 210.5, tradingDays: 6 }), span)
    expect(c[0].note).toBe('σε 6 ημέρες λειτουργίας')
    expect(c[2].note).toBe('€211/ημέρα')
    expect(kpiCards(kpis({ averageOrder: null, paidCount: 0 }), single)[2].value).toBe('—')
  })
})

describe('rangeLine', () => {
  it('describes a day and a span', () => {
    expect(rangeLine(single)).toMatch(/^Σήμερα · /)
    expect(rangeLine(span)).toMatch(/· 7 ημέρες$/)
  })
})

describe('tradingDayOf', () => {
  it('belongs to the previous day before 05:00 Athens', () => {
    expect(tradingDayOf('2026-11-01T01:00:00+02:00')).toBe('2026-10-31')
    expect(tradingDayOf('2026-11-01T06:00:00+02:00')).toBe('2026-11-01')
  })
})

describe('rowView', () => {
  it('says Σήμερα for the current trading day', () => {
    const v = rowView(row(), NOW)
    expect(v).toMatchObject({ no: '#5', where: 'Τραπέζι 4', waiter: 'Μαρία', items: '3', total: '€24.50', time: '20:15', dayLabel: 'Σήμερα', whenShort: 'Σήμερα 20:15', tint: false, totalMuted: false })
    expect(v.status.tone).toBe('ok')
  })
  it('labels a past day', () => {
    const v = rowView(row({ tradingDay: '2026-10-29', createdAt: '2026-10-29T13:05:00+02:00' }), NOW)
    expect(v.dayLabel).not.toBe('Σήμερα')
    expect(v.dayLabel).toMatch(/29/)
    expect(v.whenShort).toMatch(/^29 .* 13:05$/)
  })
  it('keeps an after-midnight order on its previous trading day', () => {
    const v = rowView(row({ createdAt: '2026-10-31T00:30:00+02:00', tradingDay: '2026-10-30' }), NOW)
    expect(v.time).toBe('00:30')
    expect(v.dayLabel).not.toBe('Σήμερα')
    expect(v.dayLabel).toMatch(/30/)
  })
  it('tints unpaid and mutes voided', () => {
    expect(rowView(row({ status: 'unpaid' }), NOW).tint).toBe(true)
    expect(rowView(row({ status: 'voided' }), NOW).totalMuted).toBe(true)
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
