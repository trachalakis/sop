import { ref, onMounted, onBeforeUnmount } from 'vue'

/** One breakpoint, two layouts: the phone below it, the tablet rail + grid at and above it (same 900px as the other apps). */
export const WIDE_QUERY = '(min-width: 900px)'

/** `wide` follows the media query live; where there is no `matchMedia` the phone layout is the answer. */
export function useBreakpoint(query = WIDE_QUERY) {
  const mql = typeof window !== 'undefined' && typeof window.matchMedia === 'function' ? window.matchMedia(query) : null
  const wide = ref(Boolean(mql && mql.matches))
  const update = () => { wide.value = Boolean(mql && mql.matches) }
  onMounted(() => mql && mql.addEventListener('change', update))
  onBeforeUnmount(() => mql && mql.removeEventListener('change', update))
  return { wide }
}
