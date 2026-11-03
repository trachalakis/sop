// A payload shaped exactly like `Api\Timesheets\ListTimesheet::payload()`. Nothing coincides with anything it could be
// mistaken for: the three people have different rates, hours and pay, the four shifts of the month have four different
// lengths, and `serverNow` (a Thursday evening in November 2026) is nowhere near the real clock, so a figure that reads
// `Date.now()` instead of the payload shows up as a different number.
export const SERVER_NOW = '2026-11-05T21:40:00+02:00'

const shift = (id, inAt, outAt, minutes, pay, over = {}) => ({
  id,
  in: `2026-11-${inAt}:00+02:00`,
  out: outAt === null ? null : `2026-11-${outAt}:00+02:00`,
  minutes,
  pay,
  open: outAt === null,
  onShift: false,
  flag: null,
  ...over,
})

const day = (n, weekday, shifts, dayMinutes, dayPay) => ({
  date: `2026-11-${String(n).padStart(2, '0')}`,
  weekday,
  weekend: weekday >= 6,
  shifts,
  dayMinutes,
  dayPay,
})

export const ROSTER = [
  { id: 4, name: 'Ελένη Μαρινάκη', role: 'Κουζίνα', minutes: 3100, pay: 439.17, flagCount: 0 },
  { id: 7, name: 'Μαρία Παπαδάκη', role: 'Σερβιτόρος', minutes: 1750, pay: 189.58, flagCount: 2 },
  { id: 9, name: 'Νίκος Τζανάκης', role: 'Μπαρ', minutes: 360, pay: 42, flagCount: 0 },
]

export function payload(over = {}) {
  return {
    person: { id: 7, name: 'Μαρία Παπαδάκη', role: 'Σερβιτόρος', rateNow: 6.5, since: '2024-05' },
    roster: ROSTER,
    month: { key: '2026-11', label: 'Νοέμβριος 2026', current: true, range: ['2024-05', '2026-11'] },
    kpis: { daysWorked: 3, minutes: 1750, pay: 189.58, needsLook: 2 },
    days: [
      day(1, 7, [], 0, 0),
      day(2, 1, [
        shift(10, '02T09:00', null, null, null, { flag: 'no_checkout' }),
        shift(11, '02T17:00', '02T23:00', 360, 39),
      ], 360, 39),
      day(3, 2, [
        shift(12, '03T11:20', '03T16:00', 280, 30.33),
        shift(13, '03T18:30', '03T23:30', 300, 32.5),
      ], 580, 62.83),
      day(4, 3, [shift(14, '04T10:00', '04T23:30', 810, 87.75, { flag: 'over12' })], 810, 87.75),
      day(5, 4, [shift(15, '05T11:20', null, null, null, { onShift: true })], 0, 0),
    ],
    issues: [
      { scanId: 10, date: '2026-11-02', in: '2026-11-02T09:00:00+02:00', out: null, flag: 'no_checkout', why: 'Δεν καταγράφηκε αποχώρηση' },
      { scanId: 14, date: '2026-11-04', in: '2026-11-04T10:00:00+02:00', out: '2026-11-04T23:30:00+02:00', flag: 'over12', why: 'Βάρδια πάνω από 12 ώρες' },
    ],
    serverNow: SERVER_NOW,
    ...over,
  }
}

/** A leaver, looking at a month long past: not current, no shift running, every shift closed. */
export function leaverOctober() {
  return payload({
    person: { id: 9, name: 'Νίκος Τζανάκης', role: 'Μπαρ', rateNow: 7, since: '2023-06' },
    month: { key: '2026-10', label: 'Οκτώβριος 2026', current: false, range: ['2023-06', '2026-11'] },
    roster: [{ id: 9, name: 'Νίκος Τζανάκης', role: 'Μπαρ', minutes: 360, pay: 42, flagCount: 0 }],
    kpis: { daysWorked: 1, minutes: 360, pay: 42, needsLook: 0 },
    days: [
      {
        date: '2026-10-30',
        weekday: 5,
        weekend: false,
        shifts: [{ id: 50, in: '2026-10-30T17:00:00+02:00', out: '2026-10-30T23:00:00+02:00', minutes: 360, pay: 42, open: false, onShift: false, flag: null }],
        dayMinutes: 360,
        dayPay: 42,
      },
    ],
    issues: [],
  })
}
