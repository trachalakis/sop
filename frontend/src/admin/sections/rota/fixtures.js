// Test data for the Rota components: the payload shape of `GET /admin/api/rota`, a Monday with two shifts.
export const payload = (over = {}) => ({
  date: { key: '2026-11-09', label: 'Δευτέρα 9 Νοεμβρίου', today: true, hasPrev: true, hasNext: true, min: null, max: null },
  serverNow: '2026-11-09T21:40:00+02:00',
  window: { startMinute: 720, endMinute: 1500 },
  roles: [{ id: 2, label: 'Σερβιτόρος' }, { id: 3, label: 'Μπαρ' }, { id: 4, label: 'Κουζίνα' }],
  people: [
    { id: 7, name: 'Ελένη Μαρινάκη', initials: 'ΕΜ', roleIds: [2], rate: 10, isActive: true },
    { id: 8, name: 'Νίκος Λάμπρου', initials: 'ΝΛ', roleIds: [], rate: null, isActive: true },
    { id: 9, name: 'Παύλος Κρης', initials: 'ΠΚ', roleIds: [3], rate: 9, isActive: false },
  ],
  shifts: [
    { id: 1, userId: 7, roleId: 2, startAt: '2026-11-09T17:00:00+02:00', endAt: '2026-11-09T23:00:00+02:00' },
    { id: 2, userId: null, roleId: 3, startAt: '2026-11-09T18:00:00+02:00', endAt: '2026-11-10T00:00:00+02:00' },
  ],
  totals: { scheduledMinutes: 720, wage: 60, openCount: 1, doubledMinutes: 0 },
  ...over,
})

export const emptyPayload = () => payload({ shifts: [], totals: { scheduledMinutes: 0, wage: 0, openCount: 0, doubledMinutes: 0 } })
