import { t, plural } from '../../lib/i18n.js'
import { familyLabel, money, timeLabel } from './labels.js'

// The bill as a ticket: a pure model built from the order payload (`ticketsFor`), then drawn on a 576 px canvas
// (`drawBill`) — the same model the PrintBill screen previews in HTML, so paper and preview cannot disagree. Every
// figure on it (line totals, family totals, total, what is left) is the server's; the only thing done here is merging
// lines of the same item at the same unit price, which adds server line totals together and invents nothing.
// The date and time come from the payload's `serverNow`, formatted el-GR in Europe/Athens — never the device clock.

const dateFmt = new Intl.DateTimeFormat('el-GR', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'Europe/Athens' })

/** The lines of `rounds` that belong on a bill: something on them (quantity > 0) and worth something (total ≠ 0). */
function billLines(order, family = null) {
  const out = []
  for (const round of order.rounds || []) {
    for (const ln of round.lines || []) {
      if (!(ln.quantity > 0) || !ln.total) continue
      if (family !== null && ln.family !== family) continue
      out.push(ln)
    }
  }
  return out
}

/** Merge per item + unit price, in first-appearance order: quantities and server line totals summed. */
export function mergeLines(lines) {
  const byKey = new Map()
  const out = []
  for (const ln of lines) {
    const key = `${ln.itemId}:${ln.unit}`
    const seen = byKey.get(key)
    if (seen) {
      seen.qty += ln.quantity
      seen.total += ln.total
    } else {
      const row = { qty: ln.quantity, name: ln.name, total: ln.total }
      byKey.set(key, row)
      out.push(row)
    }
  }
  return out
}

const methodLabel = (m) => t(`orders.pay.method.${m}`)
const paymentRow = (p) => ({ label: methodLabel(p.method), time: timeLabel(p.at), amount: p.amount })

function guestsLine(order) {
  const parts = [plural('orders.tile.adults', order.adults || 0)]
  if (order.children > 0) parts.push(plural('orders.tile.children', order.children))
  return parts.join(' · ')
}

/**
 * The payments block and what is left. `payments` is the scope's payments; `due` the scope's due from the payload.
 * Shown only when asked; and with nothing paid and nothing settled it would only repeat the total, so it is left off.
 */
function paymentsPart(showPayments, payments, due, total) {
  if (!showPayments) return { payments: [], toPay: null }
  if (!payments.length && due === total) return { payments: [], toPay: null }
  return { payments: payments.map(paymentRow), toPay: due }
}

/**
 * The tickets for the bill. `mode` 'one' → one ticket for the table (its lines grouped by family with subtotals when
 * `groupByFamily` and the table has more than one family with something on it); 'family' → one ticket per family in
 * `familyNs` (in the table's family order), listing only that family's lines and payments.
 *
 * Ticket model: `{title, guestsLine, date, time, waiter, family, blocks:[{heading, lines:[{qty,name,total}], subtotal}],
 * total, payments:[{label,time,amount}], toPay, footer}` — `toPay` is cents (> 0: ΥΠΟΛΟΙΠΟ, ≤ 0: ΕΞΟΦΛΗΘΗΚΕ) or null.
 */
export function ticketsFor(order, { mode = 'one', familyNs = [], groupByFamily = true, showPayments = true } = {}) {
  if (!order) return []
  const stamp = order.serverNow ? new Date(order.serverNow) : null
  const base = {
    date: stamp && !Number.isNaN(stamp.getTime()) ? dateFmt.format(stamp) : '',
    time: order.serverNow ? timeLabel(order.serverNow) : '',
    waiter: order.waiter || '',
    footer: [t('orders.ticket.thanks'), t('orders.ticket.notReceipt')],
  }
  const families = order.families || []
  const tableName = order.table ? order.table.name : ''

  if (mode === 'family') {
    const wanted = new Set(familyNs)
    return families
      .filter((f) => wanted.has(f.n))
      .map((f) => {
        const label = f.label || familyLabel(f.n)
        const payments = (order.payments || []).filter((p) => p.family === f.n)
        return {
          ...base,
          family: f.n,
          familyLabel: label,
          title: t('orders.ticket.tableFamily', { name: tableName, label }),
          guestsLine: '',
          blocks: [{ heading: null, lines: mergeLines(billLines(order, f.n)), subtotal: null }],
          total: f.total,
          ...paymentsPart(showPayments, payments, f.due, f.total),
        }
      })
  }

  const withLines = families.filter((f) => billLines(order, f.n).length > 0)
  let blocks
  if (groupByFamily && withLines.length > 1) {
    blocks = withLines.map((f) => {
      const label = f.label || familyLabel(f.n)
      return { heading: t('orders.ticket.family', { label }), lines: mergeLines(billLines(order, f.n)), subtotal: f.total, subtotalLabel: t('orders.ticket.subtotal', { label }) }
    })
  } else {
    blocks = [{ heading: null, lines: mergeLines(billLines(order)), subtotal: null }]
  }
  return [{
    ...base,
    family: null,
    familyLabel: null,
    title: t('orders.ticket.table', { name: tableName }),
    guestsLine: guestsLine(order),
    blocks,
    total: order.total,
    ...paymentsPart(showPayments, order.payments || [], order.due, order.total),
  }]
}

