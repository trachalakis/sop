<script setup>
import { computed, ref, watch } from 'vue'
import { BoDrawer } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { created, relative, history as deriveHistory } from './queue.js'
import { decodeEposImage, byteSize, drawRaster } from './rasterPreview.js'

/**
 * One job, opened from `?job=` (spec 2026-11-02-print-queue-page 1.6, 1.8). `job` is the DETAIL read (it carries the xml and
 * `lastAttemptedAt`, which the list rows do not), and is null until that read lands.
 *
 * What it decides, and why it decides it from the payload alone:
 *
 *  - **Actions follow `displayStatus`**, not the stored `status`. A job in flight is stored `pending`; keyed to that, the
 *    drawer would offer a live Cancel for a ticket the device may be printing this second. In flight there is a disabled
 *    Cancel, every Move target disabled, and the reason shown once beside the buttons and on each as its title.
 *  - **The server is the authority.** The drawer pre-disables only what the payload PROVES: the job's own printer is not
 *    offered, a parked printer is greyed, a job in flight can be moved nowhere, and a failed job that is not retryable (too
 *    old for the queue to hand out) is offered no destination, since Move refuses it exactly as Retry does. Everything
 *    else is sent. A printer that has not been heard from is MARKED, not disabled: health feeds display only (it never
 *    gates a write), and a printer that has never polled may simply predate the liveness deploy. A refusal is toasted in
 *    the server's own sentence (`useQueue` reads `fields.printer` of a 422, whose top-level message is generic).
 *  - **Print again disables while its request is out.** A second click is a second kitchen ticket.
 */
const props = defineProps({
  open: { type: Boolean, default: false },
  /** The id from `?job=`, shown in the header before the job has loaded. */
  jobId: { type: Number, default: null },
  job: { type: Object, default: null },
  failed: { type: Boolean, default: false },
  printers: { type: Array, default: () => [] },
  serverNow: { type: String, default: null },
  busy: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'retry', 'cancel', 'move', 'print-again'])

const OFFLINE = new Set(['notSeen', 'neverSeen'])

const st = computed(() => (props.job ? props.job.displayStatus : null))
const inFlight = computed(() => st.value === 'printing')
const title = computed(() => `#${props.job ? props.job.id : props.jobId}`)
const kicker = computed(() => (props.job && props.job.title ? props.job.title : ''))

const printerEntry = computed(() => (props.job ? props.printers.find((p) => p.name === props.job.printer) || null : null))
const parked = computed(() => Boolean(printerEntry.value) && printerEntry.value.health === 'inactive')
const healthText = computed(() => {
  const p = printerEntry.value
  if (!p || p.health === 'inactive') return ''
  const state = p.health === 'seen' ? t('printQueue.drawer.health.seen') : t(`printQueue.printer.${p.health}`)
  const seen = p.lastSeenAt ? relative(p.lastSeenAt, props.serverNow) : ''

  return seen ? `${state} · ${t('printQueue.drawer.lastSeen', { when: seen })}` : state
})
const printerOffline = computed(() => Boolean(printerEntry.value) && OFFLINE.has(printerEntry.value.health))

const createdText = computed(() => (props.job ? created(props.job.createdAt, props.serverNow) : ''))
const createdAgo = computed(() => (props.job ? relative(props.job.createdAt, props.serverNow) : ''))
const attemptsText = computed(() => (props.job && props.job.attempts > 0 ? plural('printQueue.drawer.attempts', props.job.attempts) : t('printQueue.drawer.noAttempts')))
const log = computed(() => (props.job ? deriveHistory(props.job, props.serverNow) : []))

// The preview. `xml` is its own computed so a poll that re-reads the same document does not decode and redraw it: a
// computed whose value is unchanged does not notify, and a canvas that repainted every five seconds would flicker.
const xml = computed(() => (props.job && typeof props.job.xml === 'string' ? props.job.xml : null))
const raster = computed(() => decodeEposImage(xml.value))
const stored = computed(() => byteSize(xml.value))
const previewTitle = computed(() => t(['completed', 'cancelled'].includes(st.value) ? 'printQueue.drawer.preview.done' : 'printQueue.drawer.preview.ahead'))

const canvas = ref(null)
watch([canvas, raster], ([el, decoded]) => {
  if (el && decoded) drawRaster(el, decoded)
}, { flush: 'post' })

// Actions.
const canRetry = computed(() => st.value === 'failed' && Boolean(props.job.isRetryable))
const canCancel = computed(() => ['pending', 'printing', 'failed'].includes(st.value))
const canPrintAgain = computed(() => ['completed', 'cancelled'].includes(st.value))

// Send elsewhere: only a job that is still the queue's to move.
const movable = computed(() => ['pending', 'printing', 'failed'].includes(st.value))
const strandedFailure = computed(() => st.value === 'failed' && !props.job.isRetryable)
const others = computed(() => (props.job ? props.printers.filter((p) => p.name !== props.job.printer) : []))

const offlineTarget = (p) => OFFLINE.has(p.health)

function reasonFor(p) {
  if (inFlight.value) return t('printQueue.action.cancelInFlight')

  return p.isActive ? undefined : t('printQueue.drawer.move.inactive')
}
</script>

