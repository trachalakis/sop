/** Payloads shaped exactly as `Api\Predict\ListData::payload()` answers them. Test-only. */
const cell = (day, label, o = {}) => ({ day, label, covers: { value: 120.4, low: 90.1, high: 150.6 }, actual: null, booked: 0, excluded: false, ...o })

export function week(o = {}) {
  return [
    cell('2026-12-07', 'Δευ 7/12', { actual: 110, booked: 12 }),
    cell('2026-12-08', 'Τρί 8/12', { booked: 20 }),
    cell('2026-12-09', 'Τετ 9/12'),
    cell('2026-12-10', 'Πέμ 10/12'),
    cell('2026-12-11', 'Παρ 11/12'),
    cell('2026-12-12', 'Σάβ 12/12', { covers: null }),
    cell('2026-12-13', 'Κυρ 13/12'),
  ].map((c) => ({ ...c, ...(o[c.day] || {}) }))
}

export function forecastDay(o = {}) {
  return {
    forecast: {
      covers: { value: 120.4, low: 90.1, high: 150.6 },
      sales: { value: 3000, low: 2250, high: 3750 },
      takeAway: { value: 200, low: 150, high: 250 },
      perCover: { value: 24.92, low: 18.69, high: 31.15 },
    },
    actual: null,
    reservations: { booked: 20, usual: 14.5, applied: true, adjustment: 2.8 },
    basedOn: [
      { day: '2026-12-01', label: 'Τρί 1 Δεκ 2026', covers: 130, weight: 0.6667 },
      { day: '2026-11-24', label: 'Τρί 24 Νοε 2026', covers: 100, weight: 0.3333 },
    ],
    trend: 1.08,
    settings: { weeks: 8, trendDays: 7, reservationWeight: 0.5 },
    sections: [
      {
        id: 1, name: 'Ορεκτικά', count: 30.5, low: 20, high: 41, actual: null,
        items: [
          { id: 11, name: 'Χωριάτικη', count: 20.4, low: 14, high: 27, weightKg: null, actual: null },
          { id: 12, name: 'Γαύρος', count: 10.1, low: 6, high: 14, weightKg: 2.34, actual: null },
        ],
      },
    ],
    ...o,
  }
}

export function payload(o = {}) {
  return {
    serverNow: '2026-12-08T13:00:00+02:00',
    today: '2026-12-08',
    date: '2026-12-08',
    dateLabel: 'Τρίτη 8 Δεκεμβρίου 2026',
    isPast: false,
    staleDays: 1,
    week: week(),
    prevWeek: '2026-12-01',
    nextWeek: '2026-12-15',
    day: forecastDay(),
    accuracy: {
      days: [{ day: '2026-12-07', label: 'Δευ 7 Δεκ 2026', forecast: 118.2, actual: 110, missPct: 7.5 }],
      missPct: 14.3,
      baselineMissPct: 24.8,
    },
    excluded: [],
    ...o,
  }
}

/** A past day: Monday 7th, with its actual figures. */
export function pastPayload(o = {}) {
  return payload({
    date: '2026-12-07',
    dateLabel: 'Δευτέρα 7 Δεκεμβρίου 2026',
    isPast: true,
    day: forecastDay({
      actual: { covers: 110, sales: 2800, takeAway: 150, perCover: 25.45 },
      sections: [{
        id: 1, name: 'Ορεκτικά', count: 30.5, low: 20, high: 41, actual: 28,
        items: [{ id: 11, name: 'Χωριάτικη', count: 20.4, low: 14, high: 27, weightKg: null, actual: 19 }],
      }],
    }),
    ...o,
  })
}
