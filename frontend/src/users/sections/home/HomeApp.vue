<script setup>
import { computed, onBeforeUnmount, onMounted } from 'vue'
import HomeShiftCard from './HomeShiftCard.vue'
import AppLauncher from './AppLauncher.vue'
import { useHome } from './useHome.js'
import { t } from '../../lib/i18n.js'
import { longDayOf, timeOf } from '../../lib/format.js'
import './home.css'

const props = defineProps({
  user: { type: Object, default: () => ({ name: '' }) },
  shift: { type: Object, default: null },
  minutesToday: { type: Number, default: 0 },
  apps: { type: Array, default: () => [] },
  serverNow: { type: String, required: true },
})

const h = useHome(props)
onMounted(h.start)
onBeforeUnmount(h.stop)

// The server's Athens hour, never the phone's: morning until noon, evening after.
const greeting = computed(() => t(Number(timeOf(h.serverNow.value).slice(0, 2)) < 12 ? 'home.greeting.morning' : 'home.greeting.evening', { name: h.user.value.name }))
const dateLine = computed(() => longDayOf(h.serverNow.value))
</script>

<template>
  <div class="hm-app">
    <header class="hm-top">
      <div class="hm-top__text">
        <span class="hm-top__line" data-testid="date">{{ dateLine }}</span>
        <h1 data-testid="greeting">{{ greeting }}</h1>
      </div>
      <a class="hm-top__signout" href="/logout" data-testid="sign-out">{{ t('home.signOut') }}</a>
    </header>

    <div class="hm-body">
      <HomeShiftCard
        :state="h.cardState.value"
        :shift="h.shift.value"
        :minutes-today="h.minutesToday.value"
        :server-now="h.serverNow.value"
        :busy="h.busy.value"
        @toggle="h.toggle"
      />
      <div v-if="h.toast.value" class="hm-toast" :class="`hm-toast--${h.toast.value.tone}`" role="status" data-testid="toast">{{ h.toast.value.text }}</div>

      <section v-if="h.apps.value.length" class="hm-apps" data-testid="launcher" :aria-label="t('home.apps')">
        <span class="hm-heading">{{ t('home.apps') }}</span>
        <AppLauncher :apps="h.apps.value" />
      </section>
    </div>
  </div>
</template>
