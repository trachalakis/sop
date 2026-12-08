// Payloads shaped exactly as the server writes them (BoardData::payload, OrderData::payload): Tuesday 8 December,
// "now" 21:15 Athens. Money is integer cents; timestamps ISO 8601 with the Athens offset.
export const iso = (hh, mm, ss = 0) =>
  `2026-12-08T${String(hh).padStart(2, '0')}:${String(mm).padStart(2, '0')}:${String(ss).padStart(2, '0')}+02:00`

export const NOW = iso(21, 15)

export function tile(id, name, extra = {}) {
  return {
    id,
    table: { id: id + 100, name },
    state: 'ordered',
    held: 0,
    partPaid: false,
    paidUp: false,
    adults: 2,
    children: 0,
    seatedAt: iso(20, 5),
    total: 3850,
    paid: 0,
    ...extra,
  }
}

export function freeTable(id, name, extra = {}) {
  return { id, name, candidates: [], nextBooking: null, ...extra }
}

export function candidate(id, name, extra = {}) {
  return { id, name, time: '21:00', adults: 4, children: 1, hasTable: true, ...extra }
}

export function boardFixture(overrides = {}) {
  const orders = [
    tile(2, '2', { state: 'seated', total: 0, seatedAt: iso(21, 10) }),
    tile(3, '3', { adults: 2, children: 2 }),
    tile(7, '7', { held: 4, partPaid: true, adults: 4, children: 2, total: 8400, paid: 3000 }),
    tile(8, '8', { state: 'attention', total: 4600 }),
    tile(9, '9', { state: 'seated', total: 0, seatedAt: iso(21, 15), adults: 3, children: 1 }),
  ]
  const freeTables = [
    freeTable(1, '1'),
    freeTable(4, '4'),
    freeTable(12, '12', { nextBooking: { time: '21:30', name: 'Νικολάου', people: 8 } }),
  ]
  return {
    serverNow: NOW,
    user: { name: 'Μαρία Παπαδάκη' },
    nav: [
      { key: 'takeaway', label: 'Take away', href: '/take-out/' },
      { key: 'home', label: 'Αρχική', href: '/users-app/' },
      { key: 'reservations', label: 'Κρατήσεις', href: '/reservations-app/' },
    ],
    summary: { open: orders.length, attention: 1, free: freeTables.length },
    orders,
    freeTables,
    printers: [{ id: 1, name: 'Κουζίνα', isReceiptPrinter: false }, { id: 2, name: 'Receipts', isReceiptPrinter: true }],
    ...overrides,
  }
}

export function line(id, name, extra = {}) {
  return {
    id,
    itemId: id + 500,
    name,
    quantity: 1,
    total: 900,
    unit: 900,
    held: false,
    family: 1,
    note: '',
    options: [],
    weight: null,
    discount: 0,
    onTheHouse: false,
    isDrink: false,
    menuPosition: 1,
    printerIds: [1],
    cancelled: [],
    ...extra,
  }
}

export function orderFixture(overrides = {}) {
  return {
    serverNow: NOW,
    id: 7,
    table: { id: 107, name: '7' },
    adults: 4,
    children: 2,
    seatedAt: iso(20, 5),
    state: 'ordered',
    status: 'open',
    waiter: 'Μαρία Παπαδάκη',
    reservation: null,
    total: 8400,
    paid: 3000,
    due: 5400,
    heldCount: 4,
    itemCount: 13,
    nextRound: 3,
    billPrintedAt: null,
    families: [{ n: 1, label: 'A', total: 8400, paid: 3000, due: 5400, itemCount: 13 }],
    split: null,
    rounds: [
      {
        id: 31, number: 1, sentAt: iso(20, 12), by: 'Μαρία', note: '',
        lines: [
          line(1, 'Ψωμί & ντιπ', { quantity: 2, total: 900, unit: 450 }),
          line(2, 'Σαλάτα', { quantity: 1, total: 750, unit: 750, options: ['Χωρίς κρεμμύδι'], note: 'σάλτσα στο πλάι' }),
          line(3, 'Κοτόπουλο σχάρας', { quantity: 1, total: 1300, unit: 1300, cancelled: [{ count: 1, reason: 'Λάθος παραγγελία', by: 'Μαρία', at: iso(20, 30) }] }),
          line(4, 'Καλαμαράκια', { quantity: 0, total: 0, unit: 950, cancelled: [{ count: 1, reason: 'Άργησε πολύ', by: 'Μαρία', at: iso(20, 40) }] }),
        ],
      },
      {
        id: 32, number: 2, sentAt: iso(20, 48), by: 'Μαρία', note: 'μετά το κυρίως',
        lines: [
          line(5, 'Κρασί χύμα', { quantity: 2, total: 900, unit: 450, isDrink: true, discount: 200 }),
          line(6, 'Νερό 1L', { quantity: 1, total: 0, unit: 200, onTheHouse: true, discount: 200 }),
          line(7, 'Γλυκό ημέρας', { quantity: 2, total: 1000, unit: 500, held: true }),
          line(8, 'Παγωτό, δύο μπάλες', { quantity: 2, total: 800, unit: 400, held: true }),
        ],
      },
    ],
    payments: [
      { id: 91, amount: 2000, method: 'card', family: null, shareIndex: null, shareCount: null, by: 'Μαρία', at: iso(21, 14) },
      { id: 92, amount: 1000, method: 'cash', family: 1, shareIndex: null, shareCount: null, by: 'Μαρία', at: iso(21, 16) },
    ],
    ...overrides,
  }
}

