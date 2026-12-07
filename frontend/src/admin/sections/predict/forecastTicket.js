import { api as defaultApi } from '../../lib/api.js'
import { loadComposer } from '../../lib/composerScripts.js'
import { t } from '../../lib/i18n.js'
import { ticketLines } from './predict.js'

/** The queue's create endpoint: the one door every print in the system goes through. */
export const PRINT_JOBS_URL = '/admin/print-jobs/create'

const PAD = 6
const GAP = 8
const SIZE = { title: 34, sub: 24, heading: 26, item: 24 }

function fit(ctx, text, max) {
  if (ctx.measureText(text).width <= max) return text
  let s = String(text)
  while (s.length > 1 && ctx.measureText(`${s}…`).width > max) s = s.slice(0, -1)
  return `${s}…`
}

/** Measure and draw are one walk, so the canvas ends exactly as tall as the ticket (as `reportTicket.js`). */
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
      y += GAP
      continue
    }
    const size = SIZE[line.kind]
    if (line.kind === 'heading') y += GAP
    ctx.font = `${line.kind === 'title' || line.kind === 'heading' ? 'bold ' : ''}${size}px monospace`
    y += size
    if (draw) {
      if (line.kind === 'title' || line.kind === 'sub') {
        ctx.textAlign = 'center'
        ctx.fillText(fit(ctx, line.text, width - PAD * 2), width / 2, y)
      } else if (line.kind === 'heading') {
        ctx.textAlign = 'left'
        ctx.fillText(fit(ctx, line.text, width - PAD * 2), PAD, y)
      } else {
        ctx.textAlign = 'right'
        const qtyW = ctx.measureText(line.qty).width
        ctx.fillText(line.qty, width - PAD, y)
        ctx.textAlign = 'left'
        ctx.fillText(fit(ctx, line.name, width - PAD * 2 - qtyW - 16), PAD, y)
      }
    }
    y += GAP
  }
  return y + GAP * 2
}

/** The forecast as ePOS XML: a raster on a 576 px canvas through `ReceiptBuilder.canvasToEposXml()`. No network. */
export function composeForecastXml(data, opts = {}) {
  const builder = window.ReceiptBuilder
  if (!builder) throw new Error('The receipt composer is not loaded')
  const width = builder.W || 576
  const lines = ticketLines(data)

  const canvas = opts.canvas || document.createElement('canvas')
  canvas.width = width
  canvas.height = 100
  const ctx = canvas.getContext('2d')
  if (!ctx) throw new Error('This browser has no 2D canvas, so no print document can be composed')

  const height = layout(ctx, lines, width, false)
  canvas.height = height // resizing clears the canvas
  ctx.fillStyle = 'white'
  ctx.fillRect(0, 0, width, height)
  ctx.fillStyle = 'black'
  layout(ctx, lines, width, true)
  return builder.canvasToEposXml(ctx, height)
}

/** Compose and queue once, to the chosen printer. Never throws: `{ok:true}` or `{ok:false, reason:'error'}`. */
export async function printForecast(printer, data, { api = defaultApi } = {}) {
  try {
    await loadComposer()
    const xml = composeForecastXml(data)
    const title = t('predict.ticket.jobTitle', { date: (data && data.dateLabel) || '' })
    await api.post(PRINT_JOBS_URL, { printer: printer.name, xml, title })
    return { ok: true }
  } catch (e) {
    return { ok: false, reason: 'error' }
  }
}
