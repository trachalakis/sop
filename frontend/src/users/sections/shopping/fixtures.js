// Test fixtures for the Shopping Lists list tab: the shape of `GET /shopping-lists-app/api/data`. Thursday 5 Nov 2026,
// before noon in Athens, so the active list is today's. Every figure is different from every other one (quantities 6/8/2,
// prices 14.5/1.8/0.9) so a row can never pass for another.

export const SERVER_NOW = '2026-11-05T09:30:00+02:00'

export const delivers = { kind: 'delivers', text: 'Παραδίδει Πέμπτη 05/11' }
export const closed = { kind: 'closed', text: 'Δεν παραδίδει Πέμπτη · παραδίδει: Δευτέρα, Τετάρτη' }
export const none = { kind: 'none', text: '' }

const supply = (id, name, unit, lastPrice, supplierId, supplierName, over = {}) => ({
  id, name, unit, lastPrice, preferredSupplierId: supplierId, preferredSupplierName: supplierName, alternates: [], note: '', ...over,
})

export const catalogueFixture = () => [
  {
    groupId: 1,
    groupName: 'Ψάρια',
    supplies: [
      supply(1, 'Λαβράκι', 'kg', 14.5, 10, 'Ιχθυαγορά Χανίων', { note: '400–600 γρ. το ένα' }),
      supply(2, 'Καλαμάρι', 'kg', 11, 10, 'Ιχθυαγορά Χανίων', { alternates: ['Ψαράδικο Αλέκος', 'Κελάρια Κρήτης'] }),
    ],
  },
  {
    groupId: 2,
    groupName: 'Λαχανικά',
    supplies: [
      supply(3, 'Ντομάτες', 'kg', 1.8, 11, 'Λαχαναγορά Χανίων'),
      supply(4, 'Κρεμμύδια', 'kg', 0.9, null, null),
    ],
  },
  {
    groupId: 3,
    groupName: 'Ποτά',
    supplies: [supply(5, 'Μπίρα', 'crate', 28, 12, 'Κελάρια Κρήτης', { note: '24 × 330 ml' })],
  },
]

/** `suppliers` of the payload: contact details may be empty strings or null, delivery days are ISO weekdays (Monday = 1). */
export const suppliersFixture = () => [
  { id: 10, name: 'Ιχθυαγορά Χανίων', contact: 'Νίκος Παπαδάκης', phone: '28210 11111', email: 'psaria@example.gr', deliveryDays: [1, 3], note: 'Παραγγελία πριν τις 10:00', preferredCount: 2 },
  { id: 11, name: 'Λαχαναγορά Χανίων', contact: '', phone: '28210 22222', email: null, deliveryDays: [], note: null, preferredCount: 1 },
  { id: 12, name: 'Κελάρια Κρήτης', contact: 'Μαρία Φραγκιαδάκη', phone: null, email: 'info@kelaria.example', deliveryDays: [2, 4, 5], note: '', preferredCount: 0 },
]

const item = (supplyId, name, quantity, lastPrice, over = {}) => ({
  supplyId, name, note: '', unit: 'kg', quantity, lastPrice, lineEstimate: Math.round(lastPrice * quantity * 100) / 100, ...over,
})

export const groupsFixture = () => [
  { supplierId: 10, supplierName: 'Ιχθυαγορά Χανίων', delivery: delivers, items: [item(1, 'Λαβράκι', 6, 14.5, { note: '400–600 γρ. το ένα' })], count: 1, estimate: 87 },
  { supplierId: 11, supplierName: 'Λαχαναγορά Χανίων', delivery: closed, items: [item(3, 'Ντομάτες', 8, 1.8)], count: 1, estimate: 14.4 },
  { supplierId: null, supplierName: 'Χωρίς προμηθευτή', delivery: none, items: [item(4, 'Κρεμμύδια', 2, 0.9)], count: 1, estimate: 1.8 },
]

export const payloadFixture = (over = {}) => ({
  activeDate: '2026-11-05',
  dateLabel: 'Πέμπτη 5 Νοεμβρίου',
  relative: 'today',
  serverNow: SERVER_NOW,
  list: { note: 'Μεγάλο τραπέζι το Σάββατο', entries: [{ supplyId: 1, quantity: 6 }, { supplyId: 3, quantity: 8 }, { supplyId: 4, quantity: 2 }] },
  groups: groupsFixture(),
  estimateTotal: 103.2,
  catalogue: catalogueFixture(),
  suppliers: suppliersFixture(),
  printers: [{ id: 7, name: 'Γραφείο' }],
  ...over,
})

/** An empty list for a day nothing has been saved on yet. */
export const emptyPayload = (over = {}) =>
  payloadFixture({ list: { note: '', entries: [] }, groups: [], estimateTotal: 0, ...over })

/** Friday 6 Nov, after the noon rollover: what a 409 makes the client re-read. */
export const tomorrowPayload = (over = {}) =>
  payloadFixture({
    activeDate: '2026-11-06',
    dateLabel: 'Παρασκευή 6 Νοεμβρίου',
    relative: 'tomorrow',
    serverNow: '2026-11-05T12:05:00+02:00',
    list: { note: '', entries: [{ supplyId: 2, quantity: 3 }] },
    groups: [{ supplierId: 10, supplierName: 'Ιχθυαγορά Χανίων', delivery: delivers, items: [item(2, 'Καλαμάρι', 3, 11)], count: 1, estimate: 33 }],
    estimateTotal: 33,
    ...over,
  })

/**
 * Supply 99 was deactivated after it was added: the saved list still carries it (it is in the groups) and the catalogue,
 * active supplies only, no longer does.
 */
export const withDeactivated = () => {
  const p = payloadFixture()
  p.list.entries.push({ supplyId: 99, quantity: 4 })
  p.groups[1].items.push(item(99, 'Παλιό προϊόν', 4, 2.5))
  p.groups[1].count = 2
  p.groups[1].estimate = 24.4
  p.estimateTotal = 113.2
  return p
}