<template>
  <BoDrawer :open="open" :title="title" :kicker="kicker" @close="emit('close')">
    <p v-if="!job" class="bo-pq-d-note" :data-test="failed ? 'drawer-failed' : 'drawer-loading'">
      {{ failed ? t('printQueue.drawer.loadFailed') : t('printQueue.drawer.loading') }}
    </p>

    <template v-else>
      <dl class="bo-pq-d-grid" data-test="grid">
        <dt>{{ t('printQueue.drawer.field.status') }}</dt>
        <dd><span class="bo-pq-status" :class="`bo-pq-status--${st}`" data-test="d-status"><span class="bo-pq-status__dot" />{{ t(`printQueue.status.${st}`) }}</span></dd>

        <dt>{{ t('printQueue.drawer.field.printer') }}</dt>
        <dd class="bo-pq-d-printer" data-test="d-printer">
          <span class="bo-pq-d-printer__line">
            <span v-if="printerOffline" class="bo-pq-dot bo-pq-dot--red" data-test="d-offline-dot" />
            <strong>{{ job.printer }}</strong>
            <span v-if="parked" class="bo-pq-row__parked" data-test="d-parked">{{ t('printQueue.printer.inactive') }}</span>
          </span>
          <span v-if="healthText" class="bo-pq-d-sub" :class="{ 'is-offline': printerOffline }" data-test="d-health">{{ healthText }}</span>
        </dd>

        <dt>{{ t('printQueue.drawer.field.created') }}</dt>
        <dd data-test="d-created">{{ createdText }}<template v-if="createdAgo"> · {{ createdAgo }}</template></dd>

        <dt>{{ t('printQueue.drawer.field.sentBy') }}</dt>
        <dd data-test="d-by">{{ job.createdBy || '—' }}</dd>

        <dt>{{ t('printQueue.drawer.field.attempts') }}</dt>
        <dd data-test="d-attempts">{{ attemptsText }}</dd>
      </dl>

      <div v-if="job.error" class="bo-pq-d-error" role="alert" data-test="d-error">{{ job.error }}</div>

      <section class="bo-pq-d-section" data-test="preview">
        <h3 class="bo-pq-d-h">{{ previewTitle }}</h3>
        <div v-if="raster" class="bo-pq-d-ticket">
          <canvas ref="canvas" class="bo-pq-d-canvas" role="img" :aria-label="t('printQueue.drawer.preview.label')" data-test="canvas" />
        </div>
        <div v-else class="bo-pq-d-nopreview" data-test="no-preview">
          <strong>{{ t('printQueue.drawer.preview.none') }}</strong>
          <span data-test="stored-size">{{ t('printQueue.drawer.preview.size', { n: stored }) }}</span>
        </div>
      </section>

      <section class="bo-pq-d-section" data-test="history">
        <h3 class="bo-pq-d-h">{{ t('printQueue.drawer.history.title') }}</h3>
        <div v-for="entry in log" :key="entry.key" class="bo-pq-d-log" :class="`is-${entry.tone}`" :data-entry="entry.key">
          <span class="bo-pq-d-log__at bo-mono" data-test="log-at">{{ entry.at }}</span>
          <span class="bo-pq-d-log__text" data-test="log-text">{{ entry.text }}</span>
        </div>
        <p v-if="job.attempts > 1" class="bo-pq-d-sub" data-test="history-note">{{ t('printQueue.drawer.history.note') }}</p>
      </section>

      <section v-if="movable" class="bo-pq-d-section" data-test="move">
        <h3 class="bo-pq-d-h">{{ t('printQueue.drawer.move.title') }}</h3>
        <p v-if="strandedFailure" class="bo-pq-d-sub" data-test="move-stranded">{{ t('printQueue.drawer.move.stranded') }}</p>
        <p v-else-if="others.length === 0" class="bo-pq-d-sub" data-test="move-none">{{ t('printQueue.drawer.move.none') }}</p>
        <div v-else class="bo-pq-d-targets">
          <button
            v-for="p in others"
            :key="p.id"
            type="button"
            class="bo-pq-target"
            :data-printer="p.id"
            data-test="move-target"
            :disabled="busy || inFlight || !p.isActive"
            :title="reasonFor(p)"
            @click="emit('move', job, p)"
          >
            <span v-if="offlineTarget(p)" class="bo-pq-dot bo-pq-dot--red" data-test="move-offline-dot" role="img" :title="t(`printQueue.printer.${p.health}`)" :aria-label="t(`printQueue.printer.${p.health}`)" />{{ p.name }}<span v-if="!p.isActive" class="bo-pq-row__parked">{{ t('printQueue.printer.inactive') }}</span>
          </button>
        </div>
      </section>
    </template>

    <template #footer>
      <template v-if="job">
        <button v-if="canRetry" type="button" class="bo-btn bo-btn--primary" data-test="d-retry" :disabled="busy" @click="emit('retry', job)">{{ t('printQueue.action.retry') }}</button>
        <button
          v-if="canCancel"
          type="button"
          class="bo-btn bo-btn--outline"
          data-test="d-cancel"
          :disabled="busy || inFlight"
          :title="inFlight ? t('printQueue.action.cancelInFlight') : undefined"
          @click="emit('cancel', job)"
        >{{ t('printQueue.action.cancel') }}</button>
        <button v-if="canPrintAgain" type="button" class="bo-btn bo-btn--primary" data-test="d-print-again" :disabled="busy" @click="emit('print-again', job)">{{ t('printQueue.drawer.printAgain') }}</button>
        <span v-if="inFlight" class="bo-drawer__footer-hint" data-test="d-inflight">{{ t('printQueue.action.cancelInFlight') }}</span>
      </template>
      <button type="button" class="bo-btn bo-btn--outline bo-pq-d-close" data-test="d-close" @click="emit('close')">{{ t('common.close') }}</button>
    </template>
  </BoDrawer>
</template>
