import { ref, computed } from 'vue'
import { api } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'
import { useUrlState } from '../../lib/urlState.js'

const BASE = '/shopping-lists-app/api'
export const TABS = ['list', 'supplies', 'suppliers']
/** The pause after the last edit before the whole list is saved. */
export const SAVE_DELAY_MS = 600

const round2 = (n) => Math.round(n * 100) / 100
const round3 = (n) => Math.round(n * 1000) / 1000
const nameKey = (s) => String(s).toLowerCase()

function errorText(e) {
  if (!e) return t('common.error.generic')
  if (e.code === 'network') return t('common.error.network')
  return (typeof e.message === 'string' && e.message !== '' ? e.message : '') || t('common.error.generic')
}

/**
 * State, the draft and the one write for the Shopping Lists app. `props` is `GET /shopping-lists-app/api/data`'s own
 * payload (`ShoppingApp` embeds it), so first paint and the first read cannot disagree.
 *
 * **The day comes from the server.** `activeDate`, `relative` ("today" / "tomorrow") and `serverNow` are the payload's:
 * nothing here asks the browser what day it is (the list rolls over at 12:00 Athens, and a phone's clock is the thing
 * a kitchen phone gets wrong). The save carries the `activeDate` the screen was drawn from, so the server can refuse a
 * stale day with a 409 instead of writing yesterday's edits onto today's list.
 *
 * **The draft is the whole list.** `entries` (supply id + quantity, in the order they were added) and `note` are
 * edited locally and drawn at once; every edit (re)starts one debounce timer, and when it fires the WHOLE list is
 * sent. The answer is the refreshed payload and is applied, unless the person has edited since the request left —
 * their newer draft wins, and it is saved by the timer that edit started.
 *
 * **What the draft does not filter.** A supply deactivated after it was added is in the saved list's groups but not in
 * the (active-only) catalogue; it stays on screen and is echoed back on every save (the server drops it then, and the
 * next answer no longer lists it). Entries are never checked against the catalogue.
 */
