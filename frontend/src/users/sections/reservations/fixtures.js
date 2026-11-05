// A trading day as GET /reservations-app/api/data writes it: Thursday 5 November 2026, "now" 19:05 Athens. The overlap
// flags are what ReservationOverlap would answer for these rows (Anderson and Katsaros share table 4 between 21:00 and
// 22:00), spelled out by hand so the overlap.js test is an independent check, not a copy of its own rule.
const iso = (date, hh, mm) => `${date}T${String(hh).padStart(2, '0')}:${String(mm).padStart(2, '0')}:00+02:00`

function row(id, name, [date, hh, mm], durationMinutes, tables, status, extra = {}) {
  const startMin = hh * 60 + mm
  const endMin = startMin + durationMinutes
  const endDate = endMin >= 1440 ? `${date.slice(0, 8)}${String(Number(date.slice(8)) + 1).padStart(2, '0')}` : date
  return {
    id,
    name,
    telephone: '694 000 0000',
    adults: 2,
    minors: 0,
    dateTime: iso(date, hh, mm),
    durationMinutes,
    endTime: iso(endDate, Math.floor((endMin % 1440) / 60), endMin % 60),
    status,
    tables,
    customerRequests: '',
    comments: '',
    overlap: false,
    ...extra,
  }
}

export function payloadFixture(overrides = {}) {
  return {
    date: '2026-11-05',
    serverNow: iso('2026-11-05', 19, 5),
    window: { start: iso('2026-11-05', 5, 0), end: iso('2026-11-06', 5, 0) },
    tables: [1, 2, 3, 4, 5, 6, 7, 8].map((n) => ({ id: n, name: String(n), position: n })),
    reservations: [
      row(1, 'Παπαδάκης', ['2026-11-05', 19, 0], 120, ['3'], 'arrived', { adults: 2, comments: 'Ζήτησε τη Μαρία' }),
      row(2, 'Ανδρέου', ['2026-11-05', 20, 0], 120, ['4'], 'pending', { adults: 4, minors: 2, overlap: true, customerRequests: 'Δύο καρεκλάκια' }),
      row(3, 'Κατσαρός', ['2026-11-05', 21, 0], 150, ['4', '5'], 'pending', { adults: 6, overlap: true }),
      row(4, 'Νικολάου', ['2026-11-05', 21, 0], 150, [], 'pending', { adults: 8, customerRequests: 'Τούρτα στο τέλος' }),
      row(5, 'Τσεν', ['2026-11-05', 18, 30], 90, ['6'], 'no_show'),
      row(6, 'Γουόκερ', ['2026-11-05', 20, 30], 120, ['7'], 'cancelled'),
      row(7, 'Λαμπέρ', ['2026-11-05', 21, 30], 120, ['3'], 'pending'),
      row(8, 'Μίλερ', ['2026-11-05', 23, 30], 150, ['2'], 'pending'),
      row(9, 'Ρόσι', ['2026-11-06', 0, 30], 60, ['8'], 'pending'),
      row(10, 'Γεωργίου', ['2026-11-05', 13, 30], 90, ['1'], 'arrived'),
    ],
    ...overrides,
  }
}

export const payloadFor = (date, reservations = [], serverNow = iso('2026-11-05', 19, 5)) =>
  payloadFixture({ date, serverNow, reservations, window: { start: iso(date, 5, 0), end: iso(date, 5, 0) } })

export { row as reservationRow, iso as isoAt }
