/**
 * Payload fixtures for the print queue tests.
 *
 * Every figure that a test tells apart is different from its neighbours (rows applied vs rows fetched vs arrivals;
 * the client clock vs `serverNow`; one tick's `serverNow` vs the next's): a fixture whose populations coincide cannot
 * tell a correct implementation from one that reads the wrong source.
 */
export const NOW = '2026-11-02T21:47:30+02:00'

export const job = (id, over = {}) => ({
  id,
  title: `Κουζίνα · Τραπέζι ${id}`,
  printer: 'Κουζίνα',
  status: 'pending',
  displayStatus: 'pending',
  attempts: 0,
  error: null,
  createdAt: '2026-11-02T21:45:00+02:00',
  createdBy: 'Μαρία',
  failedAt: null,
  cancelledAt: null,
  cancelledBy: null,
  isRetryable: false,
  isInFlight: false,
  ...over,
})

export const printer = (id, name, health = 'seen', over = {}) => ({ id, name, isActive: health !== 'inactive', health, lastSeenAt: null, ...over })

export const COUNTS = Object.freeze({ pending: 2, failed: 3, printed: 5, cancelled: 1, all: 11, completedInTable: 7 })

export const payload = (over = {}) => ({
  jobs: [job(12), job(11)],
  counts: { ...COUNTS },
  printers: [printer(1, 'Κουζίνα'), printer(2, 'Μπαρ')],
  serverNow: NOW,
  ...over,
})
