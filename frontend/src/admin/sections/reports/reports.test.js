import { describe, it, expect } from 'vitest'
import { t, plural } from '../../lib/i18n.js'
import {
  money, money0, percent, count, decimal, delta, axisStep, axisLabel, barHeights, shareWidth, periodLabel, elapsedText, waiterName,
  sharePercent, sharePercent1, averageMinutes,
} from './reports.js'

describe('money', () => {
  it('is Greek: euro first, comma decimal, dot between thousands', () => {
    expect(money(28.22)).toBe('€28,22')
    expect(money(1234.5)).toBe('€1.234,50')
    expect(money(1234567.891)).toBe('€1.234.567,89')
  })

  it('renders zero as a figure, never an empty string, and absent input as zero', () => {
    expect(money(0)).toBe('€0,00')
    expect(money(null)).toBe('€0,00')
    expect(money(undefined)).toBe('€0,00')
    expect(money('12.5')).toBe('€12,50')
  })

  it('puts the sign before the euro, and never prints a negative zero', () => {
    expect(money(-5)).toBe('-€5,00')
    expect(money(-1234.5)).toBe('-€1.234,50')
    expect(money(-0.001)).toBe('€0,00')
  })
})

describe('money0', () => {
  it('drops the cents and rounds half away from zero', () => {
    expect(money0(1234.5)).toBe('€1.235')
    expect(money0(12.4)).toBe('€12')
    expect(money0(0)).toBe('€0')
    expect(money0(-1234.5)).toBe('-€1.235')
    expect(money0(null)).toBe('€0')
  })

  it('never prints a negative zero: a sign belongs only to an amount that survives rounding', () => {
    expect(money0(-0.4)).toBe('€0')
    expect(money0(-0.5)).toBe('-€1')
  })
})

describe('percent', () => {
  it('takes a ratio and writes a Greek percentage', () => {
    expect(percent(0.123)).toBe('12%')
    expect(percent(0.1234, 1)).toBe('12,3%')
    expect(percent(1.5)).toBe('150%')
    expect(percent(0)).toBe('0%')
    expect(percent(-0.05)).toBe('-5%')
    expect(percent(-0.001)).toBe('0%')
  })

  it('never prints NaN or Infinity', () => {
    expect(percent(NaN)).toBe('0%')
    expect(percent(Infinity)).toBe('0%')
    expect(percent(null)).toBe('0%')
  })
})

describe('count and decimal', () => {
  it('count groups thousands with a dot and has no decimals', () => {
    expect(count(3001)).toBe('3.001')
    expect(count(200)).toBe('200')
    expect(count(1234567)).toBe('1.234.567')
    expect(count(null)).toBe('0')
  })

  it('count keeps the sign of a negative', () => {
    expect(count(-1)).toBe('-1')
    expect(count(-1234)).toBe('-1.234')
    expect(count(-0.4)).toBe('0')
  })

  it('decimal writes a comma and a fixed number of digits', () => {
    expect(decimal(2.6)).toBe('2,6')
    expect(decimal(3)).toBe('3,0')
    expect(decimal(0.333, 2)).toBe('0,33')
    expect(decimal(NaN)).toBe('0,0')
  })

  it('decimal keeps the sign of a negative, and never prints a negative zero', () => {
    expect(decimal(-2.6)).toBe('-2,6')
    expect(decimal(-0.04)).toBe('0,0')
    expect(decimal(-0.0001, 0)).toBe('0')
    expect(decimal(-0.05)).toBe('-0,1')
  })
})

