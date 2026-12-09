<script setup>
import { t } from '../lib/i18n.js'
import './printFailures.css'

// The printers whose ticket did not reach the print queue, each with "Print again" (just that ticket). Shown on the
// sent view and as a small banner on the table. Shared by the waiter Orders app and My orders.
defineProps({
  failures: { type: Array, required: true }, // [{ id, printerName, busy, retry() }]
})
const emit = defineEmits(['dismiss'])
</script>

<template>
  <div class="ord-printfail" role="alert" data-testid="print-failures">
    <strong>{{ t('orders.print.failedTitle') }}</strong>
    <div v-for="f in failures" :key="f.id" class="ord-printfail__row" data-testid="print-failure">
      <span>{{ t('orders.print.failed', { printer: f.printerName }) }}</span>
      <span class="ord-printfail__actions">
        <button type="button" class="ord-printfail__again" :disabled="f.busy" :aria-label="t('orders.print.againAria', { printer: f.printerName })" data-testid="print-again" @click="f.retry()">{{ t('orders.print.again') }}</button>
        <button type="button" class="ord-printfail__dismiss" :aria-label="t('orders.print.dismissAria', { printer: f.printerName })" data-testid="print-dismiss" @click="emit('dismiss', f.id)">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
        </button>
      </span>
    </div>
  </div>
</template>
