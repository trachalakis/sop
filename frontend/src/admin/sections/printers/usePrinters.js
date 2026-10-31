import { ref, computed } from 'vue'
import { t, plural } from '../../lib/i18n.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { errorMessage } from '../../lib/errors.js'
import {
  createPrinter,
  discardJobs,
  listPrinters,
  removePrinter,
  retryJobs,
  savePrinter,
  sendTestPage,
} from './printers.js'

/** The four states `PrinterHealth::of()` answers, in the order the header lists them. */
export const HEALTH_STATES = Object.freeze(['seen', 'notSeen', 'neverSeen', 'inactive'])

/** `?printer=new` opens the drawer on a printer that does not exist yet; every other value is an id. */
const NEW = 'new'

/**
 * Refusals a control renders beside itself, and so must not also toast — a message shown twice is a message the owner
 * stops reading:
 *
 *  - **422** is the drawer's field errors (`PrinterInput`'s messages, keyed by field).
 *  - **409** is a taken name, or a delete refused over a queue that still has work in it: both belong next to the
 *    control that asked.
 *  - **401** stays, because `lib/api.js` has already sent the browser to /login by the time it throws.
 *
 * A **404** is not one: the row is gone, which no field can correct. A **403** is not one either, and its likeliest
 * cause is `add_api_permissions_for_printers.php` not having been run for a non-webmaster role — a deploy mistake,
 * which has to be visible on the first click rather than hidden beside a control.
 */
const EXPECTED = new Set([401, 409, 422])

/**
 * State and every API call for the Printers page. `props` is the `GET /admin/api/printers` payload itself
 * (`{printers, endpointKeyed}`), which `Admin\Printers` embeds, so the first paint and the first read cannot disagree.
 *
 * Two rules decide where every value comes from:
 *
 *  - **Every write answers the WHOLE payload, and both keys are replaced from it.** A rename moves a queue, a delete
 *    clears routing rows, a test page adds a pending job and a retry moves failures into pending — so each one changes
 *    figures on cards other than the one that was pressed. Patching the pressed row alone is exactly how this screen
 *    would start disagreeing with the server.
 *  - **`reload()` is the only read**, and it carries a request token so a slow answer cannot land over a newer one.
 *
 * Every write resolves `{ok: true, ...}` or `{ok: false, status, message, fields}` and never throws, so a caller can
 * render a refusal without a try/catch. A refusal a control can render does not toast; anything else does.
 */
