<script setup>
import { computed } from 'vue'
const props = defineProps({ tone: { type: String, default: 'default' }, filter: { type: Boolean, default: false } })
const emit = defineEmits(['click'])
const classes = computed(() => ['bo-chip', props.filter ? 'bo-chip--filter' : '', props.tone !== 'default' ? `bo-chip--${props.tone}` : ''])
</script>

<template>
  <button v-if="filter" type="button" :class="classes" :aria-pressed="tone === 'on' ? 'true' : 'false'" @click="emit('click')"><slot /></button>
  <span v-else :class="classes"><slot /></span>
</template>
