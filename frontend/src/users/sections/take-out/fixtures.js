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

/** An item as `MENU_QUERY` answers it. */
export function menuItem(id, name, price, extra = {}) {
  return {
    id,
    barcode: null,
    trackAvailableQuantity: false,
    availableQuantity: 0,
    priceUnit: 'piece',
    isDrink: false,
    price,
    translations: [{ language: 'el', name }],
    menuPosition: id,
    optionGroups: [],
    extras: [],
    printers: [{ id: 1, name: 'Kitchen', printerAddress: '10.0.0.5' }],
    ...extra,
  }
}

/**
 * The Take Out menu: a plain drink, a gyros with a REQUIRED bread group and an optional sauce group (real option groups),
 * a souvlaki that only has `allExtras` (today's live data), and fish priced per kilo.
 */
export function menuFixture() {
  return [
    {
      id: 1,
      name: 'Ψητά',
      items: [
        menuItem(10, 'Γύρος χοιρινός', 7, {
          optionGroups: [
            { id: 100, title: 'Ψωμί', isRequired: true, maxChoices: 1, position: 0, choices: [{ id: 1001, name: 'Πίτα', price: 0 }, { id: 1002, name: 'Ψωμάκι', price: 0.5 }] },
            { id: 101, title: 'Σάλτσες', isRequired: false, maxChoices: 2, position: 1, choices: [{ id: 1011, name: 'Τζατζίκι', price: 0.3 }, { id: 1012, name: 'Μουστάρδα', price: 0 }, { id: 1013, name: 'Καυτερή', price: 0.2 }] },
          ],
          extras: [{ id: 1001, name: 'Πίτα', price: 0 }, { id: 1002, name: 'Ψωμάκι', price: 0.5 }, { id: 1011, name: 'Τζατζίκι', price: 0.3 }, { id: 1012, name: 'Μουστάρδα', price: 0 }, { id: 1013, name: 'Καυτερή', price: 0.2 }],
        }),
        menuItem(11, 'Σουβλάκι καλαμάκι', 2.2, { extras: [{ id: 2001, name: 'Έξτρα κρέας', price: 1 }, { id: 2002, name: 'Χωρίς πίτα', price: 0 }] }),
        menuItem(12, 'Τσιπούρα', 24, { priceUnit: 'kg' }),
      ],
    },
    { id: 2, name: 'Ποτά', items: [menuItem(20, 'Cola', 2, { isDrink: true }), menuItem(21, 'Νερό', 0.5, { isDrink: true, trackAvailableQuantity: true, availableQuantity: 0 })] },
  ]
}

/** An order as GraphQL `order(id:)` answers it for the editor: two groups (Athens wall time 'Y-m-d H:i:s'), three lines. */
export function orderFixture(extra = {}) {
  const item = (id, name, price, printers = []) => ({ id, price, translations: [{ name, language: 'el' }], printers })
  const line = (id, menuItem, quantity, price, more = {}) => ({
    id, quantity, discount: 0, discountReason: null, notes: '', weight: null, menuItemPrice: price, timing: 1,
    menuItem, orderEntryExtras: [], orderEntryCancellations: [], ...more,
  })
  return {
    id: 12,
    ticketNumber: 7,
    orderEntryGroups: [
      {
        id: 1, createdAt: '2026-10-31 20:12:00', notes: 'χωρίς κρεμμύδι',
        orderEntries: [
          line(101, item(9, 'Γύρος χοιρινός', 5), 2, 5, { orderEntryExtras: [{ name: 'Πίτα', price: 0.5 }], notes: 'καλοψημένο' }),
          line(102, item(10, 'Cola', 2), 1, 2),
        ],
      },
      { id: 2, createdAt: '2026-10-31 20:20:00', notes: '', orderEntries: [line(103, item(11, 'Μπιφτέκι', 7.5), 1, 7.5)] },
    ],
    ...extra,
  }
}
