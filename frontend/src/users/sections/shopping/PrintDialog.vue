<script setup>
import { computed, nextTick, ref } from 'vue'
import { t } from '../../lib/i18n.js'
import { sendTicket, ticketLines } from './ticket.js'

const props = defineProps({
  /** The payload's printers: the active UTILITY ones, never the till or the kitchen. */
  printers: { type: Array, default: () => [] },
  dateLabel: { type: String, default: '' },
  note: { type: String, default: '' },
  groups: { type: Array, default: () => [] },
  suppliers: { type: Array, default: () => [] },
  layout: { type: String, default: 'phone' },
  /** `useShopping().saveNow`: resolves true only when the server holds exactly what is on screen. */
  saveNow: { type: Function, required: true },
})
const emit = defineEmits(['close', 'toast'])

const chosen = ref(null)
const printer = computed(() => props.printers.find((p) => p.id === chosen.value) ?? props.printers[0] ?? null)
const busy = ref(false)
const error = ref('')
const preview = computed(() => ticketLines({ dateLabel: props.dateLabel, note: props.note, groups: props.groups, suppliers: props.suppliers }))

function fail(text) {
  error.value = text
  emit('toast', { text, tone: 'error' })
}

/**
 * Store the list, THEN compose and queue it: the ticket is the saved list, so a quantity typed a moment ago is on the
 * paper and a list the server refused is never printed. It reports QUEUED, which is all that is known: the printer
 * collects the job when it next asks.
 */
async function send() {
  if (busy.value || !printer.value) return
  busy.value = true
  error.value = ''
  const target = printer.value
  try {
    if (!(await props.saveNow())) {
      fail(t('shopping.printDialog.notSaved'))
      return
    }
    await nextTick() // the props below are the stored list, not the one drawn before the save's answer arrived
    await sendTicket({ printer: target, dateLabel: props.dateLabel, note: props.note, groups: props.groups, suppliers: props.suppliers })
    emit('toast', { text: t('shopping.printDialog.queued', { printer: target.name }), tone: 'ok' })
    emit('close')
  } catch {
    fail(t('shopping.printDialog.failed'))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="sh-print" :class="`sh-print--${layout}`" role="dialog" aria-modal="true" :aria-label="t('shopping.printDialog.title')" data-testid="print-dialog">
    <div class="sh-print__backdrop" @click="!busy && emit('close')" />
    <div class="sh-print__panel">
      <header class="sh-print__head">
        <div class="sh-print__titles">
          <h2>{{ t('shopping.printDialog.title') }}</h2>
          <span>{{ dateLabel }}</span>
        </div>
        <button type="button" class="sh-print__x" data-testid="close" :aria-label="t('shopping.printDialog.close')" :disabled="busy" @click="emit('close')">×</button>
      </header>

      <div class="sh-print__body">
        <div class="sh-print__field">
          <span class="sh-print__label">{{ t('shopping.printDialog.printer') }}</span>
          <p v-if="printers.length === 0" class="sh-print__empty" data-testid="no-printers">{{ t('shopping.printDialog.noPrinters') }}</p>
          <div v-else class="sh-print__printers">
            <button
              v-for="p in printers"
              :key="p.id"
              type="button"
              class="sh-printer"
              data-testid="printer"
              :aria-pressed="printer && p.id === printer.id ? 'true' : 'false'"
              :disabled="busy"
              @click="chosen = p.id"
            >{{ p.name }}</button>
          </div>
        </div>

        <div class="sh-print__field">
          <span class="sh-print__label">{{ t('shopping.printDialog.preview') }}</span>
          <div class="sh-ticket" data-testid="preview" aria-hidden="true">
            <template v-for="(line, i) in preview" :key="i">
              <hr v-if="line.kind === 'rule'" class="sh-ticket__rule">
              <div v-else class="sh-ticket__line" :class="`sh-ticket__line--${line.kind}`">{{ line.text }}</div>
            </template>
          </div>
        </div>

        <p v-if="error" class="sh-print__error" role="alert" data-testid="error">{{ error }}</p>
      </div>

      <footer class="sh-print__foot">
        <button type="button" class="sh-outline" data-testid="cancel" :disabled="busy" @click="emit('close')">{{ t('shopping.printDialog.cancel') }}</button>
        <button type="button" class="sh-primary" data-testid="send" :disabled="busy || !printer" @click="send">{{ busy ? t('shopping.printDialog.sending') : t('shopping.printDialog.send') }}</button>
      </footer>
    </div>
  </div>
</template>
