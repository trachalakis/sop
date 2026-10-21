import { ref } from 'vue'

const message = ref('')
let timer = null

/** One toast for the whole app; the last message wins. */
export function useToast() {
  function show(text, ms = 4000) {
    message.value = text
    clearTimeout(timer)
    timer = setTimeout(() => { message.value = '' }, ms)
  }
  return { message, show }
}
