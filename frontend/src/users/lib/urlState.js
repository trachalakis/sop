import { ref, watch } from 'vue'

/** Mirrors each named ref to a query-string parameter via history.replaceState (copied from admin/lib/urlState.js). */
export function useUrlState(keys) {
  const params = new URLSearchParams(window.location.search)
  const state = {}
  for (const key of keys) {
    state[key] = ref(params.get(key))
    watch(state[key], (value) => {
      const next = new URLSearchParams(window.location.search)
      if (value === null || value === undefined || value === '') next.delete(key)
      else next.set(key, String(value))
      const qs = next.toString()
      window.history.replaceState(null, '', `${window.location.pathname}${qs ? `?${qs}` : ''}`)
    })
  }
  return state
}
