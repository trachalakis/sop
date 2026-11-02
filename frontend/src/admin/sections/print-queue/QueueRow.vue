<script setup>
import { computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { created, relative } from './queue.js'

/**
 * One job (spec 2026-11-02-print-queue-page 1.5). Everything it shows comes from the job, the printer entry that
 * names it and `serverNow` — never from the browser's clock.
 *
 * Three things are deliberate:
 *
 *  - **A job may have no title** (the 38 that predate the column, and any stale client's), so the second line falls
 *    back to the printer and the id rather than going blank.
 *  - **The dot is the worst two health states only** (`notSeen`, `neverSeen`). A parked printer is text, not an alarm,
 *    and a printer that has been deleted has no entry at all and shows its name alone.
 *  - **Cancel is disabled WITH its reason while the job is in flight**, not hidden: the device may be mid-print, and
 *    the reason is what tells the owner to wait a minute rather than look for a missing button.
 */
const props = defineProps({
  job: { type: Object, required: true },
  /** The `printers` entry whose name is the job's `printer`, or null when that printer no longer exists. */
  printer: { type: Object, default: null },
  serverNow: { type: String, default: null },
  busy: { type: Boolean, default: false },
})
const emit = defineEmits(['open', 'retry', 'cancel'])

const OFFLINE = new Set(['notSeen', 'neverSeen'])

const subtitle = computed(() => props.job.title || t('printQueue.row.untitled', { printer: props.job.printer, id: props.job.id }))
const offline = computed(() => Boolean(props.printer) && OFFLINE.has(props.printer.health))
const parked = computed(() => Boolean(props.printer) && props.printer.health === 'inactive')
const offlineTitle = computed(() => t(`printQueue.printer.${props.printer.health}`))

const status = computed(() => props.job.displayStatus)
const statusLabel = computed(() => t(`printQueue.status.${status.value}`))
const isFailed = computed(() => status.value === 'failed')

const when = computed(() => created(props.job.createdAt, props.serverNow))
const ago = computed(() => relative(props.job.createdAt, props.serverNow))
const failedAgo = computed(() => (props.job.failedAt ? relative(props.job.failedAt, props.serverNow) : ''))

const canRetry = computed(() => isFailed.value && Boolean(props.job.isRetryable))
const canCancel = computed(() => ['pending', 'printing', 'failed'].includes(status.value))
</script>

<template>
  <div class="bo-pq-row" :class="{ 'is-failed': isFailed }" data-test="row" :data-job="job.id">
    <button type="button" class="bo-pq-row__job" data-test="open" @click="emit('open', job.id)">
      <span class="bo-pq-row__id bo-mono" data-test="id">#{{ job.id }}</span>
      <span class="bo-pq-row__what" data-test="what">{{ subtitle }}</span>
      <span v-if="isFailed && job.error" class="bo-pq-row__error" data-test="error">{{ job.error }}</span>
    </button>

    <span class="bo-pq-row__printer" :class="{ 'is-offline': offline }" data-test="printer">
      <span v-if="offline" class="bo-pq-dot bo-pq-dot--red" data-test="offline-dot" :title="offlineTitle" role="img" :aria-label="offlineTitle" />
      {{ job.printer }}
      <span v-if="parked" class="bo-pq-row__parked" data-test="parked">{{ t('printQueue.printer.inactive') }}</span>
    </span>

    <span class="bo-pq-row__status">
      <span class="bo-pq-status" :class="`bo-pq-status--${status}`" data-test="status"><span class="bo-pq-status__dot" />{{ statusLabel }}</span>
      <span v-if="isFailed && failedAgo" class="bo-pq-row__failed-at" data-test="failed-at">{{ t('printQueue.row.failedAgo', { when: failedAgo }) }}</span>
    </span>

    <span class="bo-pq-row__created">
      <span data-test="created">{{ when }}</span>
      <span v-if="ago" class="bo-pq-row__ago" data-test="ago">{{ ago }}</span>
    </span>

    <span class="bo-pq-row__actions">
      <button v-if="canRetry" type="button" class="bo-btn bo-btn--sm bo-btn--primary" data-test="retry" :disabled="busy" @click="emit('retry', job)">{{ t('printQueue.action.retry') }}</button>
      <button
        v-if="canCancel"
        type="button"
        class="bo-btn bo-btn--sm bo-btn--outline"
        data-test="cancel"
        :disabled="busy || job.isInFlight"
        :title="job.isInFlight ? t('printQueue.action.cancelInFlight') : undefined"
        @click="emit('cancel', job)"
      >{{ t('printQueue.action.cancel') }}</button>
    </span>
  </div>
</template>
