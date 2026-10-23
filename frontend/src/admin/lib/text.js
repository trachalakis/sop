/** Lower-cases and strips accents so "σαλατα" matches "Σαλάτα". */
export function normalize(text) {
  return String(text || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/ς/g, 'σ').trim()
}
