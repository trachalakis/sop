<script setup>
import { ref, computed } from 'vue'
import { BoChip, BoIcon, BoConfirmInline } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { stranded } from './printers.js'

/**
 * One printer, as spec 2026-10-30-printers-page-design 1.2 describes it.
 *
 * Three things here are deliberately NOT the design file's, and each is pinned by a test:
 *
 *  1. **Four status states, never two.** `neverSeen` is the true state of every printer on this install, and
 *     rendering it as "Offline" would claim it had once been online.
 *  2. **Print test page is always enabled.** The design disables it on an offline printer, which on this install
 *     would permanently disable the one control that answers "is this thing working?" on every card.
 *  3. **The unhealthy note is the device's own words**, or what little is true without them. The design's "Not
 *     reachable at 192.168.1.23. Tickets for Grill go to Kitchen until it's back." is a claim we do not have (the
 *     server never probes the address) about a fallback printer that does not exist.
 */
const props = defineProps({
  printer: { type: Object, required: true },
  /** `PRINTER_ENDPOINT_KEY` is set on the server: see `keyNote` below for why this card needs to know. */
  endpointKeyed: { type: Boolean, default: false },
  busy: { type: Boolean, default: false },
  /** Each resolves `{ok, ...}` and never throws; the notice line below is what the owner reads. */
  onTest: { type: Function, required: true },
  onRetry: { type: Function, required: true },
  onDiscard: { type: Function, required: true },
})
const emit = defineEmits(['edit'])

/** How many routed categories fit on a card before the rest are counted instead of listed. */
const ROUTES_SHOWN = 4

const notice = ref(null)
/**
 * Discard deletes print jobs, and `DiscardJobs`'s own docblock says a job's content exists nowhere else. Every other
 * destructive action on this page asks first — Remove printer, apply-all, the matrix sweep — and on this install
 * `retryable` is 0 on every printer, so Discard is the ONLY queue button a card draws: there is no Try again beside
 * it to mis-click away from.
 */
const discarding = ref(false)

const queued = computed(() => props.printer.queued || { pending: 0, failed: 0, retryable: 0 })
const retryable = computed(() => queued.value.retryable || 0)
const strandedCount = computed(() => stranded(queued.value))

const healthLabel = computed(() => t(`printers.health.${props.printer.health}`))
const roleLabel = computed(() => t(`printers.role.${props.printer.role}`))
/**
 * The sentence that stops the role being a control that lies. `receipt-canvas.js` branches only on
 * `isReceiptPrinter`, so kitchen and bar are indistinguishable in anything that prints; `bill` is the one role a
 * boolean genuinely backs, so it gets the other sentence rather than this one.
 */
const roleNote = computed(() => t(props.printer.role === 'bill' ? 'printers.role.billNote' : 'printers.role.note'))

const connection = computed(() => props.printer.printerAddress || t('printers.noAddress'))
const lastSeen = computed(() => props.printer.lastSeenAt || t('printers.noContact'))

const prints = computed(() => {
  const names = props.printer.routeNames || []
  if (names.length === 0) return t('printers.routes.none')
  if (names.length <= ROUTES_SHOWN) return names.join(', ')

  return `${names.slice(0, ROUTES_SHOWN).join(', ')} ${t('printers.routes.more', { n: names.length - ROUTES_SHOWN })}`
})

/**
 * What is wrong, in the device's own words where it gave any — `last_error` is what the printer or the status
 * receiver put there — and otherwise the one thing that is true without them. A healthy printer that reported a
 * warning (low paper, say) keeps its words too: they are a fact about the device either way.
 */
const note = computed(() => {
  const error = props.printer.lastError
  if (typeof error === 'string' && error.trim() !== '') return error
  if (props.printer.health === 'neverSeen') return t('printers.note.neverSeen')
  if (props.printer.health === 'notSeen') return t('printers.note.notSeen', { when: lastSeen.value })
  if (props.printer.health === 'inactive') return t('printers.note.inactive')

  return null
})

/**
 * Only when the server is keyed AND this printer has never polled.
 *
 * A key set on the server but missing from one device's two configured URLs makes that printer read `neverSeen` for
 * ever and every test page for it sit queued — which no other figure on this page can tell apart from a real outage.
 * A printer that HAS polled is reaching us with the key it has, so the key cannot explain its silence and saying so
 * would send the owner to the wrong place.
 */
const keyNote = computed(() => (props.endpointKeyed && props.printer.health === 'neverSeen' ? t('printers.note.key') : null))

