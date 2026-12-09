// Payloads shaped exactly as the server writes them (`StaffOrdersData::payload`, `CreateStaffOrder`): Wednesday 9
// December 2026, "now" 13:05 Athens. Money is integer cents.

export const NOW = '2026-12-09T13:05:00+02:00'

export function item(id, name, extra = {}) {
  return {
    id,
    name,
    description: '',
    price: 300,
    priceUnit: 'piece',
    outOfStock: false,
    isDrink: false,
    menuPosition: 1,
    printerIds: [1],
    optionGroups: [],
    ...extra,
  }
}

export function staffMenu() {
  return {
    sections: [
      {
        id: 20,
        name: 'Φαγητό',
        items: [
          item(901, 'Πιάτο ημέρας', { price: 300 }),
          item(902, 'Χωριάτικη', { price: 250 }),
          item(903, 'Μπέργκερ', {
            price: 500,
            optionGroups: [{ id: 8, title: 'Ψήσιμο', required: true, max: 1, choices: [{ id: 81, name: 'Μέτριο', price: 0 }, { id: 82, name: 'Καλοψημένο', price: 0 }] },
              { id: 'extras', title: 'Extras', required: false, max: 2, choices: [{ id: 'x9', name: 'Τυρί', price: 50 }, { id: 'x10', name: 'Μπέικον', price: 75 }] }],
          }),
          item(904, 'Ψάρι ημέρας', { price: 1500, priceUnit: 'kg' }),
          item(905, 'Μουσακάς', { price: 350, outOfStock: true }),
        ],
      },
      {
        id: 21,
        name: 'Ποτά',
        items: [
          item(911, 'Νερό 500 ml', { price: 30, isDrink: true, printerIds: [3] }),
          item(912, 'Freddo espresso', { price: 100, isDrink: true, printerIds: [3] }),
        ],
      },
      { id: 22, name: 'Άδεια', items: [] },
    ],
  }
}

export const PRINTERS = [
  { id: 3, name: 'Μπαρ', isReceiptPrinter: false },
  { id: 1, name: 'Κουζίνα', isReceiptPrinter: false },
  { id: 2, name: 'Receipts', isReceiptPrinter: true },
]

export function months() {
  return [
    {
      key: '2026-12',
      label: 'Δεκέμβριος 2026',
      orders: 2,
      total: 730,
      list: [
        { id: 77, day: 'Τρί 8', time: '17:20', items: '2× Πιάτο ημέρας, Νερό 500 ml', total: 630 },
        { id: 70, day: 'Δευ 1', time: '12:30', items: 'Freddo espresso', total: 100 },
      ],
    },
    {
      key: '2026-11',
      label: 'Νοέμβριος 2026',
      orders: 1,
      total: 250,
      list: [{ id: 60, day: 'Σάβ 14', time: '17:05', items: 'Χωριάτικη', total: 250 }],
    },
  ]
}

export function payload(over = {}) {
  return {
    serverNow: NOW,
    user: { name: 'Μαρία Κ.' },
    menu: staffMenu(),
    printers: PRINTERS,
    thisMonth: { key: '2026-12', label: 'Δεκέμβριος 2026', orders: 2, total: 730 },
    months: months(),
    allTime: { total: 980, since: '2026-11' },
    ...over,
  }
}

export function emptyPayload(over = {}) {
  return payload({ thisMonth: { key: '2026-12', label: 'Δεκέμβριος 2026', orders: 0, total: 0 }, months: [], allTime: { total: 0, since: null }, ...over })
}

/** The 201 answer to sending 2× Πιάτο ημέρας and a Νερό with the note «χωρίς αλάτι». */
export function sentAnswer(over = {}) {
  const base = payload({
    thisMonth: { key: '2026-12', label: 'Δεκέμβριος 2026', orders: 3, total: 1360 },
    months: [{ ...months()[0], orders: 3, total: 1360, list: [{ id: 88, day: 'Τετ 9', time: '13:05', items: '2× Πιάτο ημέρας, Νερό 500 ml', total: 630 }, ...months()[0].list] }, months()[1]],
    allTime: { total: 1610, since: '2026-11' },
  })
  return {
    ...base,
    order: {
      id: 88,
      ticketNumber: 14,
      total: 630,
      note: 'χωρίς αλάτι',
      lines: [
        { id: 501, name: 'Πιάτο ημέρας', quantity: 2, total: 600, unit: 300, note: '', options: [], weight: null, isDrink: false, menuPosition: 1, printerIds: [1] },
        { id: 502, name: 'Νερό 500 ml', quantity: 1, total: 30, unit: 30, note: '', options: [], weight: null, isDrink: true, menuPosition: 2, printerIds: [3] },
      ],
    },
    ...over,
  }
}
