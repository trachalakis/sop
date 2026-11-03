import { api } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'
import { qty } from './format.js'

/** The queue's create endpoint, the floor's write path; the same one every print in the system goes through. */
export const PRINT_JOBS_URL = '/admin/print-jobs/create'

/**
 * The two scripts the production receipt composer lives in, in the order `orders_app/print_order_receipt.twig` and the
 * Printers page load them: the Epson ePOS SDK, then the shared builder whose `canvasToEposXml()` wraps a canvas in an
 * ePOS document. Loaded ON DEMAND, here only: 250 KB of SDK on a phone that mostly never prints is the cost of a button.
 * (The Users app and the back office never import across, so this is the Printers page's loader, copied.)
 */
export const COMPOSER_SCRIPTS = Object.freeze(['/assets/js/epos-2.24.0.js', '/assets/js/receipt-builder.js'])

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
 * `window.ReceiptBuilder`, loading the two globals first if the page has not already. Sequentially, as the twig loads
 * them: `canvasToEposXml()` constructs `new epson.ePOSBuilder()`, so the SDK has to be there before the builder runs.
 */
async function composer() {
  for (const src of COMPOSER_SCRIPTS) {
    if (window.ReceiptBuilder && window.epson) break
    await loadScript(src)
  }
  if (!window.ReceiptBuilder || !window.epson) throw new Error('The receipt composer did not load')
  return window.ReceiptBuilder
}

/** What the queue's list calls this job. */
export const ticketTitle = (dateLabel) => t('shopping.ticket.jobTitle', { date: dateLabel })

/**
 * The ticket as lines, before any pixel: a header (the list's date and note), then for each supplier its name and
 * contact/phone, then each line as quantity + unit + supply name (+ the supply's note). **No prices, no total**: this
 * is a shopping list handed to whoever goes to buy, not a bill. `groups` is the screen's own grouping (so the paper
 * and the screen cannot disagree about who supplies what); `suppliers` is only looked up for contact details.
 *
 * Both the preview in the dialog and the canvas are drawn from these lines.
 */
export function ticketLines({ dateLabel, note, groups, suppliers }) {
  const lines = [
    { kind: 'title', text: t('shopping.ticket.title') },
    { kind: 'date', text: dateLabel },
  ]
  const trimmed = String(note ?? '').trim()
  if (trimmed !== '') lines.push({ kind: 'note', text: t('shopping.ticket.note', { note: trimmed }) })
  lines.push({ kind: 'rule', text: '' })

  const byId = new Map((suppliers || []).map((s) => [s.id, s]))
  for (const group of groups) {
    lines.push({ kind: 'supplier', text: group.supplierName })
    const supplier = group.supplierId == null ? null : byId.get(group.supplierId)
    const contact = [supplier?.contact, supplier?.phone].map((v) => String(v ?? '').trim()).filter((v) => v !== '').join(' · ')
    if (contact !== '') lines.push({ kind: 'contact', text: contact })
    for (const item of group.items) {
      lines.push({ kind: 'item', text: `${qty(item.quantity)} ${item.unit} ${item.name}` })
      const itemNote = String(item.note ?? '').trim()
      if (itemNote !== '') lines.push({ kind: 'itemNote', text: itemNote })
    }
  }
  return lines
}

const PAD = 6
const GAP = 6
/** kind -> [font size, bold, alignment, left indent of every row, left indent of a wrapped continuation] */
const STYLE = {
  title: [32, true, 'center', 0, 0],
  date: [24, false, 'center', 0, 0],
  note: [24, false, 'left', 0, 0],
  supplier: [28, true, 'left', 0, 0],
  contact: [22, false, 'left', 0, 0],
  item: [28, false, 'left', 0, 30],
  itemNote: [22, false, 'left', 30, 0],
}

/** Break a text into rows no wider than `max` px at the font already set on `ctx`: at spaces, and inside a word only when one alone is too wide. */
function wrap(ctx, text, max) {
  const rows = []
  for (const paragraph of String(text).split('\n')) {
    let row = ''
    for (const word of paragraph.split(' ')) {
      const candidate = row ? `${row} ${word}` : word
      if (ctx.measureText(candidate).width <= max) {
        row = candidate
        continue
      }
      if (row) rows.push(row)
      row = word
      while (row.length > 1 && ctx.measureText(row).width > max) {
        let cut = row.length - 1
        while (cut > 1 && ctx.measureText(row.slice(0, cut)).width > max) cut--
        rows.push(row.slice(0, cut))
        row = row.slice(cut)
      }
    }
    rows.push(row)
  }
  return rows
}

/**
 * Lay the lines out down the canvas (and draw them when `draw`), returning the y they end at. Measuring and drawing are
 * the same walk, so the canvas is made exactly as tall as the ticket and the raster is cropped to what was drawn.
 */
function layout(ctx, lines, width, draw) {
  let y = 0
  for (const line of lines) {
    if (line.kind === 'rule') {
      y += GAP
      if (draw) {
        ctx.lineWidth = 2
        ctx.beginPath()
        ctx.moveTo(0, y)
        ctx.lineTo(width, y)
        ctx.stroke()
      }
      y += GAP * 2
      continue
    }
    const [size, bold, align, indent, hang] = STYLE[line.kind]
    if (line.kind === 'supplier') y += size / 2 // air above each supplier
    ctx.font = `${bold ? 'bold ' : ''}${size}px monospace`
    ctx.textAlign = align
    const rows = wrap(ctx, line.text, width - PAD * 2 - indent - hang)
    rows.forEach((row, i) => {
      y += size
      if (draw) {
        const x = align === 'center' ? width / 2 : PAD + indent + (i > 0 ? hang : 0)
        ctx.fillText(row, x, y)
      }
      y += GAP
    })
  }
  return y + GAP * 2
}

/**
 * The ticket as an ePOS document, composed in the browser by the PRODUCTION composer: a 576 px raster wrapped by
 * `ReceiptBuilder.canvasToEposXml()`, as every receipt is, and as the Printers page's test page is — a text document
 * would be a path production never uses, over a codepage the device may not have for Greek.
 */
export async function composeTicket(input) {
  const builder = await composer()
  const width = builder.W
  const lines = ticketLines(input)

  const canvas = document.createElement('canvas')
  canvas.width = width
  canvas.height = 100
  const ctx = canvas.getContext('2d')
  if (!ctx) throw new Error('This browser has no 2D canvas, so no print document can be composed')

  const height = layout(ctx, lines, width, false)
  canvas.height = height // resizing clears the canvas, and the context's state with it
  ctx.clearRect(0, 0, width, height)
  ctx.fillStyle = 'white'
  ctx.fillRect(0, 0, width, height)
  ctx.fillStyle = 'black'
  layout(ctx, lines, width, true)

  return builder.canvasToEposXml(ctx, height)
}

/**
 * Compose the ticket and queue it: `POST /admin/print-jobs/create` with `{printer, xml, title}`. The printer goes by
 * NAME, which is what `print_jobs.printer` holds; `created_by` is stamped server-side from the session, never sent.
 * Resolves when the job is QUEUED, which is all this can know: nothing here says the paper came out.
 */
export async function sendTicket({ printer, ...input }) {
  const xml = await composeTicket(input)
  return api.post(PRINT_JOBS_URL, { printer: printer.name, xml, title: ticketTitle(input.dateLabel) })
}