describe('delta', () => {
  it('a null comparison is the no-comparison text and neutral, never NaN, infinity or +100%', () => {
    for (const comparison of [null, undefined, NaN, Infinity]) {
      expect(delta(500, comparison, 'sales')).toEqual({ text: 'χωρίς σύγκριση', tone: 'neutral' })
    }
    expect(delta(0, null, 'sales')).toEqual({ text: 'χωρίς σύγκριση', tone: 'neutral' })
    expect(delta(500, null, 'cancelledAmount')).toEqual({ text: 'χωρίς σύγκριση', tone: 'neutral' })
  })

  it('a comparison of zero cannot be a percentage: something against nothing is not +∞', () => {
    expect(delta(50, 0, 'sales')).toEqual({ text: 'χωρίς σύγκριση', tone: 'neutral' })
    expect(delta(0, 0, 'sales')).toEqual({ text: '0%', tone: 'neutral' })
  })

  it('more sales is good and fewer is bad', () => {
    expect(delta(120, 100, 'sales')).toEqual({ text: '+20%', tone: 'good' })
    expect(delta(80, 100, 'sales')).toEqual({ text: '-20%', tone: 'bad' })
    expect(delta(0, 100, 'sales')).toEqual({ text: '-100%', tone: 'bad' })
  })

  it('is metric-aware: the same +20% is bad for cancellations and the same -20% is good', () => {
    expect(delta(120, 100, 'cancelledAmount')).toEqual({ text: '+20%', tone: 'bad' })
    expect(delta(80, 100, 'cancelledAmount')).toEqual({ text: '-20%', tone: 'good' })
    expect(delta(120, 100, 'cancelledCount')).toEqual({ text: '+20%', tone: 'bad' })
    expect(delta(80, 100, 'cancelledCount')).toEqual({ text: '-20%', tone: 'good' })
  })

  it('every measured and derived figure of the screen reads up as good', () => {
    for (const metric of ['sales', 'tableSales', 'tables', 'guestSales', 'guests', 'perTable', 'perGuest']) {
      expect(delta(150, 100, metric), metric).toEqual({ text: '+50%', tone: 'good' })
      expect(delta(50, 100, metric), metric).toEqual({ text: '-50%', tone: 'bad' })
    }
  })

  it('a metric it does not know, or none, throws: a typo must not become a figure that is shown but never coloured', () => {
    expect(() => delta(120, 100, 'mystery')).toThrow(/mystery/)
    expect(() => delta(80, 100)).toThrow()
    // avgPerTable is the el.js copy key, not a name in the payload
    expect(() => delta(150, 100, 'avgPerTable')).toThrow()
    // a name inherited from Object.prototype is not a metric either
    expect(() => delta(150, 100, 'toString')).toThrow()
  })

  it('the metric is checked before the comparison, so a typo fails on a custom range too, which has none', () => {
    expect(() => delta(500, null, 'mystery')).toThrow()
    expect(() => delta(500, undefined, 'mystery')).toThrow()
    expect(() => delta(500, NaN)).toThrow()
    expect(() => delta(500, 0, 'mystery')).toThrow()
    expect(() => delta(null, null, 'mystery')).toThrow()
    expect(delta(500, null, 'sales')).toEqual({ text: 'χωρίς σύγκριση', tone: 'neutral' })
  })

  it('a negative comparison is measured against its size, not its sign', () => {
    // (-5 - -10) / |-10| = +50%: dividing by the signed -10 would read -50% and call a recovery bad
    expect(delta(-5, -10, 'sales')).toEqual({ text: '+50%', tone: 'good' })
    expect(delta(-15, -10, 'sales')).toEqual({ text: '-50%', tone: 'bad' })
  })

  it('a value that is not a number is no comparison, not a fall of 100%', () => {
    for (const value of [null, undefined, NaN, Infinity, 'abc']) {
      expect(delta(value, 100, 'sales'), String(value)).toEqual({ text: 'χωρίς σύγκριση', tone: 'neutral' })
      expect(delta(value, 100, 'cancelledAmount'), String(value)).toEqual({ text: 'χωρίς σύγκριση', tone: 'neutral' })
    }
    expect(delta(0, 100, 'sales')).toEqual({ text: '-100%', tone: 'bad' })
  })

  it('caps the text at 999% for the narrow chip and leaves the tone alone', () => {
    expect(delta(1099, 100, 'sales')).toEqual({ text: '+999%', tone: 'good' })
    expect(delta(1100, 100, 'sales')).toEqual({ text: '>+999%', tone: 'good' })
    expect(delta(1, 1e-9, 'sales')).toEqual({ text: '>+999%', tone: 'good' })
    expect(delta(15, 0.1, 'cancelledAmount')).toEqual({ text: '>+999%', tone: 'bad' })
    expect(delta(-1100, 100, 'sales')).toEqual({ text: '<-999%', tone: 'bad' })
    expect(delta(-1100, 100, 'cancelledAmount')).toEqual({ text: '<-999%', tone: 'good' })
    expect(delta(-899, 100, 'sales')).toEqual({ text: '-999%', tone: 'bad' })
  })

  it('a change that rounds to nothing is flat and neutral, with no sign and no "-0%"', () => {
    expect(delta(100.4, 100, 'sales')).toEqual({ text: '0%', tone: 'neutral' })
    expect(delta(99.6, 100, 'sales')).toEqual({ text: '0%', tone: 'neutral' })
    expect(delta(99.6, 100, 'cancelledAmount')).toEqual({ text: '0%', tone: 'neutral' })
    expect(delta(100.6, 100, 'sales')).toEqual({ text: '+1%', tone: 'good' })
  })
})