// GET /orders-app/api/menu (MenuData::payload): money in cents; `max` is the group's limit (the server fills an
// unlimited group with its choice count); the loose-extras group has id "extras" and choice ids "x<extraId>".
export function menuItem(id, name, extra = {}) {
  return { id, name, description: '', price: 900, priceUnit: 'item', outOfStock: false, isDrink: false, menuPosition: 1, printerIds: [1], optionGroups: [], ...extra }
}

export function menuFixture() {
  return {
    sections: [
      {
        id: 10,
        name: 'Ορεκτικά',
        items: [
          menuItem(501, 'Ψωμί & ντιπ', { price: 450, description: 'Ζυμωτό, ταραμάς' }),
          menuItem(502, 'Σαλάτα', {
            price: 750,
            optionGroups: [{ id: 'extras', title: 'Extras', required: false, max: 2, choices: [{ id: 'x7', name: 'Χωρίς κρεμμύδι', price: 0 }, { id: 'x8', name: 'Φέτα', price: 150 }] }],
          }),
          menuItem(503, 'Καλαμαράκια', { price: 950, outOfStock: true }),
        ],
      },
      {
        id: 11,
        name: 'Σχάρα',
        items: [
          menuItem(601, 'Μπιφτέκι', {
            price: 1250,
            description: 'Με πατάτες',
            optionGroups: [
              { id: 4, title: 'Ψήσιμο', required: true, max: 1, choices: [{ id: 41, name: 'Μέτριο', price: 0 }, { id: 42, name: 'Καλοψημένο', price: 0 }] },
              { id: 5, title: 'Συνοδευτικό', required: true, max: 2, choices: [{ id: 51, name: 'Πατάτες', price: 0 }, { id: 52, name: 'Ρύζι', price: 0 }, { id: 53, name: 'Σαλάτα', price: 100 }] },
              { id: 6, title: 'Έξτρα', required: false, max: 1, choices: [{ id: 61, name: 'Τυρί', price: 100 }, { id: 62, name: 'Μπέικον', price: 150 }] },
            ],
          }),
          menuItem(602, 'Τσιπούρα', {
            price: 3000,
            priceUnit: 'kg',
            optionGroups: [{ id: 7, title: 'Σάλτσα', required: false, max: 3, choices: [{ id: 71, name: 'Λαδολέμονο', price: 0 }, { id: 72, name: 'Σκορδαλιά', price: 150 }] }],
          }),
        ],
      },
      {
        id: 12,
        name: 'Ποτά',
        items: [menuItem(701, 'Κρασί χύμα', { price: 450, isDrink: true, printerIds: [3] })],
      },
    ],
  }
}

/**
 * Table 5, two families: A (2650, paid in full by its own card + cash) and B (1400, nothing paid). A's wine was ordered
 * in two rounds at the same price (so it merges to 3× on a bill), its water is on the house (0) and its salad was
 * cancelled (quantity 0) — neither belongs on a bill.
 */
export function twoFamilyOrder(overrides = {}) {
  return orderFixture({
    id: 5,
    table: { id: 105, name: '5' },
    adults: 3,
    children: 1,
    state: 'ordered',
    total: 4050,
    paid: 2650,
    due: 1400,
    heldCount: 0,
    itemCount: 8,
    families: [
      { n: 1, label: 'A', total: 2650, paid: 2650, due: 0, itemCount: 5 },
      { n: 2, label: 'B', total: 1400, paid: 0, due: 1400, itemCount: 3 },
    ],
    rounds: [
      {
        id: 51, number: 1, sentAt: iso(20, 10), by: 'Μαρία', note: '',
        lines: [
          line(11, 'Κοτόπουλο σχάρας', { itemId: 601, unit: 1300, total: 1300, family: 1 }),
          line(12, 'Κρασί χύμα', { itemId: 701, unit: 450, total: 450, family: 1, isDrink: true }),
          line(13, 'Νερό 1L', { itemId: 702, unit: 200, total: 0, family: 1, onTheHouse: true, discount: 200 }),
          line(14, 'Σαλάτα', { itemId: 502, quantity: 0, unit: 750, total: 0, family: 1, cancelled: [{ count: 1, reason: 'Λάθος', by: 'Μαρία', at: iso(20, 20) }] }),
          line(15, 'Ψωμί & ντιπ', { itemId: 501, quantity: 2, unit: 450, total: 900, family: 2 }),
        ],
      },
      {
        id: 52, number: 2, sentAt: iso(20, 40), by: 'Μαρία', note: '',
        lines: [
          line(16, 'Κρασί χύμα', { itemId: 701, quantity: 2, unit: 450, total: 900, family: 1, isDrink: true }),
          line(17, 'Γλυκό ημέρας', { itemId: 801, unit: 500, total: 500, family: 2 }),
        ],
      },
    ],
    payments: [
      { id: 71, amount: 2000, method: 'card', family: 1, shareIndex: null, shareCount: null, by: 'Μαρία', at: iso(21, 4) },
      { id: 72, amount: 650, method: 'cash', family: 1, shareIndex: null, shareCount: null, by: 'Μαρία', at: iso(21, 6) },
    ],
    ...overrides,
  })
}
