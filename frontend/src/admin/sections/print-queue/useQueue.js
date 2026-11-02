import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import { t, plural } from '../../lib/i18n.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { refusalMessage } from '../../lib/errors.js'
import {
  CHIPS,
  DEFAULT_CHIP,
  POLL_MS,
  cancelJob,
  clearPrinted,
  clock,
  getJob,
  listJobs,
  moveJob,
  printJobAgain,
  retryAllFailed,
  retryJob,
} from './queue.js'

/**
 * The print queue's live loop (spec 2026-11-02-print-queue-page 1.4).
 *
 *  - It **fetches** every `POLL_MS`. **Pause freezes what is APPLIED, never what is fetched**: while paused the page
 *    keeps asking, holds the newest answer aside, and counts what is in it that the frozen list does not show
 *    (`arrivals`). Freezing the fetch instead would make the banner's "N νέες εργασίες" a number nobody knows.
 *  - `refreshOnce()` applies one fresh answer and stays paused; `resume()` applies and resumes.
 *  - A **write** answers the refreshed payload for the chip, and that is applied at once, paused or not: it is the
 *    owner's own click, and the newest truth the page has. It also cancels any poll still in flight, which would
 *    otherwise land after it and put the old figures back.
 *  - A **chip switch** fetches at once and applies that one answer, paused or not, because a click that leaves the list
 *    unchanged is a broken click. The pause itself (and the time it started) is untouched.
 *
 * `props` is the `GET /admin/api/print-jobs` payload for the DEFAULT chip, which `Admin\PrintQueue` embeds. Counts,
 * printers and `serverNow` are valid whatever the chip; the rows are only the default chip's, so another chip in the
 * URL opens with no rows and a fetch already on its way.
 *
 * Every write resolves `{ok: true, ...}` or `{ok: false, status, message}` and never throws. A refusal toasts the
 * server's own sentence, and the page then re-reads, because a 409 means the view was stale.
 */
