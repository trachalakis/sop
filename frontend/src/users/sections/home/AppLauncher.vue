<script setup>
// The app launcher (design/0b - Employee home): a two-column grid of the apps the server says this person may open.
// It renders exactly `apps` — no hard-coded extras, no dimmed or locked tile for an app they cannot open.
defineProps({
  apps: { type: Array, default: () => [] },
})

// One icon per key (24-unit strokes, as the design draws them); a key the design does not know gets the plain square.
const ICONS = {
  orders: 'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h7v7h-7z',
  takeaway: 'M6 8h12l-1 12H7zM9 8V6.5a3 3 0 0 1 6 0V8M9 12h6',
  reservations: 'M5 5h14a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2zM3 10h18M8 3v4M16 3v4',
  hours: 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM12 7v5l3 2',
  staff: 'M5 8h14l-1.2 12H6.2zM9 8V6a3 3 0 0 1 6 0v2',
  shopping: 'M3 4h2l2.5 11h11L21 7H6M9 17.5a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3zM17 17.5a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3z',
  office: 'M12 9a3 3 0 1 0 0 6 3 3 0 0 0 0-6zM12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.1 2.1M17 17l2.1 2.1M4.9 19.1L7 17M17 7l2.1-2.1',
}
const FALLBACK = 'M5 5h14v14H5z'
const iconPath = (key) => ICONS[key] || FALLBACK
</script>

<template>
  <div class="hm-launcher">
    <a v-for="app in apps" :key="app.key" class="hm-tile" :class="{ 'hm-tile--office': app.key === 'office' }" :href="app.href" :data-app="app.key">
      <span class="hm-tile__icon">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="iconPath(app.key)"/></svg>
      </span>
      <span class="hm-tile__name">{{ app.label }}</span>
    </a>
  </div>
</template>
