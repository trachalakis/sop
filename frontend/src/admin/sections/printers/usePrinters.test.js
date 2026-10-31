import { describe, it, expect, vi, beforeEach } from 'vitest'
import { nextTick } from 'vue'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

vi.mock('./printers.js', async (importOriginal) => {
  const real = await importOriginal()
  return { ...real, sendTestPage: vi.fn() }
})

import { api, ApiError } from '../../lib/api.js'
import { sendTestPage } from './printers.js'
import { usePrinters } from './usePrinters.js'
import { useToast } from '../../lib/toast.js'

const printer = (over = {}) => ({
  id: 1,
  name: 'Κουζίνα',
  role: 'kitchen',
  health: 'neverSeen',
  lastSeenAt: null,
  lastStatus: null,
  lastError: null,
  isActive: true,
  printerType: 'server_direct_print',
  printerAddress: '10.0.0.21',
  routeNames: ['Σαλάτες'],
  queued: { pending: 0, failed: 0, retryable: 0 },
  ...over,
})

/** Four printers, one in each health state: a fixture whose populations coincided could not count them apart. */
const fourStates = () => [
  printer({ id: 1, name: 'Κουζίνα', health: 'seen', lastSeenAt: '2026-10-30 21:00:00' }),
  printer({ id: 2, name: 'Ψητά', health: 'notSeen', lastSeenAt: '2026-10-29 10:00:00' }),
  printer({ id: 3, name: 'Μπαρ', health: 'neverSeen' }),
  printer({ id: 4, name: 'Pass', health: 'inactive', isActive: false }),
]

const payload = (printers = fourStates(), endpointKeyed = false) => ({ printers, endpointKeyed })

