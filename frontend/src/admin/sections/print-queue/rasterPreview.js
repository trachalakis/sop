/**
 * The stored ticket, drawn (spec 2026-11-02-print-queue-page 1.8).
 *
 * A queued job's `xml` is an Epson ePOS document. The ticket is ONE raster image, built in the browser by the ePOS
 * SDK's `addImage()` (`public/assets/js/epos-2.24.0.js`, `toMonoImage()`, called from `receipt-builder.js`), which
 * writes `<image width="W" height="H" color="color_1" mode="mono">BASE64</image>`. The payload, as that encoder emits it:
 *
 *  - 1 bit per pixel, **most significant bit first**: the leftmost pixel of a byte is bit 7 (`n |= 128 >> (x & 7)`);
 *  - every row padded to `ceil(W / 8)` bytes, so a row never starts mid-byte (`(w + 7 >> 3) * h` bytes in all);
 *  - a **set bit is a black dot** (`if (v < t) n |= ...`, where `v` is the pixel's lightness).
 *
 * Getting the bit order wrong does not fail: it draws a plausible ticket with every byte's eight pixels reversed, which
 * is the one thing a preview must never do. That is why `decodeEposImage` is pure and returns pixels the tests can
 * compare one by one.
 *
 * The decoder reads what is STORED, not what was drawn: the SDK replaces a data byte of 0x10 with 0x20 (a quirk of its
 * encoder, `x(n==16?32:n)`), and the printer receives the same, so the preview shows what the paper will show.
 */

/**
 * Largest raster the preview will allocate (RGBA is four bytes a pixel, so 64 MB): a 576-dot ticket this tall is about
 * 3.6 m of paper. The exact-length check does not make this redundant: a stored document of a few megabytes has a
 * matching length and would otherwise allocate hundreds of megabytes of pixels.
 */
const MAX_PIXELS = 16 * 1024 * 1024

const IMAGE = /<image\b([^>]*)>([\s\S]*?)<\/image>/i
const BASE64 = /^[A-Za-z0-9+/]*={0,2}$/

function attribute(attrs, name) {
  const m = new RegExp(`(?:^|\\s)${name}\\s*=\\s*(?:"([^"]*)"|'([^']*)')`, 'i').exec(attrs)

  return m ? (m[1] ?? m[2]) : null
}

function positiveInt(text) {
  return typeof text === 'string' && /^\d+$/.test(text) && Number(text) > 0 ? Number(text) : null
}

function bytesOf(base64) {
  const clean = base64.replace(/\s+/g, '')
  if (clean.length % 4 !== 0 || !BASE64.test(clean)) return null
  try {
    const binary = atob(clean)
    const bytes = new Uint8Array(binary.length)
    for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i)

    return bytes
  } catch {
    return null
  }
}

/**
 * The first `<image>` of an ePOS document as RGBA pixels (black `0,0,0,255` for a set bit, white `255,255,255,255`
 * otherwise), or null for anything that is not a 1-bit image this decoder can draw faithfully: no image element, a
 * `gray16` image, a missing or zero size, a payload that is not base64, or a payload whose length is not exactly
 * `ceil(W / 8) * H` (a length that disagrees with the size means the geometry is wrong, and drawing it anyway would
 * show a sheared ticket as though it were true).
 *
 * @param {unknown} xml
 * @returns {{width: number, height: number, pixels: Uint8ClampedArray} | null}
 */
export function decodeEposImage(xml) {
  if (typeof xml !== 'string') return null
  const found = IMAGE.exec(xml)
  if (!found) return null

  const width = positiveInt(attribute(found[1], 'width'))
  const height = positiveInt(attribute(found[1], 'height'))
  const mode = attribute(found[1], 'mode')
  if (width === null || height === null || width * height > MAX_PIXELS) return null
  if (mode !== null && mode.toLowerCase() !== 'mono') return null

  const bytes = bytesOf(found[2])
  const rowBytes = Math.ceil(width / 8)
  if (bytes === null || bytes.length !== rowBytes * height) return null

  const pixels = new Uint8ClampedArray(width * height * 4)
  for (let y = 0; y < height; y++) {
    for (let x = 0; x < width; x++) {
      const set = (bytes[y * rowBytes + (x >> 3)] >> (7 - (x & 7))) & 1
      const at = (y * width + x) * 4
      const value = set ? 0 : 255
      pixels[at] = value
      pixels[at + 1] = value
      pixels[at + 2] = value
      pixels[at + 3] = 255
    }
  }

  return { width, height, pixels }
}

/** How many bytes the stored document occupies: what the owner is told when there is nothing to draw. */
export function byteSize(xml) {
  if (typeof xml !== 'string') return 0

  return typeof TextEncoder === 'function' ? new TextEncoder().encode(xml).length : xml.length
}

/**
 * Paint a decoded raster onto a canvas, 1:1. The thin half: all the arithmetic is in `decodeEposImage`, so this only
 * hands its pixels over. Returns false when the canvas has no 2D context (nothing was drawn).
 */
export function drawRaster(canvas, decoded) {
  canvas.width = decoded.width
  canvas.height = decoded.height
  const context = canvas.getContext('2d')
  if (!context) return false
  const image = context.createImageData(decoded.width, decoded.height)
  image.data.set(decoded.pixels)
  context.putImageData(image, 0, 0)

  return true
}
