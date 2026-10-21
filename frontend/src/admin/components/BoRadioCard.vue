<script setup>
defineProps({ options: { type: Array, required: true }, modelValue: { type: [String, Number], default: null }, name: { type: String, required: true } })
const emit = defineEmits(['update:modelValue'])
</script>

<template>
  <div role="radiogroup" class="bo-stack" style="gap: 6px">
    <button v-for="option in options" :key="option.id" type="button" role="radio" class="bo-radio-card" :class="{ 'is-on': option.id === modelValue }" :aria-checked="option.id === modelValue ? 'true' : 'false'" :name="name" @click="emit('update:modelValue', option.id)">
      <span class="bo-radio-card__dot" />
      <span class="bo-radio-card__text">
        <span class="bo-radio-card__title">{{ option.title }}</span>
        <span v-if="option.description" class="bo-radio-card__desc">{{ option.description }}</span>
      </span>
    </button>
  </div>
</template>
