<script setup>
import { BoSegmented, BoEmpty, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { newGroup, newChoice } from './menus.js'

const MAX = 10

const props = defineProps({ modelValue: { type: Array, required: true }, title: { type: String, required: true } })
const emit = defineEmits(['update:modelValue'])

const kindOptions = [{ id: 'required', label: t('menus.groups.required') }, { id: 'optional', label: t('menus.groups.optional') }]

function update(groups) { emit('update:modelValue', groups) }
function addGroup() { update([...props.modelValue, newGroup()]) }
function removeGroup(key) { update(props.modelValue.filter((g) => g.key !== key)) }
function patchGroup(key, patch) { update(props.modelValue.map((g) => (g.key === key ? { ...g, ...patch } : g))) }
function step(key, delta) {
  const group = props.modelValue.find((g) => g.key === key)
  patchGroup(key, { maxChoices: Math.min(MAX, Math.max(1, (Number(group.maxChoices) || 1) + delta)) })
}
function addChoice(key) {
  const group = props.modelValue.find((g) => g.key === key)
  patchGroup(key, { choices: [...group.choices, newChoice()] })
}
function removeChoice(key, choiceKey) {
  const group = props.modelValue.find((g) => g.key === key)
  if (group.choices.length <= 1) return
  patchGroup(key, { choices: group.choices.filter((c) => c.key !== choiceKey) })
}
function patchChoice(key, choiceKey, patch) {
  const group = props.modelValue.find((g) => g.key === key)
  patchGroup(key, { choices: group.choices.map((c) => (c.key === choiceKey ? { ...c, ...patch } : c)) })
}
</script>

<template>
  <section class="bo-stack" style="gap: 10px" data-test="groups">
    <div class="bo-card__title"><span>{{ title }}</span></div>
    <BoEmpty v-if="modelValue.length === 0" dashed>{{ t('menus.groups.empty') }}</BoEmpty>
    <div v-for="g in modelValue" :key="g.key" class="bo-group-card" data-test="group">
      <div class="bo-group-card__row">
        <input class="bo-input" data-test="group-title" :placeholder="t('menus.groups.titlePlaceholder')" :value="g.title" maxlength="128" @input="patchGroup(g.key, { title: $event.target.value })" />
        <button type="button" class="bo-btn bo-btn--ghost bo-btn--icon" data-test="group-remove" :aria-label="t('menus.groups.remove')" @click="removeGroup(g.key)"><BoIcon name="trash" /></button>
      </div>
      <div class="bo-group-card__row">
        <BoSegmented :options="kindOptions" :model-value="g.isRequired ? 'required' : 'optional'" @update:model-value="patchGroup(g.key, { isRequired: $event === 'required' })" />
        <span class="bo-muted" style="font-size: 13px">{{ g.isRequired ? t('menus.groups.mustPick') : t('menus.groups.upTo') }}</span>
        <span class="bo-stepper">
          <button type="button" class="bo-stepper__btn" data-test="step-down" :disabled="g.maxChoices <= 1" :aria-label="t('menus.groups.fewer')" @click="step(g.key, -1)">−</button>
          <span class="bo-stepper__value" data-test="max">{{ g.maxChoices }}</span>
          <button type="button" class="bo-stepper__btn" data-test="step-up" :disabled="g.maxChoices >= MAX" :aria-label="t('menus.groups.more')" @click="step(g.key, 1)">+</button>
        </span>
      </div>
      <div v-for="c in g.choices" :key="c.key" class="bo-group-card__choice" data-test="choice">
        <input class="bo-input" data-test="choice-name" :placeholder="t('menus.groups.choicePlaceholder')" :value="c.name" maxlength="128" @input="patchChoice(g.key, c.key, { name: $event.target.value })" />
        <span class="bo-group-card__price">{{ t('menus.groups.pricePrefix') }}<input class="bo-input" data-test="choice-price" inputmode="decimal" placeholder="0,00" :value="c.price" @input="patchChoice(g.key, c.key, { price: $event.target.value })" /></span>
        <button type="button" class="bo-btn bo-btn--ghost bo-btn--icon" data-test="choice-remove" :disabled="g.choices.length <= 1" :aria-label="t('menus.groups.removeChoice')" @click="removeChoice(g.key, c.key)"><BoIcon name="close" :size="16" /></button>
      </div>
      <button type="button" class="bo-btn bo-btn--ghost bo-btn--sm" data-test="add-choice" @click="addChoice(g.key)"><BoIcon name="plus" :size="14" />{{ t('menus.groups.addChoice') }}</button>
    </div>
    <button type="button" class="bo-btn bo-btn--dashed" data-test="add-group" @click="addGroup"><BoIcon name="plus" :size="16" />{{ t('menus.groups.add') }}</button>
  </section>
</template>
