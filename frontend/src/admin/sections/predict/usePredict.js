import { ref, computed } from 'vue'
import { api } from '../../lib/api.js'
import { errorMessage } from '../../lib/errors.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { BASE, DAY } from './predict.js'

const FIELDS = ['serverNow', 'today', 'date', 'dateLabel', 'isPast', 'staleDays', 'week', 'prevWeek', 'nextWeek', 'day', 'accuracy', 'excluded']

function payloadOf(source) {
  const out = {}
  for (const key of FIELDS) out[key] = source && source[key] !== undefined ? source[key] : null
  return out
}

/**
 * State of the Forecast page. `props` is the `GET /admin/api/predict` payload the page rendered with. The URL holds
 * `?date=` (today = the empty key); the server decides what a garbled date opens, and the answer is read back. No poll
 * and no client clock: "today" and every label come from the payload.
 *
 * A request token (`seq`) is bumped by every read and every write, so only the latest answer lands. The two exclusion
 * writes apply the full payload they answer; a refusal (422/404) is returned as `{ok:false, message}` for the page to
 * show inline, never thrown.
 */
export function usePredict(props) {
  const data = ref(payloadOf(props))
  const url = useUrlState(['date'])
  const { show } = useToast()
  const loading = ref(false)
  const busy = ref(false)
  let seq = 0

  const selectedCell = computed(() => (data.value.week || []).find((c) => c.day === data.value.date) || null)
  const excludedRow = computed(() => (data.value.excluded || []).find((e) => e.day === data.value.date) || null)
  const isExcluded = computed(() => Boolean(excludedRow.value || (selectedCell.value && selectedCell.value.excluded)))

  /** Makes the URL say what the answer is for. Today is the empty key. */
  function adopt() {
    const d = data.value
    if (!d.date) return
    url.date.value = d.date === d.today ? null : d.date
  }

  function apply(answer) {
    data.value = payloadOf(answer)
    adopt()
  }

  async function go(date) {
    const mine = ++seq
    const asked = DAY.test(date || '') ? date : null
    url.date.value = asked && asked !== data.value.today ? asked : null
    loading.value = true
    try {
      const answer = await api.get(asked ? `${BASE}?date=${asked}` : BASE)
      if (mine !== seq) return
      apply(answer)
    } catch (e) {
      if (mine !== seq) return
      show(errorMessage(e))
    } finally {
      if (mine === seq) loading.value = false
    }
  }

  async function write(method, body) {
    const day = data.value.date
    const target = `${BASE}/excluded/${day}?date=${day}`
    const mine = ++seq
    busy.value = true
    loading.value = false
    try {
      const answer = method === 'put' ? await api.put(target, body) : await api.delete(target)
      if (mine === seq) apply(answer)
      return { ok: true }
    } catch (e) {
      return { ok: false, status: e && e.status, message: e && e.message ? e.message : errorMessage(e) }
    } finally {
      busy.value = false
    }
  }

  const exclude = (note) => write('put', { note: typeof note === 'string' && note.trim() !== '' ? note.trim() : null })
  const include = () => write('delete')

  adopt()

  return { data, loading, busy, selectedCell, excludedRow, isExcluded, go, exclude, include, reload: () => go(data.value.date) }
}