describe('axisStep', () => {
  it('climbs the design ladder, 100 then 200 then 500 then 1000, on its boundaries', () => {
    expect(axisStep(0)).toBe(100)
    expect(axisStep(60)).toBe(100)
    expect(axisStep(400)).toBe(100)
    expect(axisStep(401)).toBe(200)
    expect(axisStep(800)).toBe(200)
    expect(axisStep(801)).toBe(500)
    expect(axisStep(2000)).toBe(500)
    expect(axisStep(2001)).toBe(1000)
    expect(axisStep(41230)).toBe(1000)
  })

  it('does not choke on garbage', () => {
    expect(axisStep(NaN)).toBe(100)
    expect(axisStep(-50)).toBe(100)
    expect(axisStep(null)).toBe(100)
  })
})

describe('axisLabel', () => {
  it('writes thousands as K with a Greek decimal comma', () => {
    expect(axisLabel(0)).toBe('0')
    expect(axisLabel(50)).toBe('50')
    expect(axisLabel(500)).toBe('500')
    expect(axisLabel(1000)).toBe('1K')
    expect(axisLabel(1500)).toBe('1,5K')
    expect(axisLabel(12000)).toBe('12K')
  })
})

describe('barHeights', () => {
  it('scales to the axis top, which is the tallest bucket rounded up to the step, not to the tallest bucket', () => {
    // max 900 -> step 500 -> top 1000. Scaled to 900 the 250 would be 50px and the tallest 180px.
    expect(barHeights([0, 1, 250, 900], 180)).toEqual({ heights: [0, 2, 45, 162], top: 1000, mid: 500 })
  })

  it('keeps a non-zero bucket visible at 2px, however small, and an empty hour is a zero-height bar, not a 2px stub', () => {
    // 1 of 1000 is 0.18px: rounded it vanishes, and only the minimum keeps it. 0 is 0: the restaurant opens at 05:00,
    // and a stub in every closed hour would imply sales that did not happen. One fixture holds both on purpose: with
    // only zeros, or only tiny buckets, the two branches could not be told apart.
    const { heights } = barHeights([0, 1, 1000], 180)
    expect(heights).toEqual([0, 2, 180])
  })

  it('uses the pixel height it is given, and the lower rungs of the ladder', () => {
    expect(barHeights([30, 90, 60], 180)).toEqual({ heights: [54, 162, 108], top: 100, mid: 50 })
    expect(barHeights([100, 200], 160)).toEqual({ heights: [80, 160], top: 200, mid: 100 })
    expect(barHeights([300, 150], 160)).toEqual({ heights: [160, 80], top: 300, mid: 150 })
  })

  it('the top rung gives thousands', () => {
    expect(barHeights([3000, 1500, 0], 180)).toEqual({ heights: [180, 90, 0], top: 3000, mid: 1500 })
    expect(barHeights([2500], 180)).toEqual({ heights: [150], top: 3000, mid: 1500 })
  })

  it('a period with no sales still has an axis, and an empty list has no bars', () => {
    expect(barHeights([0, 0, 0], 180)).toEqual({ heights: [0, 0, 0], top: 100, mid: 50 })
    expect(barHeights([], 180)).toEqual({ heights: [], top: 100, mid: 50 })
  })

  it('treats a negative or missing bucket as zero, and keeps a tiny non-zero one at 2px beside them', () => {
    expect(barHeights([-20, null, 100], 100).heights).toEqual([0, 0, 100])
    expect(barHeights([-20, null, 0.1, 100], 100).heights).toEqual([0, 0, 2, 100])
  })
})