describe('usePrinters', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    api.get.mockReset()
    window.history.replaceState(null, '', '/admin/printers')
    useToast().show('', 1)
  })

  // P1/P2 — the four states, counted.
  it('counts the four states, and nothing else', () => {
    const { counts } = usePrinters(payload())
    expect(counts.value).toEqual({ total: 4, seen: 1, notSeen: 1, neverSeen: 1, inactive: 1 })

    // The live shape: every printer has never been heard from.
    const live = usePrinters(payload(fourStates().map((p) => ({ ...p, health: 'neverSeen' }))))
    expect(live.counts.value).toEqual({ total: 4, seen: 0, notSeen: 0, neverSeen: 4, inactive: 0 })
  })

  it('opens the drawer the url names, and nothing when it names nothing', async () => {
    window.history.replaceState(null, '', '/admin/printers?printer=3')
    const { selected, adding, select, startAdd, close } = usePrinters(payload())
    expect(selected.value.name).toBe('Μπαρ')
    expect(adding.value).toBe(false)

    select(1)
    expect(selected.value.name).toBe('Κουζίνα')
    // The url is written by a watcher, so it moves on the next tick and not in the same statement.
    await nextTick()
    expect(window.location.search).toBe('?printer=1')

    startAdd()
    expect(adding.value).toBe(true)
    expect(selected.value).toBeNull()

    close()
    expect(adding.value).toBe(false)
    await nextTick()
    expect(window.location.search).toBe('')
  })

  // P21 — every write answers the whole payload, and both keys come from it.
  it('replaces the list and the endpoint-key flag from a write\'s answer', async () => {
    const { printers, endpointKeyed, save } = usePrinters(payload([printer()], false))
    api.put.mockResolvedValue({ ...payload([printer({ name: 'Κουζίνα 2' })], true), printerId: 1, movedJobs: 0 })

    await save(1, { name: 'Κουζίνα 2' })

    expect(printers.value.map((p) => p.name)).toEqual(['Κουζίνα 2'])
    expect(endpointKeyed.value).toBe(true)
  })

  // P13's second half — decision 12.
  it('reports how many queued jobs a rename moved', async () => {
    const { save } = usePrinters(payload([printer()]))
    const { message } = useToast()
    api.put.mockResolvedValue({ ...payload([printer({ name: 'Κουζίνα 2' })]), printerId: 1, movedJobs: 12 })

    const result = await save(1, { name: 'Κουζίνα 2' })

    expect(result).toEqual({ ok: true, movedJobs: 12 })
    expect(message.value).toBe('Αποθηκεύτηκε · Κουζίνα 2 · 12 εκτυπώσεις στην ουρά μεταφέρθηκαν στο νέο όνομα')
  })

  it('says only that it saved when the rename moved nothing', async () => {
    const { save } = usePrinters(payload([printer()]))
    const { message } = useToast()
    api.put.mockResolvedValue({ ...payload([printer()]), printerId: 1, movedJobs: 0 })

    await save(1, { isActive: false })

    expect(message.value).toBe('Αποθηκεύτηκε · Κουζίνα')
  })

  it('hands a 422\'s fields back for the drawer to render, and does not toast them', async () => {
    const { save } = usePrinters(payload([printer()]))
    const { message } = useToast()
    api.put.mockRejectedValue(new ApiError(422, 'validation', 'Μη έγκυρα στοιχεία', { printerAddress: 'Δώστε τη διεύθυνση' }))

    const result = await save(1, { printerAddress: '' })

    expect(result).toEqual({ ok: false, status: 422, message: 'Μη έγκυρα στοιχεία', fields: { printerAddress: 'Δώστε τη διεύθυνση' } })
    expect(message.value).toBe('')
  })

  it('toasts a refusal no field can carry', async () => {
    const { save } = usePrinters(payload([printer()]))
    const { message } = useToast()
    api.put.mockRejectedValue(new ApiError(404, 'not_found', 'Ο εκτυπωτής δεν βρέθηκε'))

    const result = await save(1, { name: 'Κουζίνα 2' })

    expect(result.ok).toBe(false)
    expect(message.value).toBe('Ο εκτυπωτής δεν βρέθηκε')
  })

  it('creates a printer and opens the drawer on the new row', async () => {
    const { create, printers, selected } = usePrinters(payload([printer()]))
    const { message } = useToast()
    api.post.mockResolvedValue({ ...payload([printer(), printer({ id: 9, name: 'Μπαρ' })]), printerId: 9 })

    const result = await create({ name: 'Μπαρ', role: 'bar', isActive: true, printerType: 'cloud_prnt', printerAddress: '' })

    expect(api.post).toHaveBeenCalledWith('/admin/api/printers', { name: 'Μπαρ', role: 'bar', isActive: true, printerType: 'cloud_prnt', printerAddress: '' })
    expect(result.ok).toBe(true)
    expect(printers.value).toHaveLength(2)
    expect(selected.value.id).toBe(9)
    expect(message.value).toBe('Προστέθηκε · Μπαρ')
  })

  // P16 — the toast reports the response's own number of orphaned categories.
  it('reports how many categories a delete left with no printer', async () => {
    window.history.replaceState(null, '', '/admin/printers?printer=1')
    const { remove, printers, selected } = usePrinters(payload([printer(), printer({ id: 2, name: 'Μπαρ' })]))
    const { message } = useToast()
    expect(selected.value.name).toBe('Κουζίνα')
    api.delete.mockResolvedValue({ ...payload([printer({ id: 2, name: 'Μπαρ' })]), clearedRoutes: 859, orphanedCategories: 2 })

    const result = await remove(1)

    expect(result.ok).toBe(true)
    expect(printers.value.map((p) => p.id)).toEqual([2])
    expect(selected.value).toBeNull()
    expect(window.location.search).toBe('')
    // 2, not 859: a dialog that read the row count as a number of categories would claim 859 of them.
    expect(message.value).toBe('Αφαιρέθηκε · Κουζίνα · 2 κατηγορίες έμειναν χωρίς εκτυπωτή')
  })

  it('says only that it removed it when nothing was orphaned', async () => {
    const { remove } = usePrinters(payload([printer()]))
    const { message } = useToast()
    api.delete.mockResolvedValue({ ...payload([]), clearedRoutes: 0, orphanedCategories: 0 })

    await remove(1)

    expect(message.value).toBe('Αφαιρέθηκε · Κουζίνα')
  })

  // P15 — a 409 the drawer renders beside the button, never a toast the owner can miss.
  it('hands a 409 on delete back with its queue counts', async () => {
    const { remove, printers } = usePrinters(payload([printer()]))
    const { message } = useToast()
    api.delete.mockRejectedValue(new ApiError(409, 'conflict', 'Ο εκτυπωτής έχει 3 εκκρεμείς και 24 αποτυχημένες εκτυπώσεις', { pending: '3', failed: '24' }))

    const result = await remove(1)

    expect(result).toEqual({
      ok: false,
      status: 409,
      message: 'Ο εκτυπωτής έχει 3 εκκρεμείς και 24 αποτυχημένες εκτυπώσεις',
      fields: { pending: '3', failed: '24' },
    })
    expect(message.value).toBe('')
    // The printer is still there, because the server refused.
    expect(printers.value).toHaveLength(1)
  })

  // P8 — the composer's document, posted by id.
  it('queues a test page through the production composer', async () => {
    const { test, printers } = usePrinters(payload([printer()]))
    sendTestPage.mockResolvedValue({ ...payload([printer({ queued: { pending: 1, failed: 0, retryable: 0 } })]), printerId: 1, jobId: 44 })
    // Captured before the call: the answer REPLACES the row, so `printers.value[0]` afterwards is a different object.
    const before = printers.value[0]

    const result = await test(before)

    expect(sendTestPage).toHaveBeenCalledWith(before)
    expect(result).toEqual({ ok: true, jobId: 44 })
    expect(printers.value[0].queued.pending).toBe(1)
  })

  it('reports a composer failure as a refusal rather than throwing', async () => {
    const { test, printers } = usePrinters(payload([printer()]))
    sendTestPage.mockRejectedValue(new Error('no canvas'))

    const result = await test(printers.value[0])

    expect(result.ok).toBe(false)
    expect(result.message).toBe('Δεν ήταν δυνατή η σύνθεση της σελίδας δοκιμής σε αυτό το πρόγραμμα περιήγησης.')
  })

  // P12 — the numbers the card reports come straight off the response.
  it('passes the requeued and discarded counts through', async () => {
    const { retry, discard, printers } = usePrinters(payload([printer({ queued: { pending: 0, failed: 4, retryable: 1 } })]))

    api.post.mockResolvedValueOnce({ ...payload([printer({ queued: { pending: 1, failed: 3, retryable: 0 } })]), printerId: 1, requeued: 1 })
    expect(await retry(printers.value[0])).toEqual({ ok: true, requeued: 1 })
    // retryable is now 0 because the job is pending: that is not "nothing was retryable".
    expect(printers.value[0].queued).toEqual({ pending: 1, failed: 3, retryable: 0 })

    api.post.mockResolvedValueOnce({ ...payload([printer({ queued: { pending: 1, failed: 0, retryable: 0 } })]), printerId: 1, discarded: 3 })
    expect(await discard(printers.value[0])).toEqual({ ok: true, discarded: 3 })
  })

  // P22 — the request token.
  it('ignores a slow read that a newer one has already overtaken', async () => {
    const { printers, reload, loading } = usePrinters(payload([printer()]))
    let settleSlow
    api.get.mockReturnValueOnce(new Promise((resolve) => { settleSlow = () => resolve(payload([printer({ name: 'ΠΑΛΙΟ' })])) }))
    api.get.mockResolvedValueOnce(payload([printer({ name: 'ΝΕΟ' })]))

    const slow = reload()
    const fresh = reload()
    await fresh
    expect(printers.value.map((p) => p.name)).toEqual(['ΝΕΟ'])

    settleSlow()
    await slow
    expect(printers.value.map((p) => p.name)).toEqual(['ΝΕΟ'])
    expect(loading.value).toBe(false)
  })

  it('toasts a failed read and keeps the figures it has', async () => {
    const { printers, reload } = usePrinters(payload([printer()]))
    const { message } = useToast()
    api.get.mockRejectedValue(new ApiError(0, 'network', 'Δεν ήταν δυνατή η επικοινωνία με τον διακομιστή'))

    await reload()

    expect(printers.value).toHaveLength(1)
    expect(message.value).toBe('Δεν ήταν δυνατή η επικοινωνία με τον διακομιστή')
  })

  it('counts the writes in flight so the cards can say so', async () => {
    const { busy, save } = usePrinters(payload([printer()]))
    let settle
    api.put.mockReturnValueOnce(new Promise((resolve) => { settle = () => resolve({ ...payload([printer()]), printerId: 1, movedJobs: 0 }) }))

    const pending = save(1, { isActive: false })
    expect(busy.value).toBe(true)
    settle()
    await pending
    expect(busy.value).toBe(false)
  })
})