export function useShopping(props) {
  // ── the payload ──────────────────────────────────────────────────────────────────────────────────────────────
  const payload = ref({ ...props })
  const activeDate = computed(() => payload.value.activeDate)
  const dateLabel = computed(() => payload.value.dateLabel)
  const relative = computed(() => payload.value.relative)
  const serverNow = computed(() => payload.value.serverNow)
  const catalogue = computed(() => payload.value.catalogue || [])
  const suppliers = computed(() => payload.value.suppliers || [])
  const printers = computed(() => payload.value.printers || [])

  // ── the draft ────────────────────────────────────────────────────────────────────────────────────────────────
  const entries = ref([])
  const note = ref('')
  /** Bumped by every edit, so an answer can tell whether the draft moved while its request was out. */
  let version = 0

  function adopt(list) {
    entries.value = (list?.entries || []).map((e) => ({ supplyId: e.supplyId, quantity: e.quantity }))
    note.value = list?.note || ''
  }
  adopt(props.list)

  /** supply id -> how it is drawn: the catalogue's current word, else what the saved groups say (deactivated supplies). */
  const known = computed(() => {
    const map = new Map()
    for (const g of payload.value.groups || []) {
      for (const it of g.items) {
        map.set(it.supplyId, { name: it.name, note: it.note, unit: it.unit, lastPrice: it.lastPrice, supplierId: g.supplierId, supplierName: g.supplierName })
      }
    }
    for (const cat of catalogue.value) {
      for (const s of cat.supplies) {
        map.set(s.id, { name: s.name, note: s.note, unit: s.unit, lastPrice: s.lastPrice, supplierId: s.preferredSupplierId ?? null, supplierName: s.preferredSupplierName ?? null })
      }
    }
    return map
  })

  /** supplier id (or 'none') -> the server's delivery hint for the active date; only suppliers already in the saved groups have one. */
  const deliveries = computed(() => {
    const map = new Map()
    for (const g of payload.value.groups || []) map.set(g.supplierId ?? 'none', g.delivery)
    return map
  })

  /** supply id -> quantity, for the pick panel. */
  const quantities = computed(() => Object.fromEntries(entries.value.map((e) => [e.supplyId, e.quantity])))

  /**
   * The list as the screen draws it: the draft grouped by preferred supplier, named suppliers by name and "No supplier"
   * last, items by name. It is the server's grouping rule applied to the draft so an edit shows at once; a supplier
   * the saved groups do not know yet has no delivery hint (`unknown`, empty) until the save's answer brings one.
   */
  const groups = computed(() => {
    const buckets = new Map()
    for (const e of entries.value) {
      const info = known.value.get(e.supplyId)
      if (!info) continue
      const key = info.supplierId ?? 'none'
      if (!buckets.has(key)) buckets.set(key, { supplierId: info.supplierId ?? null, supplierName: info.supplierId == null ? t('shopping.noSupplier') : info.supplierName, items: [] })
      buckets.get(key).items.push({
        supplyId: e.supplyId,
        name: info.name,
        note: info.note || '',
        unit: info.unit,
        quantity: e.quantity,
        lastPrice: info.lastPrice,
        lineEstimate: round2((info.lastPrice || 0) * e.quantity),
      })
    }
    return [...buckets.values()]
      .map((b) => {
        const items = b.items.sort((x, y) => (nameKey(x.name) < nameKey(y.name) ? -1 : nameKey(x.name) > nameKey(y.name) ? 1 : 0))
        const key = b.supplierId ?? 'none'
        return {
          ...b,
          items,
          delivery: b.supplierId == null ? { kind: 'none', text: '' } : deliveries.value.get(key) || { kind: 'unknown', text: '' },
          count: items.length,
          estimate: round2(items.reduce((sum, i) => sum + i.lineEstimate, 0)),
        }
      })
      .sort((a, b) => {
        if ((a.supplierId === null) !== (b.supplierId === null)) return a.supplierId === null ? 1 : -1
        return nameKey(a.supplierName) < nameKey(b.supplierName) ? -1 : nameKey(a.supplierName) > nameKey(b.supplierName) ? 1 : 0
      })
  })
  const itemCount = computed(() => entries.value.length)
  const supplierCount = computed(() => groups.value.length)
  const estimateTotal = computed(() => round2(groups.value.reduce((sum, g) => sum + g.estimate, 0)))

  // ── editing ──────────────────────────────────────────────────────────────────────────────────────────────────
  /**
   * Set a supply's quantity. At or below zero the item is removed; a fraction is kept (to three decimals, what the
   * server keeps); anything that is not a number is ignored.
   */
  function setQuantity(supplyId, quantity) {
    const n = typeof quantity === 'number' ? quantity : Number.NaN
    if (!Number.isFinite(n)) return
    const q = round3(n)
    const at = entries.value.findIndex((e) => e.supplyId === supplyId)
    if (q <= 0) {
      if (at === -1) return
      entries.value = entries.value.filter((e) => e.supplyId !== supplyId)
    } else if (at === -1) {
      entries.value = [...entries.value, { supplyId, quantity: q }]
    } else {
      entries.value = entries.value.map((e) => (e.supplyId === supplyId ? { supplyId, quantity: q } : e))
    }
    edited()
  }
  const removeSupply = (supplyId) => setQuantity(supplyId, 0)
  function setNote(text) {
    note.value = String(text ?? '')
    edited()
  }

  // ── the toast ────────────────────────────────────────────────────────────────────────────────────────────────
  /** `{text, tone}` or null; one at a time, the last wins. */
  const toast = ref(null)
  let toastTimer = null
  function showToast(text, tone = 'ok', ms = 7000) {
    toast.value = { text, tone }
    clearTimeout(toastTimer)
    toastTimer = setTimeout(() => { toast.value = null }, ms)
  }

  // ── the save ─────────────────────────────────────────────────────────────────────────────────────────────────
  /** '' idle (nothing unsaved) · 'pending' (edited, waiting) · 'saving' · 'saved' · 'error'. Shown by the header. */
  const saveState = ref('idle')
  let timer = null
  let saving = false
  let again = false

  const dirty = () => timer !== null || saving || again

  function edited() {
    version++
    saveState.value = 'pending'
    clearTimeout(timer)
    timer = setTimeout(save, SAVE_DELAY_MS)
  }

  /** Take a payload as the truth. `keepDraft` leaves the entries and the note alone (the person has typed since). */
  function apply(next, { keepDraft = false } = {}) {
    payload.value = next
    if (!keepDraft) adopt(next.list)
  }

  /** The save in progress (and any chained one), so a caller that must have the list stored can wait for it. */
  let running = null
  /** Bumped by every 409 rollover: a save that rolled the list onto another day did not store THIS draft. */
  let rollovers = 0

  function save() {
    clearTimeout(timer)
    timer = null
    if (saving) { again = true; return running }
    running = run()
    return running
  }

  async function run() {
    saving = true
    saveState.value = 'saving'
    const sent = version
    const body = {
      entries: entries.value.map((e) => ({ supplyId: e.supplyId, quantity: e.quantity })),
      notes: note.value,
      date: activeDate.value,
    }
    try {
      const answer = await api.post(`${BASE}/list`, body)
      const moved = version !== sent
      apply(answer, { keepDraft: moved })
      saveState.value = moved ? 'pending' : 'saved'
    } catch (e) {
      if (e && e.status === 409) await rollover()
      else {
        saveState.value = 'error'
        showToast(errorText(e), 'error')
      }
    } finally {
      saving = false
      if (again) {
        again = false
        if (saveState.value !== 'idle') await save()
      }
    }
  }

  /** Save now (the tab is being hidden); a no-op when nothing is unsaved. */
  async function flush() {
    if (timer === null && !again) return
    await save()
  }

  /**
   * Have the list STORED before something that reads it (printing): no waiting out the debounce, joining a save that
   * is already out, and chasing an edit typed during it. Resolves true only when the server holds exactly what is on
   * screen: false when the save failed (a failed draft is retried by the next call), or when it rolled the list onto
   * another day (the person has not seen that list, so it must not be printed on their say-so).
   */
  async function saveNow() {
    const before = rollovers
    if (timer !== null || again || saveState.value === 'error') await save()
    else if (saving) await running
    return rollovers === before && !dirty() && saveState.value !== 'error'
  }

  /**
   * A 409 means the list rolled onto another day while this screen was open. The stale draft is discarded (it was
   * written for a day that is over; sending it again would be refused again), the data is re-read — which now
   * answers the NEW active day — and the person is told.
   */
  async function rollover() {
    rollovers++
    clearTimeout(timer)
    timer = null
    again = false
    try {
      const fresh = await api.get(`${BASE}/data`)
      apply(fresh)
      saveState.value = 'idle'
      showToast(t('shopping.rollover', { date: fresh.dateLabel }), 'warn')
    } catch (e) {
      saveState.value = 'error'
      showToast(errorText(e), 'error')
    }
  }

  /**
   * Re-read the list (the tab came back to the front): another device's edits arrive, and a rollover that happened
   * while the phone was in a pocket is announced. Never over unsaved edits.
   */
  async function refresh() {
    if (dirty()) return
    try {
      const fresh = await api.get(`${BASE}/data`)
      if (dirty()) return
      const dayMoved = fresh.activeDate !== activeDate.value
      apply(fresh)
      if (dayMoved) showToast(t('shopping.rollover', { date: fresh.dateLabel }), 'warn')
    } catch {
      // a failed refresh leaves what is on screen; the next save is guarded by the date anyway
    }
  }

  const onVisibility = () => {
    if (typeof document === 'undefined') return
    if (document.visibilityState === 'hidden') flush()
    else refresh()
  }
  function start() {
    document.addEventListener('visibilitychange', onVisibility)
  }
  function stop() {
    document.removeEventListener('visibilitychange', onVisibility)
    clearTimeout(toastTimer)
    clearTimeout(timer)
    timer = null
  }

  // ── the tab ──────────────────────────────────────────────────────────────────────────────────────────────────
  const { tab: tabParam } = useUrlState(['tab'])
  /** A garbled `?tab=` opens the list. */
  const tab = computed({
    get: () => (TABS.includes(tabParam.value) ? tabParam.value : 'list'),
    set: (value) => { tabParam.value = value === 'list' ? null : value },
  })

  return {
    payload, activeDate, dateLabel, relative, serverNow, catalogue, suppliers, printers,
    entries, note, quantities, groups, itemCount, supplierCount, estimateTotal,
    setQuantity, removeSupply, setNote,
    saveState, toast, showToast, flush, saveNow, refresh, start, stop,
    tab,
  }
}
