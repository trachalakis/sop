/**
 * The production receipt composer's scripts, loaded ON DEMAND and shared by every back-office page that composes a
 * thermal document (Orders bill reprint, Reports print): one copy of the script list and of the readiness rule.
 */
export const COMPOSER_SCRIPTS = Object.freeze([
  '/assets/js/lodash.min.js',
  '/assets/js/epos-2.24.0.js',
  '/assets/js/translations.js',
  '/assets/js/receipt-builder.js',
])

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

/** Load the scripts in order (receipt-builder.js needs `_` and `i18n` already present); idempotent. */
export async function loadComposer() {
  for (const src of COMPOSER_SCRIPTS) {
    if (composerReady()) break
    await loadScript(src)
  }
  if (!composerReady()) throw new Error('The receipt composer did not load')
}
