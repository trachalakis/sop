<script setup>
import { ref, computed } from 'vue'
import { BoField, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { langLabel, languageSummary } from './menus.js'

// Translations are keyed by the language's id: pt_PT and pt_BR share a two-letter code and must not share a field.
const props = defineProps({
  modelValue: { type: Object, required: true },
  languages: { type: Array, required: true },
  defaultLanguageId: { type: Number, default: null },
  withDescription: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
  idPrefix: { type: String, default: 'tr' },
})
const emit = defineEmits(['update:modelValue'])

const open = ref(false)
const nameInput = ref(null)
// No fallback: a default that is not among the active languages is a misconfiguration (DefaultLanguage falls
// back to any row, including an inactive one), and a form that quietly wrote to a key no language holds would
// fail every save with an unsatisfiable name error.
const def = computed(() => props.languages.find((l) => l.id === props.defaultLanguageId) || null)
const others = computed(() => (def.value === null ? [] : props.languages.filter((l) => l.id !== props.defaultLanguageId)))
const summary = computed(() => languageSummary(props.modelValue, props.languages, props.defaultLanguageId))
const defaultName = computed(() => (def.value === null ? '' : (props.modelValue[def.value.id] || {}).name || ''))
const defaultDescription = computed(() => (def.value === null ? '' : (props.modelValue[def.value.id] || {}).description || ''))

function valueOf(languageId, field) { return (props.modelValue[languageId] || {})[field] || '' }

function set(languageId, field, value) {
  emit('update:modelValue', { ...props.modelValue, [languageId]: { ...(props.modelValue[languageId] || {}), [field]: value } })
}

function focusName() { if (nameInput.value) nameInput.value.focus() }
defineExpose({ focusName })
</script>

<template>
  <div class="bo-stack">
    <div v-if="def === null" class="bo-field is-error" data-test="no-default">
      <span class="bo-field__hint">{{ t('menus.translations.noDefault') }}</span>
    </div>
    <template v-else>
      <BoField :label="t('menus.item.name', { lang: langLabel(def.code, languages) })" :error="errors.name || ''" :for="`${idPrefix}-name-${def.code}`">
        <input :id="`${idPrefix}-name-${def.code}`" ref="nameInput" class="bo-input bo-input--strong" data-test="name-default" :value="valueOf(def.id, 'name')" maxlength="128" @input="set(def.id, 'name', $event.target.value)" />
      </BoField>
      <BoField v-if="withDescription" :label="t('menus.item.description', { lang: langLabel(def.code, languages) })" :error="errors.translations || ''" :for="`${idPrefix}-desc-${def.code}`">
        <textarea :id="`${idPrefix}-desc-${def.code}`" class="bo-textarea" rows="2" data-test="description-default" :value="valueOf(def.id, 'description')" maxlength="500" @input="set(def.id, 'description', $event.target.value)" />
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
          <template v-for="l in others" :key="l.id">
            <BoField :label="t('menus.item.name', { lang: langLabel(l.code, languages) })" :for="`${idPrefix}-name-${l.code}`">
              <input :id="`${idPrefix}-name-${l.code}`" class="bo-input" :data-test="`name-${l.code}`" :placeholder="defaultName" :value="valueOf(l.id, 'name')" maxlength="128" @input="set(l.id, 'name', $event.target.value)" />
            </BoField>
            <BoField v-if="withDescription" :label="t('menus.item.description', { lang: langLabel(l.code, languages) })" :for="`${idPrefix}-desc-${l.code}`">
              <textarea :id="`${idPrefix}-desc-${l.code}`" class="bo-textarea" rows="2" :data-test="`description-${l.code}`" :placeholder="defaultDescription" :value="valueOf(l.id, 'description')" maxlength="500" @input="set(l.id, 'description', $event.target.value)" />
            </BoField>
        </template>
        <span class="bo-field__hint">{{ t('menus.translations.hint', { lang: langLabel(def.code, languages) }) }}</span>
      </div>
    </div>
    </template>
  </div>
</template>
