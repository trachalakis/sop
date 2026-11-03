<script setup>
import { t } from '../../lib/i18n.js'
import { duration } from './attendance.js'

/**
 * Who is on shift right now, one card each. Presentational: the hours are the payload's own `minutes` (measured by the
 * server against its `serverNow`), so a manager's phone in another timezone, or a clock that is wrong, shows the same
 * figure the server computed. Nothing here ticks; the page's poll replaces the list. Drawn only when someone is on shift.
 */
defineProps({
  /** `onShiftNow` of the payload: `[{scanId, name, initials, role, inAt, minutes}]`. */
  people: { type: Array, required: true },
})
</script>

<template>
  <section v-if="people.length" class="bo-at-strip" :aria-label="t('attendance.strip.aria')" data-test="on-shift-strip">
    <span class="bo-at-strip__heading" data-test="heading">{{ t('attendance.strip.heading', { n: people.length }) }}</span>
    <div class="bo-at-strip__grid">
      <div v-for="p in people" :key="p.scanId" class="bo-at-card" data-test="on-shift">
        <span class="bo-at-avatar is-running bo-at-avatar--big" data-test="initials">{{ p.initials }}</span>
        <div class="bo-at-card__text">
          <span class="bo-at-card__name" data-test="name">{{ p.name }}</span>
          <span class="bo-at-card__since" data-test="since">{{ t('attendance.strip.since', { at: p.inAt, duration: duration(p.minutes) }) }}</span>
        </div>
        <span class="bo-at-card__dot" aria-hidden="true" />
      </div>
    </div>
  </section>
</template>