const tone = computed(() => ({ seen: 'success', notSeen: 'red', neverSeen: 'amber', inactive: 'muted' })[props.printer.health] || 'muted')

async function run(fn, say) {
  notice.value = null
  const result = await fn(props.printer)
  notice.value = result.ok ? { tone: 'good', text: say(result) } : { tone: 'bad', text: result.message }
}

const test = () => run(props.onTest, () => t('printers.test.queued', { name: props.printer.name }))
// The response's own number, never `queued.retryable`: that is 0 the instant a retry succeeds, because the jobs it
// moved are PENDING now — and reading it back would report "nothing was retryable" about a retry that just worked.
const retry = () => run(props.onRetry, (r) => (r.requeued > 0 ? plural('printers.queue.requeued', r.requeued) : t('printers.queue.requeuedNone')))
const discard = () => {
  discarding.value = false

  return run(props.onDiscard, (r) => (r.discarded > 0 ? plural('printers.queue.discarded', r.discarded) : t('printers.queue.discardedNone')))
}
</script>

<template>
  <section class="bo-card bo-card--pad bo-printer" :class="{ 'is-inactive': !printer.isActive }" :aria-label="printer.name">
    <div class="bo-printer__head">
      <span class="bo-printer__icon" :class="`is-${printer.role}`" aria-hidden="true"><BoIcon name="printer" :size="20" /></span>
      <div class="bo-printer__titles">
        <span class="bo-printer__name" data-test="name">{{ printer.name }}</span>
        <span class="bo-printer__role" data-test="role">{{ roleLabel }}</span>
      </div>
      <BoChip :tone="tone" data-test="health">{{ healthLabel }}</BoChip>
    </div>

    <p class="bo-printer__role-note" data-test="role-note">{{ roleNote }}</p>

    <dl class="bo-printer__grid">
      <dt>{{ t('printers.grid.connection') }}</dt>
      <dd class="bo-mono" data-test="connection">{{ connection }}</dd>
      <dt>{{ t('printers.grid.lastSeen') }}</dt>
      <dd data-test="last-seen">{{ lastSeen }}</dd>
      <dt>{{ t('printers.grid.prints') }}</dt>
      <dd data-test="prints">{{ prints }}</dd>
    </dl>

    <p v-if="note" class="bo-printer__note" data-test="note">{{ note }}</p>
    <p v-if="keyNote" class="bo-printer__note bo-printer__note--key" data-test="note-key">{{ keyNote }}</p>

    <div v-if="queued.pending || queued.failed" class="bo-printer__queue">
      <span v-if="queued.pending" data-test="queue-pending">{{ plural('printers.queue.pending', queued.pending) }}</span>
      <span v-if="retryable" data-test="queue-retryable">{{ plural('printers.queue.retryable', retryable) }}</span>
      <span v-if="strandedCount" data-test="queue-stranded">{{ plural('printers.queue.stranded', strandedCount) }}</span>
      <a class="bo-link-muted" href="/admin/print-jobs">{{ t('printers.queue.link') }}</a>
    </div>

    <p v-if="notice" class="bo-printer__notice" :class="`is-${notice.tone}`" data-test="notice" role="status">{{ notice.text }}</p>

    <!-- Named, with the count, because the number is the whole cost: these rows are deleted and nothing else holds
         their content. -->
    <BoConfirmInline
      v-if="discarding"
      data-test="confirm-discard"
      :title="plural('printers.queue.confirmDiscard.title', strandedCount)"
      :hint="t('printers.queue.confirmDiscard.hint')"
      :confirm-label="t('printers.queue.confirmDiscard.yes')"
      :keep-label="t('common.keep')"
      :busy="busy"
      @confirm="discard"
      @keep="discarding = false"
    />

    <div class="bo-row bo-printer__actions">
      <!-- Never disabled by health: queueing a test page for a printer we have never heard from is exactly the
           diagnostic worth having, and all four printers on this install are `neverSeen`. -->
      <button type="button" class="bo-btn bo-btn--outline" data-test="test" :disabled="busy" @click="test">{{ t('printers.test.button') }}</button>
      <button type="button" class="bo-btn bo-btn--outline" data-test="edit" @click="emit('edit', printer.id)">{{ t('common.edit') }}</button>
      <button v-if="retryable" type="button" class="bo-btn bo-btn--primary" data-test="retry" :disabled="busy" @click="retry">{{ t('printers.queue.retry') }}</button>
      <button v-if="strandedCount" type="button" class="bo-btn bo-btn--danger-outline" data-test="discard" :disabled="busy" @click="discarding = true">{{ t('printers.queue.discard') }}</button>
    </div>
  </section>
</template>
