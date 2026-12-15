import { ref, computed } from 'vue'
import { api } from '../../lib/api.js'
import { errorMessage } from '../../lib/errors.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { BASE, DAY } from './shoppingLists.js'

const FIELDS = ['serverNow', 'date', 'dateLabel', 'today', 'minDate', 'maxDate', 'list']

function payloadOf(source) {
  const out = {}
  for (const key of FIELDS) out[key] = source[key] === undefined ? null : source[key]
  return out
}

/**
 * State of the back-office Shopping Lists page (read-only): ONE day's list. `props` is the
 * `GET /admin/api/shopping-lists` payload the page rendered with. The URL holds `?date=`, today being the empty key;
 * the server decides what an unusable day opens (it clamps into `[minDate, maxDate]`) and the answer is read back.
 * There are no writes and no client clock: "today" and day arithmetic come from the payload's day keys.
 */
export function useShoppingLists(props) {
  const data = ref(payloadOf(props))
  const url = useUrlState(['date'])
  const { show } = useToast()
  const loading = ref(false)
  const failed = ref(false)

  let seq = 0

  const isToday = computed(() => !!data.value.date && data.value.date === data.value.today)

  /** Makes the URL say what the answer is for. Today is the empty key. */
  function adopt() {
    const d = data.value
    if (!d.date) return
    url.date.value = d.date === d.today ? null : d.date
  }

  async function load(day) {
    const mine = ++seq
    loading.value = true
    try {
      // Today is asked with no `date`, so a page left open past midnight follows the server's today.
      const answer = await api.get(day && DAY.test(day) && day !== data.value.today ? `${BASE}?date=${day}` : BASE)
      if (mine !== seq) return
      data.value = payloadOf(answer)
      failed.value = false
      adopt()
    } catch (e) {
      if (mine !== seq) return
      failed.value = true
      show(errorMessage(e))
    } finally {
      if (mine === seq) loading.value = false
    }
  }

  function setDay(day) {
    if (!DAY.test(day || '') || day === data.value.date) return Promise.resolve()
    return load(day)
  }

  adopt()

  return { data, loading, failed, isToday, setDay }
}
