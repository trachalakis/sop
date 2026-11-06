import { api } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'

/** The queue's create endpoint, the floor's write path; the same one every print in the system goes through. */
export const PRINT_JOBS_URL = '/admin/print-jobs/create'
export const GRAPHQL_URL = '/admin/graph-ql'
/** The 576 px ticket width every thermal printer here is fed. */
const WIDTH = 576
/** `drawReceiptOnCanvas` clears and paints 5000 px; the canvas has to be at least that tall. */
const CANVAS_HEIGHT = 5000

/**
 * The two scripts the floor's tickets are composed with: the Epson ePOS SDK, then `receipt-canvas.js`, whose global
 * `drawReceiptOnCanvas()` lays out a take-away ticket (header `TAKE AWAY` / `#N`, notes, lines, receipt total). Loaded
 * ON DEMAND, here only: a tablet that never prints should not pay for 250 KB of SDK.
 */
export const COMPOSER_SCRIPTS = Object.freeze(['/assets/js/epos-2.24.0.js', '/assets/js/receipt-canvas.js'])

/** Each script's load, kept so a second print does not append a second copy of either. */
const loading = new Map()

function loadScript(src) {
  if (!loading.has(src)) {
    loading.set(
      src,
      new Promise((resolve, reject) => {
        const element = document.createElement('script')
        element.src = src
        element.addEventListener('load', () => resolve())
        element.addEventListener('error', () => {
          loading.delete(src) // forgotten, so a later attempt can try again
          reject(new Error(`Could not load ${src}`))
        })
        document.head.appendChild(element)
      })
    )
  }
  return loading.get(src)
}

const composerReady = () => Boolean(window.epson && typeof window.drawReceiptOnCanvas === 'function')

/** Load the SDK and the receipt canvas script if the page has not already (sequentially: the second uses the first). */
async function loadComposer() {
  for (const src of COMPOSER_SCRIPTS) {
    if (composerReady()) break
    await loadScript(src)
  }
  if (!composerReady()) throw new Error('The receipt composer did not load')
}

/** A GraphQL request: the endpoint reads the RAW body as the query, so it cannot go through the JSON `api` client. */
async function graphql(query, { cached = false } = {}) {
  const response = await fetch(cached ? `${GRAPHQL_URL}?useCachedResults=true` : GRAPHQL_URL, {
    method: 'POST',
    credentials: 'same-origin',
    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    body: query,
  })
  if (response.status === 401) {
    window.location.assign('/login')
    throw new Error('unauthenticated')
  }
  const body = await response.json().catch(() => null)
  if (!response.ok || !body || body.errors || !body.data) throw new Error('GraphQL request failed')
  return body.data
}

// ── the ticket's figures ────────────────────────────────────────────────────────────────────────────────────────
/** One line's price the way the floor prices it: weight-scaled unit price, plus extras, times quantity, less discount. */
export function entryPrice(entry) {
  let price = entry.menuItemPrice ?? entry.menuItem?.price ?? 0
  const weight = entry.weight
  if (weight > 0) price = weight < 1000 ? price - price * ((1000 - weight) / 1000) : price + price * ((weight - 1000) / 1000)
  for (const extra of entry.orderEntryExtras || []) price += extra.price || 0
  return round1(price * entry.quantity - (entry.discount || 0))
}

export const entriesTotal = (entries) => round1(entries.reduce((n, e) => n + entryPrice(e), 0))
const round1 = (n) => Math.round(n * 10) / 10

/** `getTranslation(menuItem, 'el')` for the canvas: the canvas also asks for 'en' and reads `.name`, so never undefined. */
function translationOf(menuItem, language) {
  const all = menuItem.translations || []
  return all.find((x) => x.language === language) || (language === 'el' ? all[0] : null) || { name: '' }
}

const PRINTERS_QUERY = '{ printers { id, name, printerAddress, isReceiptPrinter } }'

// One read of an order serves two screens: the reprint below, and the editor (`loadOrder`), which needs each line's
// stored cancellations to show them. It is a FloorQueries site (tests/Support/FloorQueries.php), so the per-item
// routing alias `printers: effectivePrinters` must stay.
const orderQuery = (id) => `{
  order(id: ${id}) {
    id, ticketNumber,
    orderEntryGroups {
      id, createdAt, notes
      orderEntries {
        id, discount, discountReason, timing, family, quantity, notes, menuItemPrice, weight,
        menuItem {
          id, isDrink, price, priceUnit, translations { name, language }, menuPosition,
          printers: effectivePrinters { id, name, printerAddress }
        },
        orderEntryExtras { name, price },
        orderEntryCancellations { id, createdAt, cancellationReason }
      }
    }
  }
}`

