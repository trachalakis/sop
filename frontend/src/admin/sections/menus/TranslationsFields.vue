<script setup>
import { ref, computed } from 'vue'
import { BoField, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { langLabel, languageSummary } from './menus.js'

const props = defineProps({
  modelValue: { type: Object, required: true },
  languages: { type: Array, required: true },
  defaultLanguage: { type: String, required: true },
  withDescription: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
  idPrefix: { type: String, default: 'tr' },
})
const emit = defineEmits(['update:modelValue'])

const open = ref(false)
const nameInput = ref(null)
const others = computed(() => props.languages.filter((l) => l.code !== props.defaultLanguage))
const summary = computed(() => languageSummary(props.modelValue, props.languages, props.defaultLanguage))
const defaultName = computed(() => (props.modelValue[props.defaultLanguage] || {}).name || '')
const defaultDescription = computed(() => (props.modelValue[props.defaultLanguage] || {}).description || '')

function valueOf(code, field) { return (props.modelValue[code] || {})[field] || '' }

function set(code, field, value) {
  emit('update:modelValue', { ...props.modelValue, [code]: { ...(props.modelValue[code] || {}), [field]: value } })
}

function focusName() { if (nameInput.value) nameInput.value.focus() }
defineExpose({ focusName })
</script>

<template>
  <div class="bo-stack">
    <BoField :label="t('menus.item.name', { lang: langLabel(defaultLanguage) })" :error="errors.name || ''" :for="`${idPrefix}-name-${defaultLanguage}`">
      <input :id="`${idPrefix}-name-${defaultLanguage}`" ref="nameInput" class="bo-input bo-input--strong" data-test="name-default" :value="valueOf(defaultLanguage, 'name')" maxlength="128" @input="set(defaultLanguage, 'name', $event.target.value)" />
    </BoField>
    <BoField v-if="withDescription" :label="t('menus.item.description', { lang: langLabel(defaultLanguage) })" :error="errors.translations || ''" :for="`${idPrefix}-desc-${defaultLanguage}`">
      <textarea :id="`${idPrefix}-desc-${defaultLanguage}`" class="bo-textarea" rows="2" data-test="description-default" :value="valueOf(defaultLanguage, 'description')" maxlength="500" @input="set(defaultLanguage, 'description', $event.target.value)" />
    </BoField>

    <div v-if="others.length > 0" class="bo-collapsible" :class="{ 'is-open': open }">
      <button type="button" class="bo-collapsible__btn" data-test="others-toggle" :aria-expanded="open ? 'true' : 'false'" @click="open = !open">
        <span>{{ t('menus.translations.others') }}</span>
        <span class="bo-row" style="gap: 6px; flex-wrap: nowrap">
          <span class="bo-collapsible__summary" data-test="others-summary">{{ summary }}</span>
          <BoIcon name="chevron-right" :size="16" class="bo-collapsible__chevron" />
        </span>
      </button>
      <div v-if="open" class="bo-collapsible__body">
        <template v-for="l in others" :key="l.code">
          <BoField :label="t('menus.item.name', { lang: langLabel(l.code) })" :for="`${idPrefix}-name-${l.code}`">
            <input :id="`${idPrefix}-name-${l.code}`" class="bo-input" :data-test="`name-${l.code}`" :placeholder="defaultName" :value="valueOf(l.code, 'name')" maxlength="128" @input="set(l.code, 'name', $event.target.value)" />
          </BoField>
          <BoField v-if="withDescription" :label="t('menus.item.description', { lang: langLabel(l.code) })" :for="`${idPrefix}-desc-${l.code}`">
            <textarea :id="`${idPrefix}-desc-${l.code}`" class="bo-textarea" rows="2" :data-test="`description-${l.code}`" :placeholder="defaultDescription" :value="valueOf(l.code, 'description')" maxlength="500" @input="set(l.code, 'description', $event.target.value)" />
          </BoField>
        </template>
        <span class="bo-field__hint">{{ t('menus.translations.hint', { lang: langLabel(defaultLanguage) }) }}</span>
      </div>
    </div>
  </div>
</template>
