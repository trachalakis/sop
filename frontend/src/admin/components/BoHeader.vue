<script setup>
defineProps({ title: { type: String, required: true }, summary: { type: String, default: '' } })
</script>

<template>
  <header class="bo-header">
    <div class="bo-header__row">
      <div class="bo-header__titles">
        <h1 class="bo-header__title">{{ title }}</h1>
        <span v-if="summary" class="bo-header__summary">{{ summary }}</span>
      </div>
      <div v-if="$slots.actions" class="bo-header__actions"><slot name="actions" /></div>
    </div>
    <div v-if="$slots.below" class="bo-header__row bo-header__row--tabs"><slot name="below" /></div>
  </header>
</template>