export function useQueue(props) {
  const { chip: chipParam, job: jobParam } = useUrlState(['chip', 'job'])
  const { show } = useToast()

  const chip = computed(() => (CHIPS.includes(chipParam.value) ? chipParam.value : DEFAULT_CHIP))

  /** What the page shows. `chip` says which chip its rows belong to, so rows never sit under the wrong tab. */
  const applied = ref({
    chip: DEFAULT_CHIP,
    jobs: [...(props.jobs || [])],
    counts: { ...(props.counts || {}) },
    printers: [...(props.printers || [])],
    serverNow: props.serverNow || null,
  })
  /** The newest answer received while paused and not yet applied. */
  const fetched = ref(null)
  const paused = ref(false)
  /** When the pause began, as the SERVER's wall clock `HH:MM`: the banner must not read the browser's. */
  const pausedAt = ref('')
  const failing = ref(false)

  /** How many writes are out, counted rather than flagged: two rows can be working at once. */
  const writes = ref(0)
  const busy = computed(() => writes.value > 0)
  /** The snapshot the clear-printed dialog is showing: `{count, before}` from ONE payload, or null when closed. */
  const clearing = ref(null)

  /** The newest request. An answer whose token is not this one is an answer to a question already superseded. */
  let token = 0
  let timer = null

  const jobs = computed(() => (applied.value.chip === chip.value ? applied.value.jobs : []))
  const counts = computed(() => applied.value.counts)
  const printers = computed(() => applied.value.printers)
  const serverNow = computed(() => applied.value.serverNow)
  /**
   * What the DRAWER reads for printers and `serverNow`: the newest answer received, not the newest applied. Pause freezes
   * the LIST, but the open job is re-read live, and a live job beside frozen printer health and a frozen clock says
   * «Εκτυπώθηκε» above «δεν απαντά». Both are valid whatever the chip, so no chip check is needed.
   */
  const freshPrinters = computed(() => (fetched.value ? fetched.value.printers || [] : applied.value.printers))
  const freshNow = computed(() => (fetched.value ? fetched.value.serverNow || null : applied.value.serverNow))

  /**
   * Ids in the newest held-back answer that the frozen list does not show. Counted from the FETCHED answer against the
   * APPLIED rows: both ends have to be there for "fetched but not applied" to mean anything.
   */
  const arrivals = computed(() => {
    if (!paused.value || !fetched.value || fetched.value.chip !== applied.value.chip) return 0
    const shown = new Set(applied.value.jobs.map((j) => j.id))

    return fetched.value.jobs.filter((j) => !shown.has(j.id)).length
  })

  function apply(answer, forChip) {
    applied.value = {
      chip: forChip,
      jobs: [...(answer.jobs || [])],
      counts: { ...(answer.counts || {}) },
      printers: [...(answer.printers || [])],
      serverNow: answer.serverNow || null,
    }
    fetched.value = null
  }

  /**
   * One read. Applied unless paused (`force` applies regardless); held aside otherwise.
   * Resolves true when an answer was received and is still the newest.
   */
  async function tick(force = false) {
    const mine = ++token
    const forChip = chip.value
    let answer
    try {
      answer = await listJobs(forChip)
    } catch (e) {
      if (mine === token) failing.value = true

      return false
    }
    if (mine !== token || !answer) return false
    failing.value = false

    if (force || !paused.value) apply(answer, forChip)
    else fetched.value = { ...answer, chip: forChip }

    return true
  }

  function start() {
    stop()
    timer = setInterval(() => {
      tick()
      loadDetail()
    }, POLL_MS)
  }

  function stop() {
    if (timer !== null) clearInterval(timer)
    timer = null
  }

  function pause() {
    if (paused.value) return
    paused.value = true
    pausedAt.value = clock(applied.value.serverNow)
  }

  async function resume() {
    if (!paused.value) return
    paused.value = false
    // What the poll already holds is shown at once; the read after it is only to make sure it is still true.
    if (fetched.value) apply(fetched.value, fetched.value.chip)
    await tick()
  }

  const togglePause = () => (paused.value ? resume() : pause())

  const refreshOnce = () => tick(true)

  function setChip(next) {
    chipParam.value = next === DEFAULT_CHIP ? null : next
  }

  // A chip switch refetches immediately; the token bump inside `tick()` drops any answer still in flight for the old one.
  watch(chip, () => {
    tick(true)
  })

  const select = (id) => { jobParam.value = id === null ? null : String(id) }
  const selectedId = computed(() => (jobParam.value && /^\d+$/.test(jobParam.value) ? Number(jobParam.value) : null))

  /**
   * The open job, read on its own (`GET /admin/api/print-jobs/{id}`): the list rows carry no xml, and the detail answers
   * for ANY id, so a pasted `?job=` link opens a job no chip lists. It is re-read on every poll tick and after every
   * write, because the troubleshooting moment is watching *Τυπώνεται* become *Εκτυπώθηκε* in place. Pause freezes the
   * LIST; it does not freeze the one job the owner is looking at.
   *
   * A 404 means the job is gone (pruned, or a stale link): toast the server's sentence and drop `?job=`. Any other
   * failure keeps what is on screen, and only a drawer with nothing to show says it could not load.
   */
  const detail = ref(null)
  const detailFailed = ref(false)
  let detailToken = 0

  async function loadDetail() {
    const id = selectedId.value
    if (id === null) return
    const mine = ++detailToken
    try {
      const row = await getJob(id)
      if (mine !== detailToken) return
      detail.value = row
      detailFailed.value = false
    } catch (e) {
      if (mine !== detailToken) return
      if (e && e.status === 404) {
        show(refusalMessage(e))
        select(null)

        return
      }
      if (e && e.status === 401) return
      if (!detail.value) detailFailed.value = true
    }
  }

  // A different job (or none) invalidates whatever is in flight and empties the drawer before the new one arrives.
  watch(selectedId, (id) => {
    detailToken++
    detail.value = null
    detailFailed.value = false
    if (id !== null) loadDetail()
  }, { immediate: true })

  if (chip.value !== DEFAULT_CHIP) {
    // Opened on `?chip=failed`: the embedded rows are the default chip's, so ask now rather than in five seconds.
    tick(true)
  }
  onMounted(start)
  onBeforeUnmount(stop)

  /**
   * Run one write. `fn` receives the chip the page was on when the button was pressed, and the request carries it, so
   * the answer's rows are THAT chip's. If the owner has switched chips since, those rows must not be shown under the new
   * label (Pending's rows under Failed, for up to a poll, or until Refresh while paused): the answer is not applied, and
   * the current chip is read afresh instead. Counts and printers come back with that read.
   */
  async function write(fn, done) {
    writes.value++
    const asked = chip.value
    try {
      const answer = await fn(asked)
      // The answer is the newest truth there is for the chip it was asked about: apply it, and let nothing older
      // overwrite it. For another chip it is only a reason to read again.
      token++
      if (chip.value === asked) apply(answer, asked)
      else tick(true)
      failing.value = false
      const message = done(answer)
      if (message) show(message)
      loadDetail()

      return { ok: true, answer }
    } catch (e) {
      // A 422 puts its real sentence in `fields.printer` and a generic one in the message (`QueueRefusal::invalid()`).
      const field = e && e.fields && typeof e.fields.printer === 'string' ? e.fields.printer : ''
      const message = field || refusalMessage(e)
      if (!(e && e.status === 401)) show(message)
      // A refusal means the screen disagreed with the server about this job (a 409 on its state, a 422 on its target).
      if (e && (e.status === 409 || e.status === 422)) {
        tick()
        loadDetail()
      }

      return { ok: false, status: (e && e.status) || 0, message }
    } finally {
      writes.value--
    }
  }

  const retry = (job) => write((c) => retryJob(job.id, c), () => t('printQueue.toast.retried', { id: job.id }))
  const cancel = (job) => write((c) => cancelJob(job.id, c), () => t('printQueue.toast.cancelled', { id: job.id }))

  const move = (job, target) => write((c) => moveJob(job.id, target.id, c), () => t('printQueue.toast.moved', { id: job.id, printer: target.name }))
  // Stays on the job it was pressed on (history is not rewritten); the toast names the NEW row's id.
  const printAgain = (job) =>
    write((c) => printJobAgain(job.id, c), (a) => t('printQueue.toast.printedAgain', { from: a.fromJobId ?? job.id, id: a.job ? a.job.id : '' }))

  const retryAll = () =>
    write(
      (c) => retryAllFailed(c),
      (a) => {
        const retried = a.retried || 0
        const skipped = a.skippedStranded || 0
        const first = retried > 0 ? plural('printQueue.toast.retriedAll', retried) : t('printQueue.toast.retriedNone')

        return skipped > 0 ? `${first} · ${plural('printQueue.toast.skipped', skipped)}` : first
      }
    )

  /**
   * Open the confirmation, FREEZING what it shows: the number the owner reads and the `before` the request carries are
   * both taken from the payload on screen at this moment. The server deletes only completed rows older than `before`,
   * so a row that completes while the dialog is open is not deleted unconfirmed — which only holds if the two came from
   * the same payload, and not from whichever tick happens to be newest when the button is pressed.
   */
  function askClear() {
    if (!applied.value.serverNow) return
    clearing.value = { count: applied.value.counts.completedInTable || 0, before: applied.value.serverNow }
  }
  const cancelClear = () => { clearing.value = null }

  async function confirmClear() {
    const snapshot = clearing.value
    if (!snapshot) return { ok: false, status: 0, message: '' }
    clearing.value = null

    return write(
      (c) => clearPrinted(snapshot.before, c),
      (a) => (a.deleted > 0 ? plural('printQueue.toast.cleared', a.deleted) : t('printQueue.toast.clearedNone'))
    )
  }

  return {
    chip,
    setChip,
    jobs,
    counts,
    printers,
    serverNow,
    freshPrinters,
    freshNow,
    paused,
    pausedAt,
    arrivals,
    failing,
    busy,
    clearing,
    selectedId,
    select,
    detail,
    detailFailed,
    loadDetail,
    tick,
    start,
    stop,
    pause,
    resume,
    togglePause,
    refreshOnce,
    retry,
    cancel,
    move,
    printAgain,
    retryAll,
    askClear,
    cancelClear,
    confirmClear,
  }
}
