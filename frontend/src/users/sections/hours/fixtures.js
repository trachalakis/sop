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
    openShift: { checkInAt: '2026-11-03T18:30:00+02:00', elapsedMinutes: 130, earnedSoFar: 19.5, stale: false },
    ...over,
  })

/** A shift left open since Monday 01:10: past the 24 h line the payload drops `earnedSoFar` altogether. */
export const stalePayload = (over = {}) =>
  offPayload({
    openShift: { checkInAt: '2026-11-02T01:10:00+02:00', elapsedMinutes: 2490, stale: true },
    ...over,
  })

/** No hourly rate ever set: on shift, worth nothing, and the card says so. */
export const noRatePayload = (over = {}) =>
  offPayload({
    me: { name: 'Μαρία', rateNow: null, hasRate: false },
    openShift: { checkInAt: '2026-11-03T20:28:00+02:00', elapsedMinutes: 12, earnedSoFar: 0, stale: false },
    ...over,
  })
