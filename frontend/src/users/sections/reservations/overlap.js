// The client copy of Domain\Services\ReservationOverlap, for the timeline's LIVE drag preview only: while a block's edge
// is being dragged the server has not been asked yet, so the screen re-runs the rule on the draft. The same rule, in
// the same words, and overlap.test.js pins it against the payload's own flags on a shared fixture.
//
// Two bookings conflict when they share a table NAME (a joined booking holds two and clashes on either), both occupy
// their table (pending or arrived; cancelled and no_show free it), and their HALF-OPEN intervals [start, start +
// duration) overlap. A warning, never a block; both sides are flagged.
const OCCUPIES = new Set(['pending', 'arrived'])

const startMs = (r) => Date.parse(r.dateTime)
const endMs = (r) => startMs(r) + r.durationMinutes * 60000

export function conflicts(a, b) {
  if (!OCCUPIES.has(a.status) || !OCCUPIES.has(b.status)) return false
  if (!a.tables.some((name) => b.tables.includes(name))) return false
  return startMs(a) < endMs(b) && startMs(b) < endMs(a)
}

/** id -> boolean for every booking given (true on BOTH sides of each clash). */
export function overlapFlags(reservations) {
  const flags = {}
  for (const r of reservations) flags[r.id] = false
  for (let i = 0; i < reservations.length; i++) {
    for (let j = i + 1; j < reservations.length; j++) {
      if (conflicts(reservations[i], reservations[j])) {
        flags[reservations[i].id] = true
        flags[reservations[j].id] = true
      }
    }
  }
  return flags
}
