import { ref, unref } from 'vue'
import { loadComposer, composeFor, queueTicket, ticketContext, eposXml } from '../../lib/ticketPrint.js'
import { t } from '../../lib/i18n.js'
import { drawBill } from './billTicket.js'
import { siteNameOf } from './labels.js'

// Kitchen tickets of the waiter Orders app. Each ticket is composed in the browser by the production
// `receipt-canvas.js` (`drawReceiptOnCanvas`, whose own routing rule decides what each printer gets) and queued with
// `POST /admin/print-jobs/create`. Nothing here throws and nothing claims paper came out: a printer whose ticket
// could not be queued is listed in `failures`, each with a `retry()` that composes and queues just that ticket again.

/** The order lines `ids` of the payload, shaped as receipt-canvas.js reads an entry. */
function entryOf(line) {
  return {
    timing: line.isDrink ? 6 : 1,
    quantity: line.quantity,
    weight: line.weight ?? null,
    notes: line.note || '',
    family: line.family,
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

const helpersFor = (order) => ({
  hasManyFamilies: (order.families || []).length > 1,
  // the composer asks for 'el' and 'en' (the latter only to spare "Bread" its tick boxes): the item's name for both
  getTranslation: (menuItem) => ({ name: (menuItem.translations && menuItem.translations[0] && menuItem.translations[0].name) || '' }),
  calculateOrderEntryPrice: (entry) => (entry.totalCents || 0) / 100,
})

/**
 * @param board ref (or object) of the board payload — `printers`, `user.name`
 * @param order ref (or object) of the CURRENT order payload — the lines are read from it at print time
 */
export function useOrdersPrint(board, order) {
  const failures = ref([])
  let seq = 0

  async function attempt(job) {
    await loadComposer()
    if (job.compose) {
      await queueTicket({ printer: job.printer.name, xml: job.compose(), title: job.title })
      if (job.onQueued) job.onQueued()
      return true
    }
    const { xml } = composeFor(job.printer, job.entries, job.header, job.helpers)
    if (xml === null) return false
    await queueTicket({ printer: job.printer.name, xml, title: job.title })
    return true
  }

  function fail(job) {
    const failure = {
      id: ++seq,
      printerName: job.printer.name,
      title: job.title,
      busy: false,
      async retry() {
        const live = failures.value.find((f) => f.id === failure.id)
        if (!live || live.busy) return false
        live.busy = true
        try {
          await attempt(job)
          failures.value = failures.value.filter((f) => f.id !== failure.id)
          return true
        } catch {
          live.busy = false
          return false
        }
      },
    }
    failures.value = [...failures.value, failure]
  }

  function dismiss(id) {
    failures.value = failures.value.filter((f) => f.id !== id)
  }

  /**
   * Queue, for each active printer, a ticket of the order lines `lineIds` (those with something on them). `label`:
   * '' (round 1), 'EXTRA' (later rounds), 'FIRE' (fired lines), 'REPRINT'. `roundId` names the round whose number
   * and note go on the ticket. Resolves `{queued, failed}`; never rejects.
   */
  async function printRound(roundId, lineIds, label = '') {
    const o = unref(order)
    if (!o) return { queued: 0, failed: 0 }
    const wanted = new Set(lineIds || [])
    const lines = o.rounds.flatMap((r) => r.lines).filter((l) => wanted.has(l.id) && l.quantity > 0)
    return printLines(roundId, lines, label)
  }

  /**
   * Queue a ticket of JUST `quantity` units of line `lineId` (the units a quantity change added to a line that is not
   * held), labelled `label` ('EXTRA'), under the number of the line's own round. Resolves `{queued, failed}`.
   */
  function printLineUnits(lineId, quantity, label = 'EXTRA') {
    const o = unref(order)
    const round = o && o.rounds.find((r) => r.lines.some((l) => l.id === lineId))
    const ln = round && round.lines.find((l) => l.id === lineId)
    const n = Number(quantity)
    if (!ln || !Number.isInteger(n) || n < 1) return Promise.resolve({ queued: 0, failed: 0 })
    const unitTotal = ln.unit ?? 0
    return printLines(round.id, [{ ...ln, quantity: n, total: unitTotal * n }], label)
  }

  async function printLines(roundId, lines, label) {
    const o = unref(order)
    const b = unref(board)
    if (!o || !b || !lines.length) return { queued: 0, failed: 0 }
    const round = o.rounds.find((r) => r.id === roundId) || o.rounds.find((r) => r.lines.some((l) => l.id === lines[0].id))
    const number = round ? round.number : o.nextRound
    const entries = lines.map(entryOf)
    const header = {
      waiterName: (b.user && b.user.name) || '',
      label,
      tableName: o.table.name,
      adults: o.adults,
      minors: o.children,
      notes: (round && round.note) || '',
    }
    const helpers = helpersFor(o)

    let queued = 0
    let failed = 0
    for (const p of b.printers || []) {
      const job = {
        printer: { id: p.id, name: p.name, isReceiptPrinter: Boolean(p.isReceiptPrinter) },
        entries,
        header,
        helpers,
        title: t('orders.print.title', { printer: p.name, table: o.table.name, round: number }),
      }
      try {
        if (await attempt(job)) queued++
      } catch {
        failed++
        fail(job)
      }
    }
    return { queued, failed }
  }

  /** The round again, as it stands: its lines with something on them and not held, labelled REPRINT. */
  function reprintRound(roundId) {
    const o = unref(order)
    const round = o && o.rounds.find((r) => r.id === roundId)
    if (!round) return Promise.resolve({ queued: 0, failed: 0 })
    const ids = round.lines.filter((l) => l.quantity > 0 && !l.held).map((l) => l.id)
    return printRound(roundId, ids, 'REPRINT')
  }

  /**
   * Queue bill tickets (`billTicket.ticketsFor` models), each `copies` times, to the printer `printerId` of the board.
   * Each ticket is drawn by `drawBill` and wrapped by `eposXml`; title «Λογαριασμός · Τραπέζι <t>» (+ « · <family>»).
   * `onFirstQueued` runs ONCE, when the first ticket of this call reaches the queue — also when that happens through a
   * failure's retry. Resolves `{queued, failed}`; never rejects (an unknown printer is `{queued: 0, failed: 0}`).
   */
  async function printBill(models, { printerId, copies = 1, onFirstQueued = null } = {}) {
    const o = unref(order)
    const b = unref(board)
    const p = b && (b.printers || []).find((x) => x.id === printerId)
    if (!o || !p || !models || !models.length) return { queued: 0, failed: 0 }
    const printer = { id: p.id, name: p.name, isReceiptPrinter: Boolean(p.isReceiptPrinter) }
    const n = Math.max(1, Math.min(3, Math.trunc(Number(copies) || 1)))
    const siteName = siteNameOf()
    let fired = false
    const onQueued = () => {
      if (fired) return
      fired = true
      if (onFirstQueued) {
        try {
          const r = onFirstQueued()
          if (r && typeof r.catch === 'function') r.catch(() => {})
        } catch {
          // the bill is queued; a failed stamp is not the waiter's problem here
        }
      }
    }
    let queued = 0
    let failed = 0
    for (const model of models) {
      const title = model.familyLabel
        ? t('orders.bill.jobTitleFamily', { table: o.table.name, label: t('orders.ticket.family', { label: model.familyLabel }) })
        : t('orders.bill.jobTitle', { table: o.table.name })
      for (let c = 0; c < n; c++) {
        const job = {
          printer,
          title,
          onQueued,
          compose() {
            const ctx = ticketContext()
            const height = drawBill(ctx, model, { siteName })
            return eposXml(ctx, height)
          },
        }
        try {
          await attempt(job)
          queued++
        } catch {
          failed++
          fail(job)
        }
      }
    }
    return { queued, failed }
  }

  return { printRound, printLineUnits, reprintRound, printBill, failures, dismiss }
}

const PRINTER_KEY = 'sop.orders.billPrinter'

/** The board's active receipt (bill) printers. */
export const receiptPrinters = (board) => ((board && board.printers) || []).filter((p) => p.isReceiptPrinter)

/** The bill printer this device last used, if it is still a receipt printer; else the first one; else null. */
export function pickBillPrinter(printers) {
  let remembered = null
  try {
    remembered = window.localStorage.getItem(PRINTER_KEY)
  } catch {
    remembered = null
  }
  const found = remembered != null ? printers.find((p) => String(p.id) === remembered) : null
  return found || printers[0] || null
}

/** Remember the bill printer on this device (silently nothing where storage is unavailable). */
export function rememberBillPrinter(id) {
  try {
    window.localStorage.setItem(PRINTER_KEY, String(id))
  } catch {
    // private mode / blocked storage: the first printer is the default next time
  }
}