/**
 * Printing for the Take-away app.
 *
 * `printEntries` is the one door every ticket goes through (reprint here; the new-order and accepted-request flows
 * call it directly): for each printer it composes the 576 px ePOS raster with the production canvas script, from the
 * lines that printer serves (each line's `menuItem.printers`, which is the effective routing), and queues it with
 * `POST /admin/print-jobs/create {printer, xml, title}`. It resolves with how many jobs were QUEUED, which is all this
 * can know: nothing here says the paper came out.
 */
export function useTakeoutPrint() {
  let printersPromise = null
  /** The device list, read once per page (the cached GraphQL read the floor apps use). */
  function printers() {
    if (!printersPromise) {
      printersPromise = graphql(PRINTERS_QUERY, { cached: true }).then((data) => data.printers || [])
      printersPromise.catch(() => { printersPromise = null })
    }
    return printersPromise
  }

  let canvas = null
  function context() {
    if (!canvas) {
      canvas = document.createElement('canvas')
      canvas.width = WIDTH
      canvas.height = CANVAS_HEIGHT
    }
    const ctx = canvas.getContext('2d')
    if (!ctx) throw new Error('This browser has no 2D canvas, so no print document can be composed')
    return ctx
  }

  /**
   * @param entries order lines as the canvas expects: `{timing, quantity, weight, notes, menuItemPrice,
   *   menuItem: {price, menuPosition, translations, printers: [{id}]}, orderEntryExtras: [{name, price}]}`.
   * @param options `ticketNumber`, `notes`; `label` 'TAKE AWAY' (default) or 'REPRINT' (the same ticket, marked as a
   *   copy in its notes block); `markAsPaid` true when the customer pays now, so the receipt printer prints one copy
   *   (otherwise two: one for the till, one to hand over); `only` 'customer' (receipt printers) or 'kitchen' (the rest).
   * @returns `{ queued }`: the jobs the queue accepted. Rejects if the composer cannot load or a POST fails.
   */
  async function printEntries(entries, { ticketNumber, notes = '', label = 'TAKE AWAY', markAsPaid = false, only = null } = {}) {
    const [list] = await Promise.all([printers(), loadComposer()])
    const reprint = label === 'REPRINT'
    const title = t(reprint ? 'takeout.print.titleReprint' : 'takeout.print.title', { number: ticketNumber })
    // receipt-canvas.js knows two headers for this app's tickets; a reprint is the take-away ticket marked as a copy.
    const header = {
      label: 'TAKE AWAY',
      ticketNumber,
      notes: [reprint ? 'REPRINT' : '', notes || ''].filter(Boolean).join('\n'),
    }
    const helpers = {
      hasManyFamilies: false,
      getTranslation: translationOf,
      calculateOrderEntryPrice: entryPrice,
      total: entriesTotal(entries),
    }
    const selected = list.filter((p) => (only === 'customer' ? p.isReceiptPrinter : only === 'kitchen' ? !p.isReceiptPrinter : true))

    let queued = 0
    for (const printer of selected) {
      const ctx = context()
      const { orderEntriesCount, canvasHeight } = window.drawReceiptOnCanvas(ctx, printer, entries, header, helpers)
      if (orderEntriesCount === 0) continue
      const builder = new window.epson.ePOSBuilder()
      builder.addImage(ctx, 0, 0, WIDTH, canvasHeight, builder.COLOR_1, builder.MODE_MONO)
      builder.addFeedLine(5)
      builder.addCut(builder.CUT_FEED)
      const xml = builder.toString()
      const copies = printer.isReceiptPrinter && !markAsPaid && !reprint ? 2 : 1
      for (let i = 0; i < copies; i++) {
        await api.post(PRINT_JOBS_URL, { printer: printer.name, xml, title })
        queued++
      }
    }
    return { queued }
  }

  /** An order and its lines as the editor and the reprint read them (GraphQL `order(id:)`); rejects if it is gone. */
  async function loadOrder(orderId) {
    const id = Number(orderId)
    if (!Number.isInteger(id) || id <= 0) throw new Error('Invalid order id')
    const { order } = await graphql(orderQuery(id))
    if (!order) throw new Error('Order not found')
    return order
  }

  /**
   * Print an existing order again: read its lines and per-line routing with GraphQL `order(id:)`, drop lines with nothing left
   * on them, and send them through `printEntries` as a REPRINT. `which` 'customer' goes to the receipt printers only,
   * 'kitchen' to the others. Resolves `{queued}`.
   */
  async function reprint(orderId, which) {
    const order = await loadOrder(orderId)
    const groups = order.orderEntryGroups || []
    // a line with nothing left on it prints nothing; a line with some units cancelled still prints, at its new quantity
    const entries = groups.flatMap((g) => g.orderEntries || []).filter((e) => e.quantity > 0)
    const notes = [...new Set(groups.map((g) => (g.notes || '').trim()).filter(Boolean))].join('\n')
    return printEntries(entries, { ticketNumber: order.ticketNumber, notes, label: 'REPRINT', only: which === 'kitchen' ? 'kitchen' : 'customer' })
  }

  return { printEntries, reprint, loadOrder }
}
