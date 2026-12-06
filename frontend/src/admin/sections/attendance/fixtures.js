// Payloads shaped exactly like `Api\Attendance\ListAttendance::payload()`. `serverNow` is a Thursday evening in
// November 2026, nowhere near the real clock, and the figures are all different from one another, so a number that was
// computed from `Date.now()` (or recomputed from the clock times) instead of read off the payload shows up as a wrong one.
export const SERVER_NOW = '2026-11-05T21:40:00+02:00'

export const row = (over = {}) => ({
  scanId: 1,
  name: 'Ελένη Μαρινάκη',
  initials: 'ΕΜ',
  role: 'Κουζίνα',
  sub: 'Κουζίνα',
  inAt: '10:02',
  outAt: null,
  // The raw Athens wall time the edit dialog prefills from ('YYYY-MM-DDTHH:MM:SS', no offset); `checkOutAt` null when open.
  checkInAt: '2026-11-05T10:02:00',
  checkOutAt: null,
  pastMidnight: false,
  minutes: 698,
  pay: 98.88,
  rate: 8.5,
  dayPay: null,
  status: 'on_shift',
  shiftIndex: 1,
  shiftsForPerson: 1,
  flags: [],
  ...over,
})

// A live day: two people on shift (one of them on a split day), three shifts finished, one of them past midnight.
export function payload(over = {}) {
  const rows = [
    row({ scanId: 1 }),
    row({
      scanId: 5, name: 'Μαρία Παπαδάκη', initials: 'ΜΠ', role: 'Σερβιτόρος', sub: 'Σερβιτόρος · δεύτερη βάρδια', inAt: '18:40',
      checkInAt: '2026-11-05T18:40:00', minutes: 180, pay: 19.5, rate: 6.5, dayPay: 50.38, shiftIndex: 2, shiftsForPerson: 2, flags: ['multiple'],
    }),
    row({
      scanId: 4, name: 'Μαρία Παπαδάκη', initials: 'ΜΠ', role: 'Σερβιτόρος', sub: 'Σερβιτόρος · πρώτη βάρδια', inAt: '11:25', outAt: '16:10',
      checkInAt: '2026-11-05T11:25:00', checkOutAt: '2026-11-05T16:10:00',
      minutes: 285, pay: 30.88, rate: 6.5, dayPay: 50.38, status: 'finished', shiftIndex: 1, shiftsForPerson: 2, flags: ['multiple'],
    }),
    row({
      scanId: 2, name: 'Κώστας Αντωνίου', initials: 'ΚΑ', role: 'Σερβιτόρος', sub: 'Σερβιτόρος', inAt: '11:30', outAt: '15:40',
      checkInAt: '2026-11-05T11:30:00', checkOutAt: '2026-11-05T15:40:00',
      minutes: 250, pay: 27.08, rate: 6.5, status: 'finished',
    }),
    row({
      scanId: 3, name: 'Νίκος Τζανάκης', initials: 'ΝΤ', role: 'Μπαρ', sub: 'Μπαρ', inAt: '17:05', outAt: '00:35', pastMidnight: true,
      checkInAt: '2026-11-05T17:05:00', checkOutAt: '2026-11-06T00:35:00',
      minutes: 450, pay: 52.5, rate: 7, status: 'finished',
    }),
  ]
  return {
    day: { key: '2026-11-05', label: 'Πέμπτη 5 Νοεμβρίου 2026', today: true, hasPrev: true, hasNext: false, min: '2026-10-20', max: '2026-11-05' },
    serverNow: SERVER_NOW,
    summary: { people: 4, shifts: 5, minutes: 1863, pay: 228.84 },
    onShiftNow: [
      { scanId: 1, name: 'Ελένη Μαρινάκη', initials: 'ΕΜ', role: 'Κουζίνα', inAt: '10:02', minutes: 698 },
      { scanId: 5, name: 'Μαρία Παπαδάκη', initials: 'ΜΠ', role: 'Σερβιτόρος', inAt: '18:40', minutes: 180 },
    ],
    rows,
    totals: { people: 4, shifts: 5, minutes: 1863, pay: 228.84, openCount: 2, missingCount: 0 },
    flaggedCount: 2,
    banner: null,
    ...over,
  }
}

// A past day: one finished shift and one nobody ended.
export function pastPayload(over = {}) {
  return {
    day: { key: '2026-11-04', label: 'Τετάρτη 4 Νοεμβρίου 2026', today: false, hasPrev: true, hasNext: true, min: '2026-10-20', max: '2026-11-05' },
    serverNow: SERVER_NOW,
    summary: { people: 2, shifts: 2, minutes: 612, pay: 86.7 },
    onShiftNow: [],
    rows: [
      row({ scanId: 8, name: 'Κώστας Αντωνίου', initials: 'ΚΑ', role: 'Σερβιτόρος', sub: 'Σερβιτόρος', inAt: '17:02', outAt: null, checkInAt: '2026-11-04T17:02:00', checkOutAt: null, minutes: null, pay: null, rate: 6.5, status: 'no_checkout' }),
      row({ scanId: 7, name: 'Ελένη Μαρινάκη', inAt: '10:05', outAt: '20:17', checkInAt: '2026-11-04T10:05:00', checkOutAt: '2026-11-04T20:17:00', minutes: 612, pay: 86.7, status: 'finished' }),
    ],
    totals: { people: 2, shifts: 2, minutes: 612, pay: 86.7, openCount: 0, missingCount: 1 },
    flaggedCount: 0,
    banner: { missing: [{ scanId: 8, name: 'Κώστας Αντωνίου', inAt: '17:02' }] },
    ...over,
  }
}

export function emptyPayload(over = {}) {
  return payload({
    summary: { people: 0, shifts: 0, minutes: 0, pay: 0 },
    onShiftNow: [],
    rows: [],
    totals: { people: 0, shifts: 0, minutes: 0, pay: 0, openCount: 0, missingCount: 0 },
    flaggedCount: 0,
    banner: null,
    ...over,
  })
}
