import { api } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'

/** `/admin/api/printers`, spelled once (spec 2026-10-30-printers-page-design 1.8). */
export const BASE = '/admin/api/printers'

/**
 * The two scripts the production receipt composer lives in, in the order `orders_app/print_order_receipt.twig` loads
 * them: the Epson ePOS SDK, then the shared builder that wraps a canvas in an ePOS document.
 *
 * They are loaded ON DEMAND rather than from `bo_skeleton.twig`, because 250 KB of ePOS SDK on every back-office page
 * would be the cost of a button one page has. Nothing else in the back office composes a print document.
 */
export const COMPOSER_SCRIPTS = Object.freeze(['/assets/js/epos-2.24.0.js', '/assets/js/receipt-builder.js'])

/** How tall a canvas the test page is drawn on. It is cropped to the drawn height when it is wrapped. */
const CANVAS_HEIGHT = 1200

/** Each script's load, kept so a second test page does not append a second copy of either. */
const loading = new Map()

export const listPrinters = () => api.get(BASE)
export const createPrinter = (body) => api.post(BASE, body)
export const savePrinter = (id, body) => api.put(`${BASE}/${id}`, body)
export const removePrinter = (id) => api.delete(`${BASE}/${id}`)
// A body, empty but present, so the request carries `Content-Type: application/json` like every other write.
export const retryJobs = (id) => api.post(`${BASE}/${id}/retry`, {})
export const discardJobs = (id) => api.post(`${BASE}/${id}/discard`, {})

/**
 * The failures *Try again* cannot reach, which is what *Discard* is for (spec 1.7).
 *
 * `PrintJobsRepository::countFor()` counts `retryable` as a SUBSET of `failed` — the ones younger than
 * `PrinterHealth::STRANDED_AFTER_SECONDS` — so the stranded ones are the difference and never a column of their own.
 * Clamped at zero: a payload that disagreed with itself must not make the card offer a discard of minus three.
 */
export const stranded = (queued) => Math.max(0, (queued?.failed ?? 0) - (queued?.retryable ?? 0))

/** One `<script>` per source, appended once, resolved when the browser has run it. */
function loadScript(src) {
  if (!loading.has(src)) {
    loading.set(
      src,
      new Promise((resolve, reject) => {
        const element = document.createElement('script')
        element.src = src
        element.addEventListener('load', () => resolve())
        element.addEventListener('error', () => {
          // Forgotten, so a later attempt can try again rather than inherit this rejection for ever.
          loading.delete(src)
          reject(new Error(`Could not load ${src}`))
        })
        document.head.appendChild(element)
      })
    )
  }

  return loading.get(src)
}

/**
 * `window.ReceiptBuilder`, loading the two globals first if this page has not already.
 *
 * Sequentially, as the twig loads them: `canvasToEposXml()` constructs `new epson.ePOSBuilder()`, so the SDK has to be
 * there before the builder is called. Nothing is loaded when both globals are already present, which is also how the
 * component tests reach this without a network.
 */
async function composer() {
  for (const src of COMPOSER_SCRIPTS) {
    if (window.ReceiptBuilder && window.epson) break
    await loadScript(src)
  }
  if (!window.ReceiptBuilder || !window.epson) {
    throw new Error('The receipt composer did not load')
  }

  return window.ReceiptBuilder
}

/** The same cursor the shared builder draws with, so a test page is laid out the way a ticket is. */
function drawer(ctx, width) {
  const state = { y: 0 }
  return {
    center(text, size, bold = false) {
      ctx.font = `${bold ? 'bold ' : ''}${size}px monospace`
      ctx.textAlign = 'center'
      state.y += size
      ctx.fillText(text, width / 2, state.y)
      state.y += 8
    },
    left(text, size, bold = false) {
      ctx.font = `${bold ? 'bold ' : ''}${size}px monospace`
      ctx.textAlign = 'left'
      state.y += size
      ctx.fillText(text, 3, state.y)
      state.y += 8
    },
    separator() {
      state.y += 8
      ctx.lineWidth = 2
      ctx.beginPath()
      ctx.moveTo(0, state.y)
      ctx.lineTo(width, state.y)
      ctx.stroke()
      state.y += 12
    },
    height: () => state.y,
  }
}

/**
 * The test page, as an ePOS document, composed in the browser by the PRODUCTION composer (spec 1.3).
 *
 * A real ticket is a 576 px raster canvas wrapped by `ReceiptBuilder.canvasToEposXml()`. A server-composed *text*
 * document would be the first text print this system has ever produced, over a codepage the device may not have for
 * Greek, on a path production never uses — so a test page that printed while real tickets did not, or the reverse,
 * would answer the wrong question. This draws onto that same canvas at that same width and hands it to that same
 * wrapper, so the test page travels exactly the path a ticket travels.
 *
 * It names the printer it is a test OF, so a page that comes out of the wrong device says which one it was meant for.
 */
export async function composeTestPage(printer, now = new Date()) {
  const builder = await composer()
  const width = builder.W

  const canvas = document.createElement('canvas')
  canvas.width = width
  canvas.height = CANVAS_HEIGHT
  const ctx = canvas.getContext('2d')
  if (!ctx) {
    throw new Error('This browser has no 2D canvas, so no print document can be composed')
  }

  ctx.clearRect(0, 0, width, CANVAS_HEIGHT)
  ctx.fillStyle = 'white'
  ctx.fillRect(0, 0, width, CANVAS_HEIGHT)
  ctx.fillStyle = 'black'

  const d = drawer(ctx, width)
  d.center(t('printers.page.title'), 40, true)
  d.separator()
  d.left(printer.name, 34, true)
  d.left(t(`printers.role.${printer.role}`), 26)
  d.left(printer.printerAddress || t('printers.noAddress'), 26)
  d.left(now.toLocaleString('el-GR'), 26)
  d.separator()
  d.center(t('printers.page.worked'), 26)

  return builder.canvasToEposXml(ctx, d.height())
}

/**
 * Queue one test page for this printer.
 *
 * The printer is identified by **id** in the URL and never by name in the body: `print_jobs.printer` holds a name, and
 * a name a client supplies is a name a client can aim at another printer's queue (`TestPrinter`'s docblock).
 */
export async function sendTestPage(printer) {
  const xml = await composeTestPage(printer)

  return api.post(`${BASE}/${printer.id}/test`, { xml })
}
