import { t } from './i18n.js'

// Copied from admin/lib/api.js. Every request carries X-Requested-With: the Authentication middleware enforces it on
// /users-app/api/ writes.
export class ApiError extends Error {
  constructor(status, code, message, fields = {}) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.code = code
    this.fields = fields
  }
}

async function request(method, url, body) {
  const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
  if (body !== undefined) headers['Content-Type'] = 'application/json'

  let response
  try {
    response = await fetch(url, {
      method,
      credentials: 'same-origin',
      headers,
      body: body !== undefined ? JSON.stringify(body) : undefined,
    })
  } catch (e) {
    throw new ApiError(0, 'network', t('common.error.network'))
  }

  if (response.status === 401) {
    window.location.assign('/login')
    throw new ApiError(401, 'unauthenticated', '')
  }

  const data = await response.json().catch(() => null)
  if (!response.ok) {
    const error = (data && data.error) || {}
    throw new ApiError(response.status, error.code || 'error', error.message || t('common.error.generic'), error.fields || {})
  }
  return data
}

export const api = {
  get: (url) => request('GET', url),
  post: (url, body) => request('POST', url, body),
  put: (url, body) => request('PUT', url, body),
  delete: (url, body) => request('DELETE', url, body),
}
