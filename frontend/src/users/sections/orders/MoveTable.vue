<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { t, plural } from '../../lib/i18n.js'

// Move a whole table — guests, order, held items and payments — to a FREE table (MoveTable: a bottom sheet on the
// phone; MoveTableWeb: a centred dialog with Cancel on the tablet). The done state has one button and no Undo (a move
// back is another move). A 409 `taken` (someone opened that table meanwhile) is said inline, the board re-read and
// the pick cleared.
const props = defineProps({
  order: { type: Object, required: true },
  board: { type: Object, required: true },
  wide: { type: Boolean, default: false },
  write: { type: Function, required: true },
})
const emit = defineEmits(['close', 'toast', 'refresh'])

const free = computed(() => props.board.freeTables || [])
const picked = ref(null)
const done = ref(null) // { from, to } once moved
const pickedTable = computed(() => free.value.find((f) => f.id === picked.value) || null)
watch(free, () => { if (picked.value !== null && !pickedTable.value && !done.value) picked.value = null })
const busy = ref(false)
const error = ref('')

const fromName = computed(() => props.order.table.name)
const sub = computed(() => t('orders.moveTable.sub', {
  adults: plural('orders.tile.adults', props.order.adults),
  children: plural('orders.tile.children', props.order.children),
}))
const btnLabel = computed(() => {
  if (!pickedTable.value) return t('orders.moveTable.pick')
  if (busy.value) return t('orders.moveTable.busy')
  return t('orders.moveTable.go', { name: pickedTable.value.name })
})

function pick(id) {
  picked.value = id
  error.value = ''
}

async function move() {
  if (!pickedTable.value || busy.value) return
  const from = fromName.value
  const to = pickedTable.value.name
  error.value = ''
  busy.value = true
  let out
  try {
    out = await props.write('post', `/orders/${props.order.id}/move`, { tableId: pickedTable.value.id })
  } finally {
    busy.value = false
  }
  if (out.ok) {
    done.value = { from, to }
    return
  }
  if (out.status === 409 && out.code === 'taken') {
    error.value = out.message
    picked.value = null
    emit('refresh')
    return
  }
  if (out.status === 422 && out.fields && out.fields.tableId) {
    error.value = out.message
    picked.value = null
    emit('refresh')
    return
  }
  emit('toast', { text: out.message, tone: 'error' })
  if (out.status === 404 || (out.status === 409 && out.code === 'closed')) emit('close')
}

const closeBtn = ref(null)
onMounted(() => nextTick(() => closeBtn.value && closeBtn.value.focus && closeBtn.value.focus()))
</script>

<template>
  <div class="ord-ci ord-ci--table" :class="{ 'ord-ci--wide': wide }" data-testid="move-table-sheet" @keydown.esc="emit('close')">
    <div class="ord-ci__scrim" aria-hidden="true" @click="emit('close')" />
    <div role="dialog" aria-modal="true" aria-labelledby="ord-mt-title" class="ord-ci__box">
      <div v-if="!wide" class="ord-ci__grip" aria-hidden="true" />

      <template v-if="!done">
        <div class="ord-ci__head">
          <div class="ord-ci__title ord-ci__title--gap4">
            <h2 id="ord-mt-title">{{ t('orders.moveTable.title', { name: fromName }) }}</h2>
            <span class="ord-ci__sub" data-testid="mt-sub">{{ sub }}</span>
          </div>
          <button ref="closeBtn" type="button" class="ord-ci__close" :aria-label="t('orders.moveTable.close')" data-testid="mt-close" @click="emit('close')">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
          </button>
        </div>
        <fieldset class="ord-ci__fieldset ord-ci__fieldset--free">
          <legend>{{ t('orders.moveTable.free', { n: free.length }) }}</legend>
          <div v-if="free.length" class="ord-ci__tables ord-ci__tables--free">
            <button
              v-for="f in free"
              :key="f.id"
              type="button"
              class="ord-ci__tile ord-ci__tile--free"
              :class="{ 'ord-ci__tile--on': f.id === picked }"
              :aria-pressed="f.id === picked ? 'true' : 'false'"
              :aria-label="t('orders.moveTable.tileAria', { name: f.name })"
              data-testid="mt-table"
              @click="pick(f.id)"
            >
              <span class="ord-ci__tilename">{{ f.name }}</span>
              <span class="ord-ci__tilesub">{{ f.id === picked ? t('orders.moveTable.tileSelected') : t('orders.moveTable.tileFree') }}</span>
            </button>
          </div>
          <p v-else class="ord-open__none" data-testid="mt-none">{{ t('orders.moveTable.none') }}</p>
        </fieldset>
        <p v-if="error" class="ord-ci__error" role="alert" data-testid="mt-error">{{ error }}</p>
        <div class="ord-ci__mtfoot">
          <button v-if="wide" type="button" class="ord-secondary ord-ci__mtcancel" data-testid="mt-cancel" @click="emit('close')">{{ t('orders.moveTable.cancel') }}</button>
          <button type="button" class="ord-primary ord-ci__confirm" :disabled="!pickedTable || busy" data-testid="mt-go" @click="move">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12h14M13 6l6 6-6 6" /></svg>{{ btnLabel }}
          </button>
        </div>
      </template>

      <div v-else role="status" class="ord-ci__done" data-testid="mt-done">
        <div class="ord-ci__tick" aria-hidden="true">
          <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5" /></svg>
        </div>
        <h2 id="ord-mt-title" data-testid="mt-done-title">{{ t('orders.moveTable.doneTitle', { name: done.to }) }}</h2>
        <p data-testid="mt-done-text">{{ t('orders.moveTable.doneText', { from: done.from, to: done.to }) }}</p>
        <button type="button" class="ord-primary ord-ci__donebtn" data-testid="mt-done-button" @click="emit('close')">
          {{ wide ? t('orders.moveTable.backTables') : t('orders.moveTable.open', { name: done.to }) }}
        </button>
      </div>
    </div>
  </div>
</template>
