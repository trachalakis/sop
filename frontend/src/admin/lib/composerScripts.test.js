import { describe, it, expect, afterEach, vi } from 'vitest'
import { COMPOSER_SCRIPTS, composerReady, loadComposer } from './composerScripts.js'

const KEYS = ['_', 'i18n', 'epson', 'ReceiptBuilder']
afterEach(() => { KEYS.forEach((k) => delete window[k]); vi.restoreAllMocks() })

describe('composerScripts', () => {
  it('lists lodash, epos, translations, receipt-builder in that order', () => {
    expect(COMPOSER_SCRIPTS).toEqual([
      '/assets/js/lodash.min.js',
      '/assets/js/epos-2.24.0.js',
      '/assets/js/translations.js',
      '/assets/js/receipt-builder.js',
    ])
  })

  it('is ready only when _, i18n, epson and ReceiptBuilder are all present', () => {
    expect(composerReady()).toBe(false)
    KEYS.slice(0, 3).forEach((k) => { window[k] = {} })
    expect(composerReady()).toBe(false)
    window.ReceiptBuilder = {}
    expect(composerReady()).toBe(true)
  })

  it('does nothing when already ready', async () => {
    KEYS.forEach((k) => { window[k] = {} })
    const append = vi.spyOn(document.head, 'appendChild')
    await loadComposer()
    expect(append).not.toHaveBeenCalled()
  })

  it('appends the scripts one at a time, in order', async () => {
    const srcs = []
    vi.spyOn(document.head, 'appendChild').mockImplementation((el) => {
      srcs.push(new URL(el.src, 'http://x').pathname)
      window[KEYS[srcs.length - 1]] = {}
      queueMicrotask(() => el.dispatchEvent(new Event('load')))
      return el
    })
    await loadComposer()
    expect(srcs).toEqual(COMPOSER_SCRIPTS)
  })
})
