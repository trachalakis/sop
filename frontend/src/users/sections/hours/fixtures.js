// Test fixtures for the Hours home view. Athens is UTC+2 in November, so every instant here is written with +02:00.
// The populations are deliberately all different: the open shift's own rate (9/h) is not rateNow (12/h), the
// current month's shifts/minutes/money differ from every other row's, and each card state has a fixture of its own.

export const SERVER_NOW = '2026-11-03T20:40:05+02:00'

export const span = (over = {}) => ({
  in: '2026-11-02T17:05:00+02:00',
  out: '2026-11-03T00:30:00+02:00',
  minutes: 445,
  money: 89,
  open: false,
  ...over,
})

export const monthsFixture = () => [
  { month: '2026-11', shifts: 3, minutes: 1125, money: 168.75, current: true },
  { month: '2026-10', shifts: 24, minutes: 10110, money: 1517.25, current: false },
  { month: '2026-09', shifts: 1, minutes: 480, money: 72, current: false },
  { month: '2025-12', shifts: 5, minutes: 2000, money: 300, current: false },
]

/** Off the clock; the newest finished shift is Monday 2 Nov, 17:05 – 00:30 (7ω 25λ). */
export const offPayload = (over = {}) => ({
  me: { name: 'Μαρία', rateNow: 12, hasRate: true },
  openShift: null,
  months: monthsFixture(),
  detail: {
    month: '2026-11',
    minutes: 1125,
    money: 168.75,
    days: [
      { date: '2026-11-02', spans: [span()], flagged: false },
      { date: '2026-11-01', spans: [span({ in: '2026-11-01T12:00:00+02:00', out: '2026-11-01T16:00:00+02:00', minutes: 240, money: 48 })], flagged: false },
    ],
  },
  serverNow: SERVER_NOW,
  ...over,
})

/** On shift since 18:30: 130 whole minutes, €19.50 — the shift's OWN rate is 9/h, while rateNow is 12/h. */
export const onPayload = (over = {}) =>
  offPayload({
    openShift: { checkInAt: '2026-11-03T18:30:00+02:00', elapsedMinutes: 130, earnedSoFar: 19.5, stale: false, rate: 9 },
    ...over,
  })

/** A shift left open since Monday 01:10: past the 24 h line the payload drops `earnedSoFar` altogether. */
export const stalePayload = (over = {}) =>
  offPayload({
    openShift: { checkInAt: '2026-11-02T01:10:00+02:00', elapsedMinutes: 2490, stale: true, rate: 9 },
    ...over,
  })

/** No hourly rate ever set: on shift, worth nothing, and the card says so. */
export const noRatePayload = (over = {}) =>
  offPayload({
    me: { name: 'Μαρία', rateNow: null, hasRate: false },
    openShift: { checkInAt: '2026-11-03T20:28:00+02:00', elapsedMinutes: 12, earnedSoFar: 0, stale: false, rate: 0 },
    ...over,
  })

// ── the month view ────────────────────────────────────────────────────────────────────────────────────────────────
// October 2026 (Athens is UTC+2 from 25 Oct). Every row has a figure of its own: no two spans share minutes or money.

/** A closed October span at the shift's own rate (9/h), money derived from the minutes so the fixture cannot drift. */
const oct = (inAt, outAt, minutes, over = {}) => span({ in: inAt, out: outAt, minutes, money: (minutes / 60) * 9, ...over })

/** The month view's payload detail for a month inside the display window (the current month and the two before). */
export const octoberDetail = () => ({
  month: '2026-10',
  minutes: 10110,
  money: 1517.25,
  days: [
    // newest first, like the server. Saturday 31: checks in 22:00, out 01:30 on 1 Nov — the day is the check-in day.
    { date: '2026-10-31', spans: [oct('2026-10-31T22:00:00+02:00', '2026-11-01T01:30:00+02:00', 210)], flagged: false },
    // a split day: two spans, in check-in order
    { date: '2026-10-30', spans: [oct('2026-10-30T12:00:00+02:00', '2026-10-30T16:00:00+02:00', 240), oct('2026-10-30T19:10:00+02:00', '2026-10-30T23:25:00+02:00', 255)], flagged: false },
    // never closed
    { date: '2026-10-29', spans: [span({ in: '2026-10-29T18:30:00+02:00', out: null, minutes: null, money: null, open: true })], flagged: true },
    // unaccountable: the server answers zero minutes and zero money and says why
    { date: '2026-10-28', spans: [span({ in: '2026-10-28T18:00:00+02:00', out: '2026-10-28T17:00:00+02:00', minutes: 0, money: 0, reason: 'inverted' })], flagged: true },
    { date: '2026-10-27', spans: [span({ in: '2026-10-27T18:00:00+02:00', out: '2026-10-27T22:20:00+02:00', minutes: 260, money: 0, reason: 'no_rate' })], flagged: true },
    { date: '2026-10-26', spans: [span({ in: '2026-10-26T18:00:00+02:00', out: '2026-11-20T22:00:00+02:00', minutes: 0, money: 0, reason: 'future' })], flagged: true },
  ],
})

/** A month older than the display window: totals survive, `days` is empty. Its totals are NOT zero. */
export const oldMonthDetail = () => ({ month: '2025-12', minutes: 2000, money: 300, days: [] })

/** A month with no scans at all: `days` is empty here too, but so are the totals. */
export const emptyMonthDetail = (month = '2026-08') => ({ month, minutes: 0, money: 0, days: [] })
