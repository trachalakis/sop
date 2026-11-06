// The payload of GET /take-out/api/data as ListData writes it: Saturday 31 October, "now" 20:50 Athens. Order 12 was
// taken 38 minutes before `serverNow` (late); 13 twelve minutes before (not late); 14 is an accepted online request.
export const iso = (hh, mm) => `2026-10-31T${String(hh).padStart(2, '0')}:${String(mm).padStart(2, '0')}:00+02:00`

export function orderRow(id, number, extra = {}) {
  return {
    id,
    number,
    itemsText: '2× Γύρος χοιρινός, Cola',
    total: 12.5,
    createdAt: iso(20, 12),
    note: '',
    fromRequest: false,
    customerName: null,
    ...extra,
  }
}

export function payloadFixture(overrides = {}) {
  const orders = [
    orderRow(12, 7, { createdAt: iso(20, 12), total: 12.5 }),
    orderRow(13, 8, { itemsText: 'Σουβλάκι καλαμάκι', createdAt: iso(20, 38), total: 4.2, note: 'χωρίς κρεμμύδι' }),
    orderRow(14, 9, { itemsText: 'Μπιφτέκι', createdAt: iso(20, 45), total: 9, fromRequest: true, customerName: 'Μαρία Κ.' }),
  ]
  return {
    serverNow: iso(20, 50),
    dayLabel: 'Σάββατο 31 Οκτωβρίου',
    summary: { owedTotal: orders.reduce((n, o) => n + o.total, 0), owedCount: orders.length },
    orders,
    requests: [],
    ...overrides,
  }
}

/** The same payload with the given order ids gone, its summary re-added the way the server does. */
export function without(payload, ...ids) {
  const orders = payload.orders.filter((o) => !ids.includes(o.id))
  return { ...payload, orders, summary: { owedTotal: orders.reduce((n, o) => n + o.total, 0), owedCount: orders.length } }
}

/** One online request as `TakeOutRequestSerializer::row` writes it: asked 6 minutes before `serverNow`. */
export function requestRow(id, extra = {}) {
  return {
    id,
    createdAt: iso(20, 44),
    customerName: 'Νίκος Π.',
    customerPhone: '6900000000',
    notes: 'χωρίς αλάτι',
    entries: [
      { name: 'Γύρος χοιρινός', quantity: 2, extras: ['Πίτα', 'Τζατζίκι'], price: 7 },
      { name: 'Cola', quantity: 1, extras: [], price: 2 },
    ],
    total: 9,
    ...extra,
  }
}