// ── drawing ─────────────────────────────────────────────────────────────────────────────────────────────────────

export const BILL_WIDTH = 576
const PAD = 8
const GAP = 8
const QTY_W = 64

/** The ticket as drawable rows, top to bottom. */
function rowsOf(model, siteName) {
  const rows = []
  if (siteName) rows.push({ kind: 'center', text: siteName, size: 32, bold: true })
  rows.push({ kind: 'center', text: t('orders.ticket.heading'), size: 26, bold: true })
  rows.push({ kind: 'rule' })
  rows.push({ kind: 'pair', left: model.title, right: model.date, size: 24, bold: true })
  rows.push({ kind: 'pair', left: model.waiter ? t('orders.ticket.waiter', { name: model.waiter }) : '', right: model.time, size: 22 })
  if (model.guestsLine) rows.push({ kind: 'left', text: model.guestsLine, size: 22 })
  rows.push({ kind: 'rule' })
  for (const block of model.blocks) {
    if (block.heading) rows.push({ kind: 'left', text: block.heading, size: 24, bold: true, before: 6 })
    for (const ln of block.lines) rows.push({ kind: 'item', qty: `${ln.qty}×`, name: ln.name, right: money(ln.total), size: 24 })
    if (block.subtotal != null) rows.push({ kind: 'pair', left: block.subtotalLabel, right: money(block.subtotal), size: 22 })
  }
  rows.push({ kind: 'rule' })
  rows.push({ kind: 'pair', left: t('orders.ticket.total'), right: money(model.total), size: 30, bold: true })
  for (const p of model.payments) rows.push({ kind: 'pair', left: t('orders.ticket.paidLine', { label: p.label, time: p.time }), right: `−${money(p.amount)}`, size: 22 })
  if (model.toPay != null) {
    if (model.toPay > 0) rows.push({ kind: 'pair', left: t('orders.ticket.toPay'), right: money(model.toPay), size: 28, bold: true })
    else rows.push({ kind: 'center', text: t('orders.ticket.paidInFull'), size: 28, bold: true })
  }
  rows.push({ kind: 'rule' })
  for (const f of model.footer) rows.push({ kind: 'center', text: f, size: 22 })
  return rows
}

function fit(ctx, text, max) {
  const s0 = String(text ?? '')
  if (max <= 0) return ''
  if (ctx.measureText(s0).width <= max) return s0
  let s = s0
  while (s.length > 1 && ctx.measureText(`${s}…`).width > max) s = s.slice(0, -1)
  return `${s}…`
}

/** One walk measures, the same walk draws: the canvas ends exactly as tall as the ticket. */
function layout(ctx, rows, width, draw) {
  let y = GAP
  for (const row of rows) {
    if (row.kind === 'rule') {
      y += GAP
      if (draw) {
        ctx.lineWidth = 2
        ctx.beginPath()
        ctx.moveTo(0, y)
        ctx.lineTo(width, y)
        ctx.stroke()
      }
      y += GAP + 4
      continue
    }
    y += (row.before || 0) + row.size
    if (draw) {
      ctx.font = `${row.bold ? 'bold ' : ''}${row.size}px monospace`
      if (row.kind === 'center') {
        ctx.textAlign = 'center'
        ctx.fillText(fit(ctx, row.text, width - PAD * 2), width / 2, y)
      } else if (row.kind === 'left') {
        ctx.textAlign = 'left'
        ctx.fillText(fit(ctx, row.text, width - PAD * 2), PAD, y)
      } else {
        ctx.textAlign = 'right'
        const right = row.right || ''
        const rightW = right ? ctx.measureText(right).width : 0
        if (right) ctx.fillText(right, width - PAD, y)
        ctx.textAlign = 'left'
        if (row.kind === 'item') {
          ctx.fillText(row.qty, PAD, y)
          ctx.fillText(fit(ctx, row.name, width - PAD * 2 - QTY_W - rightW - 12), PAD + QTY_W, y)
        } else {
          ctx.fillText(fit(ctx, row.left, width - PAD * 2 - rightW - 12), PAD, y)
        }
      }
    }
    y += GAP
  }
  return y + GAP * 3
}

/**
 * Paint `model` on `ctx` (576 px wide) and return the height used. The canvas is grown if the ticket is taller than it
 * (growing clears it, which is fine: the whole ticket is painted after), then whitened over the ticket's height.
 */
export function drawBill(ctx, model, { siteName = '' } = {}) {
  const rows = rowsOf(model, siteName)
  const width = BILL_WIDTH
  const height = layout(ctx, rows, width, false)
  if (ctx.canvas && ctx.canvas.height < height) ctx.canvas.height = height
  ctx.fillStyle = 'white'
  ctx.fillRect(0, 0, width, height)
  ctx.fillStyle = 'black'
  layout(ctx, rows, width, true)
  return height
}
