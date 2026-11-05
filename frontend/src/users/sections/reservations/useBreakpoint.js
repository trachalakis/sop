import { ref, onMounted, onBeforeUnmount } from 'vue'

/** One breakpoint, two layouts: the phone below it, the tablet / PC timeline at and above it (same 900px as Shopping). */
export const WIDE_QUERY = '(min-width: 900px)'

/**
 * `wide` follows the media query live (a tablet turned on its side switches without a reload). Where there is no
 * `matchMedia` to ask, the phone layout is the answer: it is the one that works everywhere.
 */
export function useBreakpoint(query = WIDE_QUERY) {
  const mql = typeof window !== 'undefined' && typeof window.matchMedia === 'function' ? window.matchMedia(query) : null
  const wide = ref(Boolean(mql && mql.matches))
  const update = () => { wide.value = Boolean(mql && mql.matches) }
  onMounted(() => mql && mql.addEventListener('change', update))
  onBeforeUnmount(() => mql && mql.removeEventListener('change', update))
  return { wide }
}
