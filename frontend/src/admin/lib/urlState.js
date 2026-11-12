import { ref, watch } from 'vue'

/** Mirrors each named ref to a query-string parameter via history.replaceState. */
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
      // replaceState fires no event; tell the shell so the sidebar can re-highlight the selected menu.
      window.dispatchEvent(new Event('bo:urlchange'))
    })
  }
  return state
}
