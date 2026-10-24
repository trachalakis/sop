import { t } from './i18n.js'

const text = (value) => (typeof value === 'string' && value !== '' ? value : null)

/**
 * The message to show for a refused or failed write. A 422 carries its text in `fields` (keyed by field name),
 * a 409 only in `message`; a network failure has its own sentence, and anything else gets the generic one.
 */
export function errorMessage(e) {
  if (!e) return t('common.error.generic')
  if (e.code === 'network') return t('common.error.network')
  const fields = e.fields && typeof e.fields === 'object' ? Object.values(e.fields) : []
  for (const field of fields) {
    const first = text(Array.isArray(field) ? field[0] : field)
    if (first) return first
  }
  return text(e.message) || t('common.error.generic')
}

/** For the handlers that toast their own failures: awaits the promise and swallows a rejection, so none escapes unhandled. */
export async function quietly(promise) {
  try {
    await promise
  } catch {
    // the caller has already reported it
  }
}
