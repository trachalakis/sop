// Test fixtures for the employee Home. Athens is UTC+2 in November, so every instant is written with +02:00.
// Today's minutes (187) and the open shift's own elapsed minutes (130) are deliberately different figures, so a card
// that read the wrong one cannot pass.

export const SERVER_NOW = '2026-11-05T20:40:05+02:00'

export const APPS = [
  { key: 'orders', label: 'Παραγγελίες', href: '/orders-app/' },
  { key: 'takeaway', label: 'Take away', href: '/take-out/' },
  { key: 'reservations', label: 'Κρατήσεις', href: '/reservations-app/' },
  { key: 'hours', label: 'Οι ώρες μου', href: '/users-app/hours' },
  { key: 'staff', label: 'Οι παραγγελίες μου', href: '/users-app/orders' },
  { key: 'shopping', label: 'Λίστες αγορών', href: '/shopping-lists-app' },
  { key: 'office', label: 'Διαχείριση', href: '/admin/' },
]

/** Off the clock, three hours seven minutes already worked today. */
export const offPayload = (over = {}) => ({
  serverNow: SERVER_NOW,
  user: { name: 'Μαρία Κ.' },
  shift: null,
  minutesToday: 187,
  apps: APPS.slice(0, 4),
  ...over,
})

/** On shift since 18:30: 130 whole minutes into a running shift. */
export const onPayload = (over = {}) =>
  offPayload({
    shift: { checkInAt: '2026-11-05T18:30:00+02:00', elapsedMinutes: 130, earnedSoFar: 19.5, stale: false, rate: 9 },
    minutesToday: 187,
    ...over,
  })

/** A shift left open since Tuesday: the payload drops `earnedSoFar`, adds nothing to today. */
export const stalePayload = (over = {}) =>
  offPayload({
    shift: { checkInAt: '2026-11-03T01:10:00+02:00', elapsedMinutes: 4000, stale: true, rate: 9 },
    minutesToday: 57,
    ...over,
  })

/** The answer `POST /users-app/api/hours/toggle` gives: the Hours payload plus `result` and `shift`. */
export const startedAnswer = () => ({
  result: 'started',
  shift: { in: '2026-11-05T20:40:05+02:00', out: null, minutes: null, money: null, open: true },
  me: { name: 'Μαρία Κ.', rateNow: 12, hasRate: true },
  openShift: { checkInAt: '2026-11-05T20:40:05+02:00', elapsedMinutes: 0, earnedSoFar: 0, stale: false, rate: 12 },
  months: [],
  detail: null,
  serverNow: '2026-11-05T20:40:05+02:00',
})

export const endedAnswer = () => ({
  result: 'ended',
  shift: { in: '2026-11-05T18:30:00+02:00', out: '2026-11-05T20:40:05+02:00', minutes: 130, money: 26, open: false },
  me: { name: 'Μαρία Κ.', rateNow: 12, hasRate: true },
  openShift: null,
  months: [],
  detail: null,
  serverNow: '2026-11-05T20:40:05+02:00',
})
