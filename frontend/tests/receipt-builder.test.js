import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

// public/assets/js/receipt-builder.js is a plain script that hangs ReceiptBuilder on `window` and reads lodash from a
// global `_`. Only the translation lookup is exercised here, so the one lodash function it uses is stubbed.
function load() {
  const source = readFileSync(resolve(__dirname, '../../public/assets/js/receipt-builder.js'), 'utf8')
  const win = {}
  new Function('window', '_', source)(win, { find: (list, fn) => (list || []).find(fn) })
  return win.ReceiptBuilder
}

const item = {
  translations: [
    { name: 'Souvlaki EL', language: 'el', languageId: '1', locale: 'el_GR' },
    { name: 'Souvlaki PT', language: 'pt', languageId: '7', locale: 'pt_PT' },
    { name: 'Souvlaki BR', language: 'pt', languageId: '8', locale: 'pt_BR' },
  ],
}

describe('ReceiptBuilder.getTranslationFor', () => {
  it('matches on the language id, so two rows sharing a two-letter code stay apart', () => {
    const { getTranslationFor } = load()
    expect(getTranslationFor(item, { id: '8', isoCode: 'pt' }).name).toBe('Souvlaki BR')
    expect(getTranslationFor(item, { id: '7', isoCode: 'pt' }).name).toBe('Souvlaki PT')
  })

  it('compares ids as strings, since GraphQL ids arrive as strings and a language id may be a number', () => {
    const { getTranslationFor } = load()
    expect(getTranslationFor(item, { id: 1, isoCode: 'el' }).name).toBe('Souvlaki EL')
  })

  it('falls back to the two-letter code for a payload fetched without languageId', () => {
    const { getTranslationFor } = load()
    const old = { translations: [{ name: 'Old EL', language: 'el' }] }
    expect(getTranslationFor(old, { id: '1', isoCode: 'el' }).name).toBe('Old EL')
  })

  it('throws, naming the item and the language, rather than printing a receipt with a hole in it', () => {
    const { getTranslationFor } = load()
    expect(() => getTranslationFor({ id: '42', translations: [] }, { id: '9', name: 'Deutsch', isoCode: 'de' }))
      .toThrow(/42.*Deutsch/)
  })
})

describe('ReceiptBuilder.getTranslation', () => {
  it('still matches a plain two-letter code, which the ordering page uses for its Greek item names', () => {
    const { getTranslation } = load()
    expect(getTranslation(item, 'el').name).toBe('Souvlaki EL')
  })
})
