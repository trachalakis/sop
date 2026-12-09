import { ref, computed, watch } from 'vue'
import { api } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'
import { indexMenu } from '../../lib/orderLines.js'
import { newClientKey } from '../../lib/clientKey.js'
import * as C from './cart.js'
import { loadCart, saveCart, forgetCart, withClientKey } from './cartStore.js'
import { useStaffPrint } from './useStaffPrint.js'

export const DATA_URL = '/users-app/api/orders'

const PAYLOAD_KEYS = ['serverNow', 'user', 'menu', 'printers', 'thisMonth', 'months', 'allTime']

/**
 * State and the send of My orders. `props` is `GET /users-app/api/orders`'s own payload (the page action embeds it),
 * so first paint and the first re-read cannot disagree; every successful send answers the same payload (+ `order`).
 *
 * **The send is idempotent.** The cart carries a `clientKey` from its first line; the key and the cart are kept in
 * sessionStorage. A send that gets NO answer (network, 5xx) keeps both, marks the cart "in doubt" and locks editing:
 * the only way on is the retry, which replays the same key — the server answers the order it already made, if it did.
 * A 422 keeps cart and key and puts each `lines.<i>` sentence on its line; a 409 `conflict` (the key is someone else's)
 * takes a new key. Nothing here throws, and nothing reads the phone's clock.
 */
export function useStaffOrders(props) {
  const data = ref(Object.fromEntries(PAYLOAD_KEYS.map((k) => [k, props[k]])))
  const index = computed(() => indexMenu(data.value.menu))

  const cart = ref(loadCart(data.value.menu))
  watch(cart, (c) => saveCart(c), { deep: true })

  const sending = ref(false)
  const inDoubt = computed(() => Boolean(cart.value.inDoubt))
  const locked = computed(() => sending.value || inDoubt.value)
  /** line key → the server's sentence for it (422). */
  const lineErrors = ref({})

  /** 'menu' | 'sent' — the Order tab's two views. */
  const view = ref('menu')
  const sent = ref(null) // the answer's order
  const printState = ref(null) // { pending, queued, failed }
  const printer = useStaffPrint()

  const toast = ref(null)
  let toastTimer = null
  function showToast(text, tone = 'error', ms = 6000) {
    toast.value = { text, tone }
    clearTimeout(toastTimer)
    toastTimer = setTimeout(() => { toast.value = null }, ms)
  }

  const count = computed(() => C.count(cart.value))
  const total = computed(() => C.total(cart.value, index.value))
  const summary = computed(() => C.summary(cart.value, index.value))

  function edit(next) {
    if (locked.value) return
    cart.value = withClientKey(next)
  }
  function dropError(key) {
    if (key in lineErrors.value) {
      const { [key]: _, ...rest } = lineErrors.value
      lineErrors.value = rest
    }
  }

  const add = (item) => edit(C.addPlain(cart.value, item))
  function less(item) {
    const line = C.plainLineOf(cart.value, item)
    if (line) dropError(line.key)
    edit(C.removePlain(cart.value, item))
  }
  const addConfigured = (item, value) => edit(C.addConfigured(cart.value, { item, ...value }))
  function updateLine(key, patch) {
    dropError(key)
    edit(C.updateLine(cart.value, key, patch))
  }
  function removeLine(key) {
    dropError(key)
    edit(C.removeLine(cart.value, key))
  }
  function clearCart() {
    if (locked.value) return
    lineErrors.value = {}
    cart.value = C.clear()
  }
  function setNote(text) {
    if (locked.value) return
    cart.value = { ...cart.value, note: String(text ?? '') }
  }

  function apply(payload) {
    token++
    data.value = Object.fromEntries(PAYLOAD_KEYS.map((k) => [k, payload[k]]))
  }

  /** The newest read or applied answer; an older read arriving late is dropped. */
  let token = 0
  async function reload() {
    const mine = ++token
    try {
      const payload = await api.get(DATA_URL)
      if (mine !== token) return
      apply(payload)
      if (!cart.value.inDoubt) cart.value = C.pruneToMenu(cart.value, index.value)
    } catch {
      // a failed refresh leaves what is on screen
    }
  }

  async function send() {
    if (sending.value || !count.value) return
    let current = withClientKey(cart.value)
    if (current !== cart.value) cart.value = current
    const keys = current.lines.map((l) => l.key)
    sending.value = true
    lineErrors.value = {}
    try {
      const answer = await api.post(DATA_URL, C.toBody(current))
      apply(answer)
      cart.value = C.emptyCart()
      forgetCart()
      sent.value = answer.order
      view.value = 'sent'
      printState.value = { pending: true, queued: 0, failed: 0 }
      const out = await printer.printOrder(answer.order, data.value.printers, (data.value.user && data.value.user.name) || '')
      printState.value = { pending: false, ...out }
    } catch (e) {
      const status = e && e.status
      if (status === 422) {
        cart.value = { ...cart.value, inDoubt: false }
        const errors = {}
        const other = []
        for (const [field, message] of Object.entries(e.fields || {})) {
          const m = /^lines\.(\d+)$/.exec(field)
          if (m && keys[Number(m[1])]) errors[keys[Number(m[1])]] = message
          else other.push(message)
        }
        lineErrors.value = errors
        showToast(other.length ? other.join(' · ') : Object.keys(errors).length ? t('staffOrders.toast.fixLines') : e.message)
      } else if (status === 409 && e.code === 'conflict') {
        cart.value = { ...cart.value, clientKey: newClientKey(), inDoubt: false }
        showToast(t('staffOrders.toast.conflict'))
      } else if (status === 0 || status >= 500 || status === undefined) {
        cart.value = { ...cart.value, inDoubt: true }
      } else if (status !== 401) {
        cart.value = { ...cart.value, inDoubt: false }
        showToast((e && e.message) || t('common.error.generic'))
      }
    } finally {
      sending.value = false
    }
  }

  function backToMenu() {
    view.value = 'menu'
    sent.value = null
    printState.value = null
  }

  const onVisible = () => {
    if (typeof document !== 'undefined' && document.visibilityState === 'visible') reload()
  }
  function start() {
    stop()
    document.addEventListener('visibilitychange', onVisible)
  }
  function stop() {
    document.removeEventListener('visibilitychange', onVisible)
    clearTimeout(toastTimer)
  }

  return {
    data, index, cart, sending, inDoubt, locked, lineErrors, view, sent, printState,
    failures: printer.failures, dismiss: printer.dismiss, toast,
    count, total, summary,
    add, less, addConfigured, updateLine, removeLine, clearCart, setNote, send, reload, backToMenu, start, stop,
  }
}
