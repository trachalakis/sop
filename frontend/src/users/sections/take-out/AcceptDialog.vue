<script setup>
import { computed, ref } from 'vue'
import { t } from '../../lib/i18n.js'
import { euros } from '../../lib/format.js'

// "Ready in how many minutes?" -- the one question before an online request becomes an order. Presets 15 / 25 / 40 / 60
// (25 chosen), or any whole number of minutes from 5 to 180, the range the server enforces (it answers 422 outside it).
const props = defineProps({
  request: { type: Object, required: true },
  busy: { type: Boolean, default: false },
})
const emit = defineEmits(['confirm', 'cancel'])

const PRESETS = [15, 25, 40, 60]
const MIN = 5
const MAX = 180
// a string while typing: an empty or half-typed field must not turn into 0 behind the user's back
const typed = ref('25')
const eta = computed(() => (/^\d+$/.test(String(typed.value).trim()) ? Number(String(typed.value).trim()) : NaN))
const valid = computed(() => Number.isInteger(eta.value) && eta.value >= MIN && eta.value <= MAX)

const name = computed(() => props.request.customerName || t('takeout.requests.anon'))
const sub = computed(() => `${t('takeout.requests.dialogSub')} · ${euros(props.request.total)}`)

const choose = (n) => { typed.value = String(n) }
const confirm = () => { if (valid.value && !props.busy) emit('confirm', eta.value) }
</script>

<template>
  <div>
    <div class="to-scrim" data-testid="accept-scrim" @click="emit('cancel')" />
    <div class="to-confirm to-accept" role="dialog" aria-modal="true" :aria-label="t('takeout.requests.dialogLabel')" data-testid="accept-dialog">
      <div class="to-confirm__text">
        <span class="to-confirm__title" data-testid="accept-title">{{ t('takeout.requests.dialogTitle', { name }) }}</span>
        <span class="to-confirm__sub" data-testid="accept-sub">{{ sub }}</span>
      </div>
      <div class="to-accept__presets" role="group" :aria-label="t('takeout.requests.etaLabel')">
        <button
          v-for="n in PRESETS"
          :key="n"
          type="button"
          class="to-accept__preset"
          :aria-pressed="eta === n ? 'true' : 'false'"
          data-testid="eta-preset"
          @click="choose(n)"
        >{{ n }}</button>
      </div>
      <label class="to-accept__field">
        <span>{{ t('takeout.requests.etaLabel') }}</span>
        <input v-model="typed" type="number" inputmode="numeric" :min="MIN" :max="MAX" step="1" data-testid="eta-input" @keydown.enter.prevent="confirm" />
      </label>
      <span v-if="!valid" class="to-accept__error" role="alert" data-testid="eta-error">{{ t('takeout.requests.etaError', { min: MIN, max: MAX }) }}</span>
      <div class="to-confirm__buttons">
        <button type="button" class="to-confirm__no-btn" data-testid="accept-cancel" @click="emit('cancel')">{{ t('takeout.requests.cancel') }}</button>
        <button type="button" class="to-confirm__yes" :disabled="!valid || busy" data-testid="accept-confirm" @click="confirm">{{ valid ? t('takeout.requests.confirm', { eta }) : t('takeout.requests.accept') }}</button>
      </div>
    </div>
  </div>
</template>
