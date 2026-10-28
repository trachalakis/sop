import { describe, it, expect } from 'vitest'
import { t, plural } from '../../lib/i18n.js'
import {
  money, money0, percent, count, decimal, delta, axisStep, axisLabel, barHeights, shareWidth, periodLabel, elapsedText, waiterName,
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

  it('decimal writes a comma and a fixed number of digits', () => {
    expect(decimal(2.6)).toBe('2,6')
    expect(decimal(3)).toBe('3,0')
    expect(decimal(0.333, 2)).toBe('0,33')
    expect(decimal(NaN)).toBe('0,0')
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
    for (const metric of ['sales', 'tableSales', 'tables', 'guestSales', 'guests', 'avgPerTable', 'perGuest']) {
      expect(delta(150, 100, metric), metric).toEqual({ text: '+50%', tone: 'good' })
      expect(delta(50, 100, metric), metric).toEqual({ text: '-50%', tone: 'bad' })
    }
  })

  it('a metric it does not know is shown but never coloured', () => {
    expect(delta(120, 100, 'mystery')).toEqual({ text: '+20%', tone: 'neutral' })
    expect(delta(80, 100)).toEqual({ text: '-20%', tone: 'neutral' })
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
    expect(barHeights([0, 1, 250, 900], 180)).toEqual({ heights: [2, 2, 45, 162], top: 1000, mid: 500 })
  })

  it('keeps a non-zero bucket visible at 2px, however small, and gives an empty hour the same sliver rather than a gap', () => {
    // 1 of 1000 is 0.18px: rounded it vanishes, and only the minimum keeps it. 0 stays a bar too.
    const { heights } = barHeights([0, 1, 1000], 180)
    expect(heights).toEqual([2, 2, 180])
  })

  it('uses the pixel height it is given, and the lower rungs of the ladder', () => {
    expect(barHeights([30, 90, 60], 180)).toEqual({ heights: [54, 162, 108], top: 100, mid: 50 })
    expect(barHeights([100, 200], 160)).toEqual({ heights: [80, 160], top: 200, mid: 100 })
    expect(barHeights([300, 150], 160)).toEqual({ heights: [160, 80], top: 300, mid: 150 })
  })

  it('the top rung gives thousands', () => {
    expect(barHeights([3000, 1500, 0], 180)).toEqual({ heights: [180, 90, 2], top: 3000, mid: 1500 })
    expect(barHeights([2500], 180)).toEqual({ heights: [150], top: 3000, mid: 1500 })
  })

  it('a period with no sales still has an axis, and an empty list has no bars', () => {
    expect(barHeights([0, 0, 0], 180)).toEqual({ heights: [2, 2, 2], top: 100, mid: 50 })
    expect(barHeights([], 180)).toEqual({ heights: [], top: 100, mid: 50 })
  })

  it('treats a negative or missing bucket as zero', () => {
    expect(barHeights([-20, null, 100], 100).heights).toEqual([2, 2, 100])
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
    expect(t('reports.kpi.sub.perGuest', { guests: '168', perTable: '2,9' }))
      .toBe('168 πελάτες σε τραπέζια με φαγητό · 2,9 ανά τραπέζι')
    expect(t('reports.kpi.sub.avgPerTable', { tables: '58' })).toBe('σε 58 τραπέζια με παραγγελία')
    expect(t('reports.kpi.sub.cancelled', { share: '2,3%' })).toBe('2,3% των πωλήσεων')
    expect(t('reports.kpi.sub.tables')).toBe('παραγγελίες με τραπέζι')
    expect(t('reports.kpi.perGuestHint'))
      .toBe('Πωλήσεις των τραπεζιών που έφαγαν, δια των πελατών τους. Τα τραπέζια μόνο με ποτά δεν μετράνε, ούτε οι παραγγελίες χωρίς τραπέζι. Η παλιά αναφορά διαιρεί τις συνολικές πωλήσεις, για αυτό βγάζει άλλο νούμερο.')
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
    expect(t('reports.empty.unreportable'))
      .toBe('Η περίοδος είναι πριν από την αλλαγή στη μορφή των παραγγελιών (2024) και δεν έχει αξιόπιστα στοιχεία. Δεν σημαίνει ότι δεν έγιναν παραγγελίες.')
  })

  it('writes the elapsed-time forms', () => {
    expect(t('reports.elapsed.minutes', { m: 34 })).toBe('34 λ')
    expect(t('reports.elapsed.hours', { h: 1, m: '05' })).toBe('1ω 05λ')
    expect(t('reports.elapsed.days', { d: 2, h: 3 })).toBe('2 ημ. 3ω')
  })
})
