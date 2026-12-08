import { api } from './api.js'

// The floor's ticket plumbing, shared by the Take-away and the waiter Orders apps (moved out of
// sections/take-out/useTakeoutPrint.js): load the composer on demand, give it a canvas, wrap the raster it paints in
// ePOS XML, and queue the document. Every caller reports QUEUED — nothing here can know the paper came out.

/** The queue's create endpoint, the floor's write path; the same one every print in the system goes through. */
export const PRINT_JOBS_URL = '/admin/print-jobs/create'
/** The 576 px ticket width every thermal printer here is fed. */
export const TICKET_WIDTH = 576
/** `drawReceiptOnCanvas` clears and paints 5000 px; the canvas has to be at least that tall. */
const CANVAS_HEIGHT = 5000

/**
 * The two scripts the floor's tickets are composed with: the Epson ePOS SDK, then `receipt-canvas.js`, whose global
 * `drawReceiptOnCanvas()` lays out a kitchen / take-away ticket. Loaded ON DEMAND: a tablet that never prints should
 * not pay for 250 KB of SDK.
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
export async function loadComposer() {
  for (const src of COMPOSER_SCRIPTS) {
    if (composerReady()) break
    await loadScript(src)
  }
  if (!composerReady()) throw new Error('The receipt composer did not load')
}

let canvas = null
/** The one 576 × 5000 canvas every ticket is painted on, in turn. */
export function ticketContext() {
  if (!canvas) {
    canvas = document.createElement('canvas')
    canvas.width = TICKET_WIDTH
    canvas.height = CANVAS_HEIGHT
  }
  const ctx = canvas.getContext('2d')
  if (!ctx) throw new Error('This browser has no 2D canvas, so no print document can be composed')
  return ctx
}

/** The painted raster (its top `height` px) as an ePOS document: the image, a feed, a cut. */
export function eposXml(ctx, height) {
  const builder = new window.epson.ePOSBuilder()
  builder.addImage(ctx, 0, 0, TICKET_WIDTH, height, builder.COLOR_1, builder.MODE_MONO)
  builder.addFeedLine(5)
  builder.addCut(builder.CUT_FEED)
  return builder.toString()
}

/**
 * Paint one printer's ticket with `drawReceiptOnCanvas` and wrap it. `xml` is null when the composer found nothing
 * for that printer (its own routing rule), which callers skip.
 */
export function composeFor(printer, entries, header, helpers) {
  const ctx = ticketContext()
  const { orderEntriesCount, canvasHeight } = window.drawReceiptOnCanvas(ctx, printer, entries, header, helpers)
  if (orderEntriesCount === 0) return { count: 0, xml: null }
  return { count: orderEntriesCount, xml: eposXml(ctx, canvasHeight) }
}

/** Queue one document. Rejects when the queue refuses it. */
export function queueTicket({ printer, xml, title }) {
  return api.post(PRINT_JOBS_URL, { printer, xml, title })
}
