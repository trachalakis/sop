<script setup>
defineProps({ dashed: { type: Boolean, default: false } })
</script>

<template>
  <div class="bo-empty" :class="{ 'bo-card bo-card--dashed': dashed }"><slot /></div>
</template>
