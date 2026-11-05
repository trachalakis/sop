<script setup>
// A − / value / + stepper, clamped to [min, max]. `name` prefixes the test ids («adults» -> adults-down, adults,
// adults-up); the aria labels come from the caller, who knows what is being counted.
const props = defineProps({
  modelValue: { type: Number, required: true },
  min: { type: Number, default: 0 },
  max: { type: Number, default: 99 },
  name: { type: String, required: true },
  lessLabel: { type: String, required: true },
  moreLabel: { type: String, required: true },
})
const emit = defineEmits(['update:modelValue'])
const set = (n) => emit('update:modelValue', Math.min(props.max, Math.max(props.min, n)))
</script>

<template>
  <div class="rv-stepper rv-stepper--form">
    <button type="button" :data-testid="`${name}-down`" :aria-label="lessLabel" @click="set(modelValue - 1)">−</button>
    <span :data-testid="name">{{ modelValue }}</span>
    <button type="button" :data-testid="`${name}-up`" :aria-label="moreLabel" @click="set(modelValue + 1)">+</button>
  </div>
</template>