export function usePrinters(props) {
  const printers = ref([...(props.printers || [])])
  const endpointKeyed = ref(Boolean(props.endpointKeyed))
  const { printer: selectedParam } = useUrlState(['printer'])
  const { show } = useToast()

  /** How many writes are out, counted rather than flagged: two cards can be working at once. */
  const writes = ref(0)
  const busy = computed(() => writes.value > 0)
  const reads = ref(0)
  const loading = computed(() => reads.value > 0)
  /** The newest read. An answer whose token is not this one is an answer to a question already superseded. */
  let token = 0

  const counts = computed(() => {
    const out = { total: printers.value.length }
    for (const state of HEALTH_STATES) out[state] = 0
    for (const printer of printers.value) {
      if (printer.health in out) out[printer.health]++
    }

    return out
  })

  /** "4 εκτυπωτές · 1 σε σύνδεση · …": the four states, and only the ones that have printers in them. */
  const summary = computed(() => {
    const c = counts.value
    const parts = [plural('printers.summary.printers', c.total)]
    for (const state of HEALTH_STATES) {
      if (!c[state]) continue
      const key = `printers.summary.${state}`
      parts.push(state === 'inactive' ? plural(key, c[state]) : t(key, { n: c[state] }))
    }

    return parts.join(' · ')
  })

  const adding = computed(() => selectedParam.value === NEW)
  const selected = computed(() => (adding.value ? null : printers.value.find((p) => String(p.id) === selectedParam.value) || null))

  const select = (id) => { selectedParam.value = id === null ? null : String(id) }
  const startAdd = () => { selectedParam.value = NEW }
  const close = () => { selectedParam.value = null }

  /** The whole truth from any answer: never a patch of the row that was pressed. */
  function absorb(answer) {
    if (!answer || !Array.isArray(answer.printers)) return
    printers.value = answer.printers.map((p) => ({ ...p }))
    endpointKeyed.value = Boolean(answer.endpointKeyed)
  }

  /**
   * A refusal, reported where it belongs: beside the control for the expected ones, in a toast for the rest.
   *
   * The SERVER'S OWN SENTENCE where it sent one, and `errorMessage()` only as the fallback. That order matters for
   * the 409 that refuses a delete: its body carries the queue counts in `fields` ("pending": "3"), and
   * `errorMessage()` prefers a field over the message — so the drawer would have shown the owner the word "3" where
   * the sentence naming both counts and the queue belongs.
   */
  function refused(e) {
    const own = e && typeof e.message === 'string' ? e.message : ''
    const message = own !== '' ? own : errorMessage(e)
    if (!EXPECTED.has(e && e.status)) show(message)

    return { ok: false, status: (e && e.status) || 0, message, fields: (e && e.fields) || {} }
  }

  async function write(fn) {
    writes.value++
    try {
      return await fn()
    } finally {
      writes.value--
    }
  }

  async function reload() {
    const mine = ++token
    reads.value++
    try {
      const answer = await listPrinters()
      // Only if nothing newer has been asked since: a slow list landing over a newer one would put the figures back.
      if (mine === token) absorb(answer)
    } catch (e) {
      show(errorMessage(e))
    } finally {
      reads.value--
    }
  }

  async function create(body) {
    try {
      const answer = await write(() => createPrinter(body))
      absorb(answer)
      const added = printers.value.find((p) => p.id === answer.printerId)
      if (added) select(added.id)
      show(t('printers.toast.added', { name: (added && added.name) || body.name }))

      return { ok: true, printerId: answer.printerId }
    } catch (e) {
      return refused(e)
    }
  }

  /**
   * Save, and say what the rename cost.
   *
   * `movedJobs` is the number of rows `print_jobs` moved onto the new name, which the owner would otherwise find out
   * about from the kitchen: `print_jobs.printer` holds the NAME with no foreign key, so the queue and the printer are
   * only joined by a string.
   */
  async function save(id, body) {
    try {
      const answer = await write(() => savePrinter(id, body))
      absorb(answer)
      const saved = printers.value.find((p) => p.id === id)
      const name = (saved && saved.name) || body.name || ''
      const moved = answer.movedJobs || 0
      show(moved > 0 ? plural('printers.toast.moved', moved, { name }) : t('printers.toast.saved', { name }))

      return { ok: true, movedJobs: moved }
    } catch (e) {
      return refused(e)
    }
  }

  /**
   * Remove, and report the response's `orphanedCategories` — how many categories are left with no printer at all.
   *
   * That number exists nowhere else: the drawer's confirmation says how many categories print here, because how many
   * of them this is the only printer of is a question only the DELETE can answer, and over-claiming it in a
   * destructive dialog is the one place a rounded-up number does harm. `clearedRoutes` is a count of
   * `menu_items_printers` ROWS — 859 of them live — and is deliberately not shown as a number of categories.
   */
  async function remove(id) {
    const victim = printers.value.find((p) => p.id === id)
    try {
      const answer = await write(() => removePrinter(id))
      absorb(answer)
      if (selectedParam.value === String(id)) close()
      const name = victim ? victim.name : ''
      const orphaned = answer.orphanedCategories || 0
      show(orphaned > 0 ? plural('printers.toast.removedOrphans', orphaned, { name }) : t('printers.toast.removed', { name }))

      return { ok: true, orphanedCategories: orphaned }
    } catch (e) {
      return refused(e)
    }
  }

  /**
   * Queue one test page, composed in the browser by the production composer.
   *
   * It resolves `{ok: true, jobId}` and the card says **queued**, which is all anything here knows: a printer that
   * never polls leaves this job pending for ever, and that is the answer the page exists to give.
   */
  async function test(printer) {
    try {
      const answer = await write(() => sendTestPage(printer))
      absorb(answer)

      return { ok: true, jobId: answer.jobId }
    } catch (e) {
      // A composer that did not load is not an ApiError and has no status, so it would otherwise toast a stack
      // message. The card says what failed, in the owner's language, beside the button that failed.
      if (!(e && e.status)) return { ok: false, status: 0, message: t('printers.test.failed'), fields: {} }

      return refused(e)
    }
  }

  async function retry(printer) {
    try {
      const answer = await write(() => retryJobs(printer.id))
      absorb(answer)

      return { ok: true, requeued: answer.requeued || 0 }
    } catch (e) {
      return refused(e)
    }
  }

  async function discard(printer) {
    try {
      const answer = await write(() => discardJobs(printer.id))
      absorb(answer)

      return { ok: true, discarded: answer.discarded || 0 }
    } catch (e) {
      return refused(e)
    }
  }

  return {
    printers,
    endpointKeyed,
    counts,
    summary,
    selected,
    adding,
    busy,
    loading,
    select,
    startAdd,
    close,
    reload,
    create,
    save,
    remove,
    test,
    retry,
    discard,
  }
}
