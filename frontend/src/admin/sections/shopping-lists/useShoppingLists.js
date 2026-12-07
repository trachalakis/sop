import { ref, computed } from 'vue'
import { api } from '../../lib/api.js'
import { errorMessage } from '../../lib/errors.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { BASE } from './shoppingLists.js'

/**
 * State of the back-office Shopping Lists page (read-only). `props` is the `GET /admin/api/shopping-lists` payload the
 * page rendered with (offset 0, newest-first). The URL holds `?list=<id>`; a row click opens the per-list detail
 * drawer, fetched by id. "Show more" appends the next offset page. There are no writes — dates come from the payload,
 * so there is no client clock.
 */
export function useShoppingLists(props) {
  const total = ref(props.total || 0)
  const limit = ref(props.limit || 0)
  const rows = ref(Array.isArray(props.rows) ? [...props.rows] : [])
  const url = useUrlState(['list'])
  const { show } = useToast()
  const loading = ref(false)
  const failed = ref(false)
  const detail = ref(null)
  const detailLoading = ref(false)

  let seq = 0
  let detailSeq = 0

  const listId = computed(() => (/^\d+$/.test(url.list.value || '') ? url.list.value : null))
  const hasMore = computed(() => rows.value.length < (total.value || 0))

  async function showMore() {
    if (loading.value || !hasMore.value) return
    const mine = ++seq
    loading.value = true
    try {
      const answer = await api.get(`${BASE}?offset=${rows.value.length}`)
      if (mine !== seq) return
      total.value = answer.total || 0
      limit.value = answer.limit || limit.value
      rows.value = [...rows.value, ...(answer.rows || [])]
      failed.value = false
    } catch (e) {
      if (mine !== seq) return
      failed.value = true
      show(errorMessage(e))
    } finally {
      if (mine === seq) loading.value = false
    }
  }

  function closeList() {
    detailSeq++
    url.list.value = null
    detail.value = null
    detailLoading.value = false
  }

  async function loadDetail(id) {
    const mine = ++detailSeq
    detailLoading.value = true
    try {
      const answer = await api.get(`${BASE}/${id}`)
      if (mine !== detailSeq) return
      detail.value = answer
    } catch (e) {
      if (mine !== detailSeq) return
      if (e && e.status === 404) closeList()
      else show(errorMessage(e))
    } finally {
      if (mine === detailSeq) detailLoading.value = false
    }
  }

  function openList(id) {
    url.list.value = String(id)
    detail.value = null
    return loadDetail(id)
  }

  if (listId.value) loadDetail(listId.value)

  return {
    rows, total, limit, loading, failed, detail, detailLoading, listId, hasMore,
    showMore, openList, closeList,
  }
}
