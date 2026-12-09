import { ref } from 'vue'
import { loadComposer, composeFor, queueTicket } from '../../lib/ticketPrint.js'
import { ticketEntry, ticketHelpers } from '../../lib/kitchenTicket.js'
import { t } from '../../lib/i18n.js'

// The ΑΥΤΟΠΑΡΑΔΟΣΗ ticket of a staff order — what the retired users_app/create_order.twig `printOrder()` queued: for
// each active printer, `drawReceiptOnCanvas(ctx, printer, entries, {label:'ΑΥΤΟΠΑΡΑΔΟΣΗ', employeeName, notes},
// {hasManyFamilies:false, getTranslation, calculateOrderEntryPrice, total})`, a job only when the composer found lines
// for that printer, titled «Αυτοπαράδοση · <name>». The figures are the ANSWER's order. Nothing here throws and nothing
// claims paper came out: a printer whose ticket could not be queued is listed in `failures` with a retry.

export const LABEL = 'ΑΥΤΟΠΑΡΑΔΟΣΗ'

/** The composer's arguments for `order` (the POST answer's `order`) as `employeeName`'s ticket. */
export function ticketOf(order, employeeName) {
  return {
    entries: (order.lines || []).filter((l) => l.quantity > 0).map((l) => ticketEntry(l, 1)),
    header: { label: LABEL, employeeName, notes: order.note || '' },
    helpers: ticketHelpers(false, { total: (order.total || 0) / 100 }),
  }
}

export function useStaffPrint() {
  const failures = ref([])
  let seq = 0

  async function attempt(job) {
    await loadComposer()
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

  /** Queue `order`'s ticket to each of `printers`. Resolves `{queued, failed}`; never rejects. */
  async function printOrder(order, printers, employeeName) {
    if (!order) return { queued: 0, failed: 0 }
    const { entries, header, helpers } = ticketOf(order, employeeName)
    if (!entries.length) return { queued: 0, failed: 0 }
    const title = t('staffOrders.sent.jobTitle', { name: employeeName })
    let queued = 0
    let failed = 0
    for (const p of printers || []) {
      const job = { printer: { id: p.id, name: p.name, isReceiptPrinter: Boolean(p.isReceiptPrinter) }, entries, header, helpers, title }
      try {
        if (await attempt(job)) queued++
      } catch {
        failed++
        fail(job)
      }
    }
    return { queued, failed }
  }

  return { failures, dismiss, printOrder }
}
