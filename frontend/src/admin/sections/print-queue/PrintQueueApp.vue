<script setup>
import { computed } from 'vue'
import { BoHeader, BoToast, BoModal, BoIcon } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { CHIPS } from './queue.js'
import { useQueue } from './useQueue.js'
import QueueRow from './QueueRow.vue'
import JobDrawer from './JobDrawer.vue'

/**
 * The print queue page's list half (spec 2026-11-02-print-queue-page 1.1, 1.4, 1.5). The props ARE the
 * `GET /admin/api/print-jobs` payload for the default chip, which `Admin\PrintQueue` embeds.
 *
 * A row's open click sets `?job=`, and the drawer (`JobDrawer`) is keyed on it: it opens on any id, the detail read
 * answering for jobs no chip lists.
 */
const props = defineProps({
  jobs: { type: Array, default: () => [] },
  counts: { type: Object, required: true },
  printers: { type: Array, default: () => [] },
  serverNow: { type: String, default: null },
})

const q = useQueue(props)
const { chip, jobs, counts, printers, serverNow, paused, pausedAt, arrivals, failing, busy, clearing, selectedId, detail, detailFailed, freshPrinters, freshNow } = q

const printerByName = computed(() => new Map(printers.value.map((p) => [p.name, p])))

const summary = computed(() => {
  const c = counts.value
  return [
    plural('printQueue.summary.pending', c.pending || 0),
    plural('printQueue.summary.failed', c.failed || 0),
    plural('printQueue.summary.printed', c.printed || 0),
  ].join(' · ')
})

const pausedNote = computed(() =>
  arrivals.value > 0
    ? plural('printQueue.paused.arrivals', arrivals.value, { time: pausedAt.value })
    : t('printQueue.paused.frozen', { time: pausedAt.value })
)

const liveText = computed(() => {
  if (paused.value) return t('printQueue.live.paused', { time: pausedAt.value })

  return failing.value ? t('printQueue.live.failing') : t('printQueue.live.on')
})

const emptyKey = computed(() => (chip.value === 'pending' ? 'pending' : 'other'))
</script>

<template>
  <BoHeader :title="t('printQueue.title')" :summary="summary">
    <template #below>
      <div class="bo-pq-bar">
        <div class="bo-pq-chips" role="tablist" :aria-label="t('printQueue.chipsLabel')">
          <button
            v-for="id in CHIPS"
            :key="id"
            type="button"
            role="tab"
            class="bo-pq-chip"
            :class="{ 'is-on': chip === id }"
            :aria-selected="chip === id ? 'true' : 'false'"
            :data-test="`chip-${id}`"
            @click="q.setChip(id)"
          >{{ t(`printQueue.chip.${id}`) }}<span class="bo-pq-chip__count" :data-test="`count-${id}`">{{ counts[id] ?? 0 }}</span></button>
        </div>
        <div class="bo-pq-live">
          <span class="bo-pq-pill" :class="{ 'is-paused': paused, 'is-failing': failing && !paused }" aria-live="polite" data-test="live">
            <span class="bo-pq-pill__dot" />{{ liveText }}
          </span>
          <button type="button" class="bo-btn" :class="paused ? 'bo-btn--primary' : 'bo-btn--outline'" data-test="toggle-pause" :aria-pressed="paused ? 'true' : 'false'" @click="q.togglePause">
            {{ paused ? t('printQueue.live.resume') : t('printQueue.live.pause') }}
          </button>
        </div>
      </div>
    </template>
  </BoHeader>

  <div class="bo-page bo-pq">
    <div v-if="paused" class="bo-pq-banner bo-pq-banner--paused" role="status" data-test="paused-banner">
      <BoIcon name="info" :size="18" />
      <span class="bo-pq-banner__text" data-test="paused-note">{{ pausedNote }}</span>
      <button type="button" class="bo-btn bo-btn--outline" data-test="refresh-once" @click="q.refreshOnce">{{ t('printQueue.paused.refreshOnce') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" data-test="resume" @click="q.resume">{{ t('printQueue.paused.resume') }}</button>
    </div>

    <div v-if="(counts.failed || 0) > 0" class="bo-pq-banner bo-pq-banner--failed" role="alert" data-test="failed-banner">
      <BoIcon name="alert" :size="18" />
      <span class="bo-pq-banner__text" data-test="failed-note">{{ plural('printQueue.failedBanner.note', counts.failed) }}</span>
      <button type="button" class="bo-btn bo-btn--danger" data-test="retry-all" :disabled="busy" @click="q.retryAll">{{ t('printQueue.failedBanner.retryAll') }}</button>
    </div>

    <div class="bo-card bo-pq-table">
      <div class="bo-pq-row bo-pq-row--head" aria-hidden="true">
        <span>{{ t('printQueue.col.job') }}</span>
        <span>{{ t('printQueue.col.printer') }}</span>
        <span>{{ t('printQueue.col.status') }}</span>
        <span>{{ t('printQueue.col.created') }}</span>
        <span class="bo-pq-row__count" data-test="rows-count">{{ plural('printQueue.rowsCount', jobs.length) }}</span>
      </div>
      <QueueRow
        v-for="job in jobs"
        :key="job.id"
        :job="job"
        :printer="printerByName.get(job.printer) || null"
        :server-now="serverNow"
        :busy="busy"
        @open="q.select"
        @retry="q.retry"
        @cancel="q.cancel"
      />
      <div v-if="jobs.length === 0" class="bo-pq-empty" data-test="empty">
        <span class="bo-pq-empty__title">{{ t(`printQueue.empty.${emptyKey}.title`) }}</span>
        <span class="bo-pq-empty__note">{{ t(`printQueue.empty.${emptyKey}.note`) }}</span>
      </div>
    </div>

    <div class="bo-pq-foot">
      <span data-test="foot-note">{{ t('printQueue.footNote') }}</span>
      <button type="button" class="bo-btn bo-btn--sm bo-btn--outline" data-test="clear-printed" :disabled="busy || !(counts.completedInTable > 0)" @click="q.askClear">{{ t('printQueue.clear.button') }}</button>
      <a class="bo-link-muted" href="/admin/printers">{{ t('printQueue.printerSettings') }}</a>
    </div>
  </div>

  <BoModal :open="Boolean(clearing)" :title="t('printQueue.clear.title')" @close="q.cancelClear">
    <p v-if="clearing" class="bo-pq-clear" data-test="clear-body">{{ plural('printQueue.clear.body', clearing.count) }}</p>
    <template #actions>
      <button type="button" class="bo-btn bo-btn--outline" data-test="clear-keep" @click="q.cancelClear">{{ t('common.keep') }}</button>
      <button type="button" class="bo-btn bo-btn--danger" data-test="clear-confirm" :disabled="busy" @click="q.confirmClear">{{ t('printQueue.clear.confirm') }}</button>
    </template>
  </BoModal>

  <JobDrawer
    :open="selectedId !== null"
    :job-id="selectedId"
    :job="detail"
    :failed="detailFailed"
    :printers="freshPrinters"
    :server-now="freshNow"
    :busy="busy"
    @close="q.select(null)"
    @retry="q.retry"
    @cancel="q.cancel"
    @move="q.move"
    @print-again="q.printAgain"
  />

  <BoToast />
</template>