describe('shareWidth', () => {
  it('is the rounded percentage of the whole, as a CSS width', () => {
    expect(shareWidth(50, 200)).toBe('25%')
    expect(shareWidth(1, 3)).toBe('33%')
    expect(shareWidth(2, 3)).toBe('67%')
    expect(shareWidth(0, 10)).toBe('0%')
  })

  it('has no division by zero, and is clamped to the track', () => {
    expect(shareWidth(5, 0)).toBe('0%')
    expect(shareWidth(5, null)).toBe('0%')
    expect(shareWidth(NaN, 10)).toBe('0%')
    expect(shareWidth(-5, 10)).toBe('0%')
    expect(shareWidth(300, 200)).toBe('100%')
  })
})

describe('periodLabel', () => {
  it('is the label the API wrote for a whole period', () => {
    expect(periodLabel({ label: 'Τρί 20 Οκτ 2026 · μέχρι τώρα', truncatedAt: null, reportable: true })).toBe('Τρί 20 Οκτ 2026 · μέχρι τώρα')
  })

  it('says from when a range that reaches before the cutoff is actually measured', () => {
    const period = { label: '1 Δεκ 2023 – 31 Ιαν 2024', truncatedAt: '2024-01-01T00:00:00+02:00', reportable: true }
    expect(periodLabel(period)).toBe('1 Δεκ 2023 – 31 Ιαν 2024 · μετρά από 01/01/2024')
  })

  it('leaves the label of an unreportable period alone: the empty state explains it', () => {
    expect(periodLabel({ label: '5 – 9 Μαΐ 2023', truncatedAt: null, reportable: false })).toBe('5 – 9 Μαΐ 2023')
  })

  it('is empty before there is a period', () => {
    expect(periodLabel(null)).toBe('')
    expect(periodLabel(undefined)).toBe('')
  })
})

describe('elapsedText', () => {
  it('minutes, then hours and padded minutes, then days', () => {
    expect(elapsedText(0)).toBe('0 λ')
    expect(elapsedText(34)).toBe('34 λ')
    expect(elapsedText(59)).toBe('59 λ')
    expect(elapsedText(60)).toBe('1ω 00λ')
    expect(elapsedText(70)).toBe('1ω 10λ')
    expect(elapsedText(1439)).toBe('23ω 59λ')
    expect(elapsedText(1440)).toBe('1 ημ. 0ω')
    expect(elapsedText(1500)).toBe('1 ημ. 1ω')
  })

  it('an order left open since May is days, not 230000 minutes', () => {
    expect(elapsedText(230000)).toBe('159 ημ. 17ω')
  })

  it('does not choke on garbage', () => {
    expect(elapsedText(NaN)).toBe('0 λ')
    expect(elapsedText(-5)).toBe('0 λ')
    expect(elapsedText(null)).toBe('0 λ')
  })
})

