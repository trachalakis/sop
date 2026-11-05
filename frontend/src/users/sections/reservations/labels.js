import { t, plural } from '../../lib/i18n.js'

/** «4», or «4 + 2 παιδιά» / «4 + 1 παιδί» when there are children. */
export function guestsLine(r) {
  if (!r.minors) return String(r.adults)
  return r.minors === 1 ? t('reservations.guestsLineOne', { adults: r.adults }) : t('reservations.guestsLine', { adults: r.adults, minors: r.minors })
}

export const totalGuests = (r) => r.adults + r.minors
export const guestsText = (r) => plural('reservations.guests', totalGuests(r))
export const statusName = (status) => t(`reservations.status.${status}`)
