import { describe, it, expect } from 'vitest'
import { whole, rangeText, moneyRange, kg, pct, missOf, trendText, weightPct, signedWhole, kpiTiles, bookingsLine, settingsLine, ticketLines, printable } from './predict.js'

describe('predict formatting', () => {
  it('rounds covers and ranges to whole numbers', () => {
    expect(whole(212.6)).toBe('213')
    expect(whole(null)).toBe('—')
    expect(rangeText({ value: 210.4, low: 160.2, high: 1260.7 })).toBe('160–1.261')
    expect(rangeText(null)).toBe('')
    expect(moneyRange({ value: 5000, low: 4100.4, high: 5900.6 })).toBe('€4.100–€5.901')
  })
  it('kg has one decimal, miss percentages are shown as given', () => {
    expect(kg(2.345)).toBe('2,3 kg')
    expect(kg(null)).toBe('')
    expect(pct(14.3)).toBe('14,3%')
    expect(pct(null)).toBe('—')
  })
  it('miss is relative to the actual', () => {
    expect(missOf(110, 100)).toBe(10)
    expect(missOf(0, 0)).toBe(0)
    expect(missOf(5, 0)).toBe(100)
    expect(missOf(null, 3)).toBeNull()
  })
  it('trend, weights and adjustments are signed in plain percentages', () => {
    expect(trendText(1.08)).toBe('+8%')
    expect(trendText(0.95)).toBe('−5%')
    expect(trendText(1)).toBe('0%')
    expect(weightPct(0.2222)).toBe('22%')
    expect(signedWhole(3.4)).toBe('+3')
    expect(signedWhole(-2.6)).toBe('−3')
    expect(signedWhole(0.2)).toBe('0')
  })
})

describe('kpiTiles', () => {
  const day = {
    forecast: {
      covers: { value: 200.4, low: 150, high: 250.6 },
      sales: { value: 5000, low: 4000, high: 6000 },
      takeAway: { value: 300, low: 240, high: 360 },
      perCover: { value: 24.95, low: 20, high: 30 },
    },
    actual: { covers: 180, sales: 4500, takeAway: 0, perCover: 25 },
  }
  it('shows value + range, and the actual with the miss on a past day', () => {
    const [covers, sales] = kpiTiles(day)
    expect(covers).toMatchObject({ value: '200', range: '150–251', actual: '180', miss: '11,3%' })
    expect(sales.value).toBe('€5.000')
    expect(sales.actual).toBe('€4.500')
  })
  it('no forecast: dashes, but the actual stays', () => {
    const tiles = kpiTiles({ forecast: null, actual: day.actual })
    expect(tiles[0]).toMatchObject({ value: '—', range: '', actual: '180', miss: null })
  })
})

describe('how-it-was-worked-out lines', () => {
  it('says whether the bookings moved the forecast', () => {
    expect(bookingsLine({ booked: 40, usual: 30.4, applied: true, adjustment: 4.8 })).toContain('+5')
    expect(bookingsLine({ booked: 40, usual: 30.4, applied: false, adjustment: 0 })).toContain('Δεν έγινε')
    expect(bookingsLine(null)).toBe('')
  })
  it('words the settings plainly', () => {
    const line = settingsLine({ weeks: 8, trendDays: 7, reservationWeight: 0.5 })
    expect(line).toContain('8')
    expect(line).toContain('7')
    expect(line).toContain('50%')
    expect(settingsLine(null)).toBe('')
  })
})

describe('ticketLines', () => {
  const data = {
    dateLabel: 'Σάββατο 12 Δεκεμβρίου 2026',
    day: {
      sections: [
        { name: 'Ορεκτικά', items: [{ name: 'Χωριάτικη', count: 12.6 }, { name: 'Τζατζίκι', count: 0.4 }] },
        { name: 'Γλυκά', items: [{ name: 'Μπακλαβάς', count: 0.3 }] },
      ],
    },
  }
  it('title, date, then non-zero items per section; empty sections skipped', () => {
    const lines = ticketLines(data)
    expect(lines[0]).toEqual({ kind: 'title', text: 'ΠΡΟΒΛΕΨΗ' })
    expect(lines[1]).toEqual({ kind: 'sub', text: 'Σάββατο 12 Δεκεμβρίου 2026' })
    expect(lines.filter((l) => l.kind === 'heading').map((l) => l.text)).toEqual(['Ορεκτικά'])
    expect(lines.filter((l) => l.kind === 'item')).toEqual([{ kind: 'item', name: 'Χωριάτικη', qty: 'x13' }])
    expect(printable(data)).toBe(true)
    expect(printable({ day: { sections: [] } })).toBe(false)
  })
})