describe('sharePercent', () => {
  // The fixtures of the category bars (a share beside an amount) and of the per-waiter picker, chips and pace rows.
  it('is a whole percent from half a percent up, a decimal under it, and "<0,1%" under 0,05%', () => {
    expect([0.9955, 0.0049, 0.001, 0.00004, 0].map(sharePercent)).toEqual(['100%', '0,5%', '0,1%', '<0,1%', '0%'])
    expect([0.4329, 0.3212, 0.2456, 0.0003, 0.0002, 0.003].map(sharePercent)).toEqual(['43%', '32%', '25%', '<0,1%', '<0,1%', '0,3%'])
  })

  it('draws the edges where the graduation changes', () => {
    expect(sharePercent(0.005)).toBe('1%')
    expect(sharePercent(0.00499)).toBe('0,5%')
    expect(sharePercent(0.0005)).toBe('0,1%')
    expect(sharePercent(0.00049)).toBe('<0,1%')
  })

  it('only a true zero, or a figure that is not a positive number, is a flat 0%', () => {
    expect([0, null, NaN, Infinity, -0.4].map(sharePercent)).toEqual(['0%', '0%', '0%', '0%', '-40%'])
  })
})

describe('sharePercent1', () => {
  it('always has its decimal, and a positive share too small for one is "<0,1%"', () => {
    expect([0.028, 0.5, 1, 0.00004, 0.0004].map(sharePercent1)).toEqual(['2,8%', '50,0%', '100,0%', '<0,1%', '<0,1%'])
    expect(sharePercent1(0)).toBe('0,0%')
    expect([null, NaN, Infinity].map(sharePercent1)).toEqual(['0,0%', '0,0%', '0,0%'])
  })
})

describe('averageMinutes', () => {
  it('rounds to the nearest minute, where elapsedText floors', () => {
    expect(averageMinutes(47.6)).toBe('48 λ')
    expect(averageMinutes(47.4)).toBe('47 λ')
    expect(averageMinutes(63.2)).toBe('1ω 03λ')
    expect(averageMinutes(119.9)).toBe('2ω 00λ')
    expect(averageMinutes(59.5)).toBe('1ω 00λ')
    expect(elapsedText(47.6)).toBe('47 λ')
  })

  it('never prints a measured figure as zero: under half a minute is "<1 λ", and from half a minute it is 1 λ', () => {
    expect(averageMinutes(0.4)).toBe('<1 λ')
    expect(averageMinutes(0.49)).toBe('<1 λ')
    expect(averageMinutes(0.5)).toBe('1 λ')
    expect(averageMinutes(0.7)).toBe('1 λ')
  })

  it('writes an unmeasured or broken figure as 0 λ, without NaN', () => {
    expect([0, null, NaN, -5].map(averageMinutes)).toEqual(['0 λ', '0 λ', '0 λ', '0 λ'])
  })
})

describe('waiterName', () => {
  it('shows the name, and #id for a waiter whose user row is gone', () => {
    expect(waiterName('Μαρία', 3)).toBe('Μαρία')
    expect(waiterName('', 54)).toBe('#54')
  })

  it('a deleted waiter with no id to show and an order nobody keyed are different words', () => {
    expect(waiterName('', null)).toBe('Διαγραμμένος σερβιτόρος')
    expect(waiterName(null, null)).toBe('Χωρίς σερβιτόρο')
    expect(waiterName(null, 5)).toBe('Χωρίς σερβιτόρο')
  })
})

