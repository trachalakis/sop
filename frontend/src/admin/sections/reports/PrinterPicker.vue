<script setup>
import { ref, watch } from 'vue'
import { BoModal } from '../../components/index.js'
import { t } from '../../lib/i18n.js'

/**
 * Which printer prints the report. Presentational: the page fetches the active printers and decides what happens on
 * `choose`. `loading`/`error` are the page's states of that fetch.
 */
const props = defineProps({
  printers: { type: Array, default: () => [] },
  loading: { type: Boolean, default: false },
  error: { type: Boolean, default: false },
})
const emit = defineEmits(['choose', 'close'])

const selected = ref(null)
watch(() => props.printers, (list) => {
  if (selected.value !== null && !list.some((p) => p.id === selected.value)) selected.value = null
  if (selected.value === null && list.length === 1) selected.value = list[0].id
}, { immediate: true })

function submit() {
  const printer = props.printers.find((p) => p.id === selected.value)
  if (printer) emit('choose', printer)
}
</script>

<template>
  <BoModal :open="true" :title="t('reports.printer.title')" @close="emit('close')">
    <p v-if="loading" data-test="loading">{{ t('reports.printer.loading') }}</p>
    <p v-else-if="error" role="alert" data-test="error">{{ t('reports.printer.loadFailed') }}</p>
    <p v-else-if="!printers.length" data-test="empty">{{ t('reports.printer.none') }}</p>
    <template v-else>
      <p>{{ t('reports.printer.hint') }}</p>
      <div role="radiogroup" :aria-label="t('reports.printer.aria')">
        <label v-for="p in printers" :key="p.id" class="bo-rep-printer" data-test="printer">
          <input v-model="selected" type="radio" name="report-printer" :value="p.id" />
          <span>{{ p.name }}</span>
        </label>
      </div>
    </template>
    <template #actions>
      <button type="button" class="bo-btn bo-btn--outline" data-test="cancel" @click="emit('close')">{{ t('reports.printer.cancel') }}</button>
      <button type="button" class="bo-btn" data-test="confirm" :disabled="selected === null || loading || error" @click="submit">{{ t('reports.printer.print') }}</button>
    </template>
  </BoModal>
</template>
