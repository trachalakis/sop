import el from '../messages/el.js'

// Copied from admin/lib/i18n.js — the two namespaces never import across, so each owns its helper.
const warned = new Set()

function lookup(key) {
  return key.split('.').reduce((node, part) => (node && typeof node === 'object' ? node[part] : undefined), el)
}

export function t(key, params = {}) {
  const value = lookup(key)
  if (typeof value !== 'string') {
    if (!warned.has(key)) {
      console.warn(`[i18n] missing key: ${key}`)
      warned.add(key)
    }
    return key
  }
  return value.replace(/\{(\w+)\}/g, (match, name) => (name in params ? String(params[name]) : match))
}

export function plural(key, n, params = {}) {
  return t(`${key}.${n === 1 ? 'one' : 'other'}`, { n, ...params })
}