// The copy the later tasks render. Literals, not el.js expressions: a test that derives its expectation from the
// key it renders proves only that t() is deterministic.
describe('the reports copy', () => {
  const cases = [
    ['reports.title', 'Αναφορές'],
    ['reports.delta.none', 'χωρίς σύγκριση'],
    ['reports.waiter.deleted', 'Διαγραμμένος σερβιτόρος'],
    ['reports.waiter.nobody', 'Χωρίς σερβιτόρο'],
    ['reports.cancellations.noReason', 'Χωρίς αιτιολογία'],
    ['reports.categories.other', 'Όλα τα υπόλοιπα'],
    ['reports.hours.noteTotal', 'Σύνολο ανά ώρα'],
    ['reports.hours.noteAverage', 'Μέσος όρος ανά ώρα και ημέρα'],
  ]
  it.each(cases)('%s', (key, text) => {
    expect(t(key)).toBe(text)
  })

  it('each KPI subtitle names its own denominator', () => {
    expect(plural('reports.kpi.sub.perGuest', 168, { guests: '168', perTable: '2,9' }))
      .toBe('168 πελάτες σε τραπέζια με φαγητό · 2,9 ανά τραπέζι')
    expect(plural('reports.kpi.sub.perGuest', 1, { guests: '1', perTable: '1,0' }))
      .toBe('1 πελάτης σε τραπέζι με φαγητό · 1,0 ανά τραπέζι')
    expect(plural('reports.kpi.sub.avgPerTable', 58, { tables: '58' })).toBe('σε 58 τραπέζια με παραγγελία')
    expect(plural('reports.kpi.sub.avgPerTable', 1, { tables: '1' })).toBe('σε 1 τραπέζι με παραγγελία')
    expect(t('reports.kpi.sub.cancelled', { share: '2,3%' })).toBe('2,3% των πωλήσεων')
    expect(t('reports.kpi.sub.tables')).toBe('παραγγελίες με τραπέζι')
    expect(t('reports.kpi.perGuestHint'))
      .toBe('Πωλήσεις των τραπεζιών με φαγητό, διαιρεμένες με τους πελάτες τους. Τα τραπέζια μόνο με ποτά δεν μετράνε, ούτε οι παραγγελίες χωρίς τραπέζι. Η παλιά αναφορά διαιρεί τις συνολικές πωλήσεις με όλους τους πελάτες, γι\' αυτό βγάζει άλλο νούμερο.')
  })

  it('a count with its noun agrees in number: never "1 τραπέζια" or "1 πελάτες"', () => {
    expect(plural('reports.unit.tables', 1, { n: '1' })).toBe('1 τραπέζι')
    expect(plural('reports.unit.tables', 2, { n: '2' })).toBe('2 τραπέζια')
    expect(plural('reports.unit.guests', 1, { n: '1' })).toBe('1 πελάτης')
    expect(plural('reports.unit.guests', 1200, { n: '1.200' })).toBe('1.200 πελάτες')
    // the strings that carry two of them take both already counted out
    expect(t('reports.hours.hover', { sales: '€120,00', tables: '1 τραπέζι', guests: '2 πελάτες' }))
      .toBe('€120,00 · 1 τραπέζι · 2 πελάτες')
    expect(t('reports.waiters.sub', { tables: '1 τραπέζι', guests: '1 πελάτης' })).toBe('1 τραπέζι · 1 πελάτης')
    expect(plural('reports.openTables.sub', 1, { guests: '1', waiter: 'Μαρία', elapsed: '34 λ' })).toBe('1 πελάτης · Μαρία · 34 λ')
    expect(plural('reports.openTables.sub', 4, { guests: '4', waiter: 'Μαρία', elapsed: '34 λ' })).toBe('4 πελάτες · Μαρία · 34 λ')
  })

  it('the per-waiter cancellation subtitle is not gendered: half the staff are not "του"', () => {
    expect(t('reports.kpi.sub.cancelledOwn', { share: '2,3%' })).toBe('2,3% των πωλήσεων του σερβιτόρου')
    expect(t('reports.waiter.select')).toBe('Επιλέξτε σερβιτόρο για να δείτε τα στοιχεία')
  })

  it('the hours grid and the truncation note read as Greek', () => {
    expect(t('reports.hours.peak')).toBe('η ώρα αιχμής')
    expect(t('reports.hours.hint')).toBe('Περάστε το ποντίκι πάνω από μια ώρα ή χρησιμοποιήστε τα βέλη')
    expect(t('reports.hours.guestsNote')).toBe('Στους πελάτες μετρούν μόνο τα τραπέζια με φαγητό')
    expect(t('reports.period.truncatedNote', { date: '01/01/2024' }))
      .toBe('Τα στοιχεία πριν από 01/01/2024 δεν περιλαμβάνονται: οι παλιότερες παραγγελίες έχουν άλλη μορφή τιμών και δεν μπορούν να υπολογιστούν αξιόπιστα.')
  })

  it('has the column headers of the cancellations list and the labels of the two money figures behind the ratios', () => {
    expect(t('reports.cancellations.columns.item')).toBe('Είδος')
    expect(t('reports.cancellations.columns.table')).toBe('Τραπέζι')
    expect(t('reports.cancellations.columns.waiter')).toBe('Σερβιτόρος')
    expect(t('reports.cancellations.columns.reason')).toBe('Αιτιολογία')
    expect(t('reports.cancellations.columns.time')).toBe('Ώρα')
    expect(t('reports.kpi.tableSales')).toBe('Πωλήσεις τραπεζιών')
    expect(t('reports.kpi.guestSales')).toBe('Πωλήσεις τραπεζιών με φαγητό')
  })

  it('a per-waiter KPI says whether it is a share of the team or a comparison with its average', () => {
    expect(t('reports.waiter.share', { pct: '41%' })).toBe('41% της ομάδας')
    expect(t('reports.waiter.average', { value: '€49,50' })).toBe('μέσος όρος ομάδας €49,50')
    expect(t('reports.waiter.shareOfWaiterSales')).toBe('Μερίδιο επί των πωλήσεων των σερβιτόρων, όχι επί του συνόλου')
  })

  it('a capped list says how many of how many', () => {
    expect(t('reports.cancellations.capped', { shown: '200', total: '3.001' })).toBe('Εμφανίζονται οι 200 πιο πρόσφατες από 3.001')
  })

  it('open tables explain the head count, and a table time is a sample', () => {
    expect(t('reports.openTables.guestsNote')).toBe('Όσοι κάθονται τώρα· δεν είναι το ίδιο μέτρο με τους πελάτες των πωλήσεων')
    expect(plural('reports.pace.sample', 1)).toBe('μετρήθηκε σε 1 τραπέζι')
    expect(plural('reports.pace.sample', 3)).toBe('μετρήθηκε σε 3 τραπέζια')
  })

  it('an unreportable period is not an empty one', () => {
    expect(t('reports.empty.period', { period: 'Δευτέρα 19 Οκτ 2026' })).toBe('Καμία παραγγελία · Δευτέρα 19 Οκτ 2026')
    // the year is the cutoff's, handed in by the caller, so the copy cannot drift from ReportPeriod::FORMAT_CHANGED_AT
    expect(t('reports.empty.unreportable', { year: '2024' }))
      .toBe('Η περίοδος είναι πριν από την αλλαγή στη μορφή των παραγγελιών (2024) και δεν έχει αξιόπιστα στοιχεία. Δεν σημαίνει ότι δεν έγιναν παραγγελίες.')
    expect(t('reports.empty.unreportable', { year: '2031' })).toContain('(2031)')
  })

  it('writes the elapsed-time forms', () => {
    expect(t('reports.elapsed.minutes', { m: 34 })).toBe('34 λ')
    expect(t('reports.elapsed.hours', { h: 1, m: '05' })).toBe('1ω 05λ')
    expect(t('reports.elapsed.days', { d: 2, h: 3 })).toBe('2 ημ. 3ω')
  })
})
