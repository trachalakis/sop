import { api as defaultApi } from '../../lib/api.js'
import { loadComposer } from '../../lib/composerScripts.js'
import { count, money, periodLabel, waiterName } from './reports.js'

/** The queue's create endpoint: the one door every print in the system goes through. */
export const PRINT_JOBS_URL = '/admin/print-jobs/create'

const num = (n) => {
  const v = Number(n)
  return Number.isFinite(v) ? v : 0
}
const ratio = (part, whole) => (num(whole) > 0 ? num(part) / num(whole) : 0)

/**
 * The ticket as lines, before any pixel: header, the headline figures (the same ones the screen's cards show, formatted
 * by the same helpers), a rule, then one row per waiter. Pure: no canvas, no network, no clock.
 * `kind`: title | sub | stat {label,value} | rule | heading | row {name,tables,sales}.
 */
export function reportLines(data, t, { menuName = '' } = {}) {
  const lines = [{ kind: 'title', text: t('reports.ticket.title') }]
  const label = periodLabel(data && data.period)
  if (label) lines.push({ kind: 'sub', text: label })
  if (menuName) lines.push({ kind: 'sub', text: menuName })
  lines.push({ kind: 'rule' })

  const view = data && data.filters && data.filters.view
  let rows
  if (view === 'waiters') {
    const team = (data.waiters && data.waiters.team) || {}
    lines.push(
      { kind: 'stat', label: t('reports.kpi.sales'), value: money(team.sales) },
      { kind: 'stat', label: t('reports.kpi.tables'), value: count(team.tables) },
      { kind: 'stat', label: t('reports.waiter.kpi.guests'), value: count(team.guests) },
      { kind: 'stat', label: t('reports.kpi.cancelled'), value: money(team.cancelledAmount) },
    )
    rows = (data.waiters && data.waiters.list) || []
  } else {
    const k = (data && data.overview && data.overview.kpis) || {}
    const v = (name) => num(k[name] && k[name].value)
    lines.push(
      { kind: 'stat', label: t('reports.kpi.sales'), value: money(v('sales')) },
      { kind: 'stat', label: t('reports.kpi.tables'), value: count(v('tables')) },
      { kind: 'stat', label: t('reports.kpi.guests'), value: count(v('guests')) },
      { kind: 'stat', label: t('reports.kpi.avgPerTable'), value: money(ratio(v('tableSales'), v('tables'))) },
      { kind: 'stat', label: t('reports.kpi.perGuest'), value: money(ratio(v('guestSales'), v('guests'))) },
      { kind: 'stat', label: t('reports.kpi.cancelled'), value: money(v('cancelledAmount')) },
    )
    rows = (data && data.overview && data.overview.waiters) || []
  }
  if (rows.length) {
    lines.push({ kind: 'rule' }, { kind: 'heading', text: t('reports.ticket.waiters') })
    for (const r of rows) lines.push({ kind: 'row', name: waiterName(r.name, r.id), tables: count(r.tables), sales: money(r.sales) })
  }
  return lines
}

const PAD = 6
const GAP = 8
const SIZE = { title: 34, sub: 24, stat: 24, heading: 26, row: 24 }

function fit(ctx, text, max) {
  if (ctx.measureText(text).width <= max) return text
  let s = String(text)
  while (s.length > 1 && ctx.measureText(`${s}…`).width > max) s = s.slice(0, -1)
  return `${s}…`
}

/** Measure and draw are one walk, so the canvas ends exactly as tall as the ticket. */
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
    ctx.font = `${line.kind === 'title' || line.kind === 'heading' ? 'bold ' : ''}${size}px monospace`
    y += size
    if (draw) {
      if (line.kind === 'title' || line.kind === 'sub' || line.kind === 'heading') {
        ctx.textAlign = line.kind === 'heading' ? 'left' : 'center'
        ctx.fillText(fit(ctx, line.text, width - PAD * 2), line.kind === 'heading' ? PAD : width / 2, y)
      } else if (line.kind === 'stat') {
        ctx.textAlign = 'right'
        const valueW = ctx.measureText(line.value).width
        ctx.fillText(line.value, width - PAD, y)
        ctx.textAlign = 'left'
        ctx.fillText(fit(ctx, line.label, width - PAD * 2 - valueW - 12), PAD, y)
      } else {
        // row: name, then tables and sales in right-aligned columns
        const salesW = ctx.measureText('0000000,00 €').width
        ctx.textAlign = 'right'
        ctx.fillText(line.sales, width - PAD, y)
        ctx.fillText(line.tables, width - PAD - salesW - 10, y)
        ctx.textAlign = 'left'
        ctx.fillText(fit(ctx, line.name, width - PAD * 2 - salesW - 10 - ctx.measureText('0000').width - 12), PAD, y)
      }
    }
    y += GAP
  }
  return y + GAP * 2
}

/**
 * The report as ePOS XML: a raster on a 576 px canvas wrapped by the production `ReceiptBuilder.canvasToEposXml()`, as
 * every receipt is. Needs the composer already loaded (`printReport` does that); touches no network.
 * `opts.menuName` names the selected menu; `opts.canvas` is for tests.
 */
export function composeReportXml(data, t, opts = {}) {
  const builder = window.ReceiptBuilder
  if (!builder) throw new Error('The receipt composer is not loaded')
  const width = builder.W || 576
  const lines = reportLines(data, t, opts)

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

/** Compose and queue once, to the one chosen printer. Never throws: `{ok:true}` or `{ok:false, reason:'error'}`. */
export async function printReport(printer, data, t, { api = defaultApi, menuName = '' } = {}) {
  try {
    await loadComposer()
    const xml = composeReportXml(data, t, { menuName })
    const title = t('reports.ticket.jobTitle', { period: periodLabel(data && data.period) })
    await api.post(PRINT_JOBS_URL, { printer: printer.name, xml, title })
    return { ok: true }
  } catch (e) {
    return { ok: false, reason: 'error' }
  }
}
