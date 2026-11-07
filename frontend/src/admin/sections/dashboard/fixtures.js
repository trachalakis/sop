// A Dashboard payload as `GET /admin/api/dashboard` answers it (and as the page is rendered with it).
export function payload(over = {}) {
  return {
    serverNow: '2026-11-07T20:50:00+02:00',
    dateLine: 'Σάββατο 7 Νοεμβρίου · 20:50',
    kpis: {
      sales: { value: 1262, delta: 14.3 },
      guests: { value: 96, delta: 9.1 },
      perGuest: { value: 13.15, delta: -4.2 },
      orders: { value: 42, atTable: 33, takeAway: 9 },
    },
    chart: {
      bars: [
        { hour: 12, money: 62 }, { hour: 13, money: 118 }, { hour: 14, money: 186 }, { hour: 15, money: 120 },
        { hour: 16, money: 48 }, { hour: 17, money: 34 }, { hour: 18, money: 86 }, { hour: 19, money: 258 },
        { hour: 20, money: 350 }, { hour: 21, money: 0 },
      ],
      total: 1262,
    },
    topItems: [
      { rank: 1, name: 'Κοτόπουλο σχάρας', category: 'Σχάρα', quantity: 23, money: 299 },
      { rank: 2, name: 'Χωριάτικη', category: 'Σαλάτες', quantity: 19, money: 171 },
      { rank: 3, name: 'Μπιφτέκι', category: 'Μπιφτέκια', quantity: 14, money: 154 },
    ],
    rightNow: {
      openTables: { count: 6, total: 428, guests: 17 },
      reservations: { count: 3, guests: 13, next: { time: '21:30', name: 'Νικολάου', size: 8 } },
      takeAway: { count: 3, total: 68.7 },
      printersOffline: { count: 2 },
    },
    staff: { onNow: 3, names: ['Μαρία', 'Κώστας', 'Ελένη'], hoursToday: 2050, wageToday: 268, wageShareOfSales: 0.2124 },
    ...over,
  }
}

/** Nothing sold, nobody in, nothing waiting: every panel on its empty state. */
export function emptyPayload() {
  return payload({
    kpis: {
      sales: { value: 0 },
      guests: { value: 0 },
      perGuest: { value: 0 },
      orders: { value: 0, atTable: 0, takeAway: 0 },
    },
    chart: { bars: [], total: 0 },
    topItems: [],
    rightNow: {
      openTables: { count: 0, total: 0, guests: 0 },
      reservations: { count: 0, guests: 0, next: null },
      takeAway: { count: 0, total: 0 },
      printersOffline: { count: 0 },
    },
    staff: { onNow: 0, names: [], hoursToday: 0, wageToday: 0, wageShareOfSales: 0 },
  })
}
