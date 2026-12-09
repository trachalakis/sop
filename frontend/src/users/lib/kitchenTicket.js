// How an order line of a payload becomes an entry of `receipt-canvas.js`'s `drawReceiptOnCanvas()` — shared by the
// waiter Orders app's kitchen tickets and the My orders (ΑΥΤΟΠΑΡΑΔΟΣΗ) ticket. Moved out of
// sections/orders/useOrdersPrint.js. A line is `OrderData::line()`'s shape: money in integer cents.

/** The payload line, shaped as receipt-canvas.js reads an entry; `family` defaults to the line's own. */
export function ticketEntry(line, family = line.family) {
  return {
    timing: line.isDrink ? 6 : 1,
    quantity: line.quantity,
    weight: line.weight ?? null,
    notes: line.note || '',
    family,
    // a receipt printer prints only entries with menuItemPrice > 0; the bill carries the money, the ticket the dish
    menuItemPrice: line.unit > 0 ? line.unit / 100 : 1,
    menuItem: {
      menuPosition: line.menuPosition ?? 0,
      translations: [{ name: line.name, language: 'el' }],
      printers: (line.printerIds || []).map((id) => ({ id })),
    },
    orderEntryExtras: (line.options || []).map((name) => ({ name })),
    totalCents: line.total ?? 0,
  }
}

/**
 * The composer's helpers for `ticketEntry` entries. It asks for 'el' and 'en' (the latter only to spare "Bread" its
 * tick boxes): the item's name for both. `extra` adds keys such as `total` (euros, printed on a receipt printer).
 */
export function ticketHelpers(hasManyFamilies, extra = {}) {
  return {
    hasManyFamilies: Boolean(hasManyFamilies),
    getTranslation: (menuItem) => ({ name: (menuItem.translations && menuItem.translations[0] && menuItem.translations[0].name) || '' }),
    calculateOrderEntryPrice: (entry) => (entry.totalCents || 0) / 100,
    ...extra,
  }
}
