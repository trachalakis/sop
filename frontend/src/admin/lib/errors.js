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

/**
 * The message for a refusal whose `fields` may carry **data rather than field errors**, as the Printers API's do:
 * the 409 that refuses a delete puts the queue counts in them (`"pending": "3"`), and the routing matrix's
 * refusals put none of their meaning there at all.
 *
 * `errorMessage()` prefers a field over the message, which in those cases shows the owner the bare word "3" where
 * the sentence belongs. So this prefers the **server's own sentence** and falls back to `errorMessage()` only when
 * there is none — which is still the right order for a 422, whose message names the refusal and whose fields are
 * then rendered beside the controls they name.
 */
export function refusalMessage(e) {
  const own = e && typeof e.message === 'string' ? e.message : ''

  return own !== '' ? own : errorMessage(e)
}

/** For the handlers that toast their own failures: awaits the promise and swallows a rejection, so none escapes unhandled. */
export async function quietly(promise) {
  try {
    await promise
  } catch {
    // the caller has already reported it
  }
}
