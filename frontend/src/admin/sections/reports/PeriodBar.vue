<script setup>
import { computed, ref, watch } from 'vue'
import { BoChip, BoField, BoSegmented } from '../../components/index.js'
import { t } from '../../lib/i18n.js'

// The top of the Reports screen. It holds no state of its own about WHAT is shown: every control renders the prop it is
// handed and emits the choice, and the page decides. Two of those props are deliberately not the same kind of truth:
//  - `view`, `period` and `menuId` are STATE (what the owner last chose), so the tabs move the moment they are pressed
//    even while an answer is in flight, and a menu chip is pressed only when `menuId` says so, because the server may
//    sanitise a menu away and the answer is read back;
//  - `periodText` describes the FIGURES on screen, which can be a period behind the state after a failure or during a
//    slow fetch. It is built by the page from `data.period` and rendered as given, never derived from `period` here.
//    `menuText` is the same kind of truth: the menu the figures cover, as text for the PAPER (the chips that say it on the
//    screen are hidden in print, and a printed report of one menu would not say which). The stylesheet shows it only there.
const props = defineProps({
  view: { type: String, required: true },
  period: { type: String, required: true },
  from: { type: String, default: null },
  to: { type: String, default: null },
  menus: { type: Array, default: () => [] },
  menuId: { type: Number, default: null },
  periodText: { type: String, default: '' },
  menuText: { type: String, default: '' },
})
const emit = defineEmits(['update:view', 'update:period', 'update:range', 'update:menuId', 'export', 'print'])

const views = [
  { id: 'overview', label: t('reports.view.overview') },
  { id: 'waiters', label: t('reports.view.waiters') },
]
const periods = ['today', 'yesterday', 'week', 'month'].map((id) => ({ id, label: t(`reports.period.${id}`) }))

// The two dates are a draft until Apply: a range is a question, and half of one is not. Typing asks nothing; Apply
// emits both at once, so the page changes `from` and `to` in one step and the composable fetches once. `complete` is
// the one condition for a range that can be asked: both dates present and in order (ISO dates compare as strings).
// It disables the button and guards apply(), so the two cannot drift; the server still refuses what it must.
const draftFrom = ref(props.from || '')
const draftTo = ref(props.to || '')
watch(() => props.from, (v) => { draftFrom.value = v || '' })
watch(() => props.to, (v) => { draftTo.value = v || '' })

const complete = computed(() => Boolean(draftFrom.value && draftTo.value && draftFrom.value <= draftTo.value))

function apply() {
  if (!complete.value) return
  emit('update:range', { from: draftFrom.value, to: draftTo.value })
}
</script>

<template>
  <header class="bo-header bo-reports-bar">
    <div class="bo-header__row bo-reports-bar__row">
      <h1 class="bo-header__title">{{ t('reports.title') }}</h1>
      <span v-if="periodText" class="bo-header__summary" data-test="period-text">{{ periodText }}</span>
      <span v-if="menuText" class="bo-header__summary bo-reports-bar__print-menu" data-test="print-menu">{{ menuText }}</span>
      <BoSegmented class="bo-reports-bar__views" :aria-label="t('reports.view.aria')" :options="views" :model-value="view" @update:model-value="emit('update:view', $event)" />
      <div class="bo-header__actions">
        <button type="button" class="bo-btn bo-btn--outline" data-test="export" @click="emit('export')">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12M7 10l5 5 5-5M4 19h16" /></svg>{{ t('reports.export') }}
        </button>
        <button type="button" class="bo-btn bo-btn--outline" data-test="print" @click="emit('print')">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 8V3h10v5" /><rect x="3" y="8" width="18" height="9" rx="2" /><path d="M7 14h10v7H7z" /></svg>{{ t('reports.print') }}
        </button>
      </div>
    </div>

    <div class="bo-header__row bo-reports-bar__row">
      <BoSegmented :aria-label="t('reports.period.aria')" :options="periods" :model-value="period" @update:model-value="emit('update:period', $event)" />
      <button type="button" class="bo-btn bo-btn--outline" data-test="custom" :aria-pressed="period === 'custom' ? 'true' : 'false'" :class="{ 'is-active': period === 'custom' }" @click="emit('update:period', 'custom')">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" /><path d="M3 10h18M8 3v4M16 3v4" /></svg>{{ t('reports.period.custom') }}
      </button>
      <div class="bo-reports-bar__menus" role="group" data-test="menu-chips" :aria-label="t('reports.menus.aria')">
        <BoChip filter :tone="menuId === null ? 'on' : 'default'" @click="emit('update:menuId', null)">{{ t('reports.menus.all') }}</BoChip>
        <BoChip v-for="menu in menus" :key="menu.id" filter :tone="menuId === menu.id ? 'on' : 'default'" @click="emit('update:menuId', menu.id)">{{ menu.name }}</BoChip>
      </div>
    </div>

    <div v-if="period === 'custom'" class="bo-header__row bo-reports-bar__row bo-reports-bar__range" data-test="range">
      <BoField :label="t('reports.period.from')" for="reports-from">
        <input id="reports-from" v-model="draftFrom" type="date" class="bo-input" data-test="from" />
      </BoField>
      <BoField :label="t('reports.period.to')" for="reports-to">
        <input id="reports-to" v-model="draftTo" type="date" class="bo-input" data-test="to" />
      </BoField>
      <button type="button" class="bo-btn bo-btn--primary" data-test="apply" :disabled="!complete" @click="apply">{{ t('reports.period.apply') }}</button>
    </div>
  </header>
</template>
