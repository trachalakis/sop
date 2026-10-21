<script setup>
import { useToast } from '../lib/toast.js'
const { message } = useToast()
</script>

<template>
  <div v-if="message" class="bo-toast" role="status" aria-live="polite">{{ message }}</div>
</template>
