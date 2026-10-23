<script setup>
import { ref, computed, watch } from 'vue'
import { BoModal, BoToggleRow } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { tabNote } from './menus.js'

const props = defineProps({
  open: { type: Boolean, default: false },
  what: { type: String, required: true },
  menus: { type: Array, required: true },
  currentMenuId: { type: Number, default: null },
  busy: { type: Boolean, default: false },
  onCopy: { type: Function, required: true },
})
const emit = defineEmits(['close'])

const targets = ref([])
const overwrite = ref(false)
const errorText = ref('')
const working = ref(false)

watch(() => props.open, (open) => {
  if (!open) return
  targets.value = []
  overwrite.value = false
  errorText.value = ''
})

const others = computed(() => props.menus.filter((m) => m.id !== props.currentMenuId))
const names = computed(() => others.value.filter((m) => targets.value.includes(m.id)).map((m) => m.name).join(', '))
const canSubmit = computed(() => targets.value.length > 0 && !props.busy && !working.value)

function toggle(id, on) {
  targets.value = on ? [...targets.value, id] : targets.value.filter((x) => x !== id)
}

async function submit() {
  errorText.value = ''
  working.value = true
  try {
    await props.onCopy([...targets.value], overwrite.value)
    emit('close')
  } catch (e) {
    errorText.value = (e && e.fields && e.fields.targetMenuIds) || (e && e.message) || t('common.error.generic')
  } finally {
    working.value = false
  }
}
</script>

<template>
  <BoModal :open="open" :title="t('menus.copy.title', { what })" @close="emit('close')">
    <div class="bo-stack">
      <p class="bo-muted" style="margin: 0; font-size: 13px">{{ t('menus.copy.sub') }}</p>
      <div class="bo-stack" style="gap: 6px">
        <span class="bo-field__label">{{ t('menus.copy.targets') }}</span>
        <label v-for="m in others" :key="m.id" class="bo-target" :class="{ 'is-on': targets.includes(m.id) }">
          <input type="checkbox" class="bo-check" :data-test="`target-${m.id}`" :checked="targets.includes(m.id)" @change="toggle(m.id, $event.target.checked)" />
          <span class="bo-stack" style="gap: 2px">
            <span>{{ m.name }}</span>
            <span class="bo-target__meta">{{ tabNote(m) }} · {{ plural('menus.itemsCount', m.itemCount) }}</span>
          </span>
        </label>
      </div>
      <BoToggleRow v-model="overwrite" :title="t('menus.copy.overwrite')" :description="t('menus.copy.overwriteHint')" data-test="overwrite" />
      <p class="bo-muted" style="margin: 0; font-size: 12px">{{ t('menus.copy.note') }}</p>
      <span v-if="errorText" class="bo-field__hint" style="color: var(--bo-red-text)" data-test="error">{{ errorText }}</span>
    </div>
    <template #actions>
      <button type="button" class="bo-btn bo-btn--outline" @click="emit('close')">{{ t('common.cancel') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" data-test="submit" :disabled="!canSubmit" @click="submit">{{ targets.length > 0 ? t('menus.copy.submit', { names }) : t('menus.copy.pick') }}</button>
    </template>
  </BoModal>
</template>
