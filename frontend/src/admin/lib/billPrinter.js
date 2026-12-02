import { api as defaultApi } from './api.js'

export const PRINT_JOBS_URL = '/admin/print-jobs/create'
const GRAPHQL_URL = '/admin/graph-ql'
export const COMPOSER_SCRIPTS = Object.freeze([
  '/assets/js/lodash.min.js',
  '/assets/js/epos-2.24.0.js',
  '/assets/js/translations.js',
  '/assets/js/receipt-builder.js',
])
const LOGO_URL = '/assets/logo.webp'
const WIDTH = 576
const CANVAS_HEIGHT = 5000

const loading = new Map()

function loadScript(src) {
  if (!loading.has(src)) {
    loading.set(
      src,
      new Promise((resolve, reject) => {
        const el = document.createElement('script')
        el.src = src
        el.addEventListener('load', () => resolve())
        el.addEventListener('error', () => {
          loading.delete(src)
          reject(new Error(`Could not load ${src}`))
        })
        document.head.appendChild(el)
      })
    )
  }
  return loading.get(src)
}

export const composerReady = () => Boolean(window._ && window.i18n && window.epson && window.ReceiptBuilder)

async function loadComposer() {
  for (const src of COMPOSER_SCRIPTS) {
    if (composerReady()) break
    await loadScript(src) // in order: receipt-builder.js needs `_` and `i18n` already present
  }
  if (!composerReady()) throw new Error('The receipt composer did not load')
}

function loadLogo() {
  return new Promise((resolve) => {
    const img = new Image()
    img.addEventListener('load', () => resolve(img))
    img.addEventListener('error', () => resolve(img))
    img.src = LOGO_URL
  })
}

/** The GraphQL endpoint reads the RAW body as the query, so it cannot go through the JSON api client. */
export async function graphql(query) {
  const response = await fetch(GRAPHQL_URL, {
    method: 'POST',
    credentials: 'same-origin',
    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    body: query,
  })
  const body = await response.json().catch(() => null)
  if (!response.ok || !body || body.errors || !body.data) throw new Error('GraphQL request failed')
  return body.data
}

// A FloorQueries-style read: the per-item routing alias stays, as in view_order.twig.
const orderQuery = (id) => `{
  order(id: ${Number(id)}) {
    id, uuid
    table { id, name },
    adults, minors
    orderEntryGroups {
      createdAt, notes
      orderEntries {
        id, discount, timing, family, quantity, notes, menuItemPrice, weight, isPaid
        menuItem { id, price, translations { name, language, languageId }, printers: effectivePrinters { id, name, printerAddress } },
        orderEntryExtras { name, price },
        orderEntryCancellations { id, createdAt, cancellationReason }
      }
    }
  }
}`
const LANGUAGES_QUERY = '{ languages { id, name, isoCode, isDefault } }'
const PRINTERS_QUERY = '{ printers { id, name, printerAddress, isReceiptPrinter, isActive } }'

/** Drop lines with quantity 0 (fully cancelled) so they never reach the composer. */
export function withoutZeroLines(order) {
  return {
    ...order,
    orderEntryGroups: (order.orderEntryGroups || []).map((g) => ({
      ...g,
      orderEntries: (g.orderEntries || []).filter((e) => e.quantity > 0),
    })),
  }
}

const lineCount = (order) => order.orderEntryGroups.reduce((n, g) => n + g.orderEntries.length, 0)

/** Production composer: the legacy view_order.twig path, one XML per family. */
async function composeXmls(order, language) {
  await loadComposer()
  const logo = await loadLogo()
  const canvas = document.createElement('canvas')
  canvas.width = WIDTH
  canvas.height = CANVAS_HEIGHT
  const ctx = canvas.getContext('2d')
  const RB = window.ReceiptBuilder
  const families = RB.orderFamilies(order)
  return families.map((family) => {
    const height = RB.buildReceiptCanvas(ctx, { order, family, language, hasManyFamilies: families.length > 1, img: logo })
    return RB.canvasToEposXml(ctx, height)
  })
}

/**
 * Compose the complete bill and queue it once per active receipt printer. Never throws.
 * Resolves `{ok:true, queued}` or `{ok:false, reason}` (`no-printer`, `empty`, `error`).
 */
export async function reprintBill(orderId, { api = defaultApi, printers, gql = graphql, compose = composeXmls } = {}) {
  try {
    const list = printers || (await gql(PRINTERS_QUERY)).printers || []
    const targets = list.filter((p) => p.isReceiptPrinter && p.isActive !== false)
    if (!targets.length) return { ok: false, reason: 'no-printer' }

    const raw = (await gql(orderQuery(orderId))).order
    if (!raw) return { ok: false, reason: 'error' }
    const order = withoutZeroLines(raw)
    if (!lineCount(order)) return { ok: false, reason: 'empty' }

    const languages = (await gql(LANGUAGES_QUERY)).languages || []
    const language = languages.find((l) => l.isDefault) || languages[0] || {} // = ReceiptBuilder.pickLanguage
    const xmls = await compose(order, language)
    const title = `Απόδειξη · Παραγγελία #${order.id}`
    let queued = 0
    for (const printer of targets) {
      for (const xml of xmls) {
        await api.post(PRINT_JOBS_URL, { printer: printer.name, xml, title })
        queued++
      }
    }
    return { ok: true, queued }
  } catch (e) {
    return { ok: false, reason: 'error' }
  }
}
