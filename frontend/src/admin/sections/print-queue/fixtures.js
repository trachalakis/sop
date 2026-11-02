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

/**
 * A tiny real ticket: ONE 16x2 `<image>` (bytes B0 01 / 60 C4, asymmetric in both axes), then a cut. Its decoded rows are
 * `#.##...........#` and `.##.....##...#..`.
 */
export const TICKET_XML =
  '<epos-print xmlns="http://www.epson-pos.com/schemas/2011/03/epos-print"><image width="16" height="2" color="color_1" mode="mono">sAFgxA==</image><cut type="feed"/></epos-print>'
export const TICKET_ROWS = Object.freeze(['#.##...........#', '.##.....##...#..'])

/** The `GET /admin/api/print-jobs/{id}` read: the row plus `xml` and `lastAttemptedAt`. */
export const detail = (id, over = {}) => ({ ...job(id), lastAttemptedAt: null, xml: TICKET_XML, ...over })
