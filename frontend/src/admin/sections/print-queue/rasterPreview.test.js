import { describe, it, expect } from 'vitest'
import { decodeEposImage, byteSize, drawRaster } from './rasterPreview.js'

const doc = (attrs, body) => `<epos-print xmlns="http://www.epson-pos.com/schemas/2011/03/epos-print"><image ${attrs}>${body}</image><cut type="feed"/></epos-print>`

/** The decoded pixels as one string per row: '#' black, '.' white. Reads the red channel and checks the rest agree. */
function rows({ width, height, pixels }) {
  const out = []
  for (let y = 0; y < height; y++) {
    let line = ''
    for (let x = 0; x < width; x++) {
      const at = (y * width + x) * 4
      expect([pixels[at + 1], pixels[at + 2], pixels[at + 3]]).toEqual([pixels[at], pixels[at], 255])
      line += pixels[at] === 0 ? '#' : '.'
    }
    out.push(line)
  }

  return out
}

describe('decodeEposImage', () => {
  // 16x2, bytes B0 01 / 60 C4, asymmetric in both axes: no row is a palindrome, no byte is a bit-palindrome, and the
  // two rows differ. Read LSB-first, mirrored per byte, mirrored per row, or flipped vertically, every one of those
  // decoders draws a different picture; only MSB-first with a set bit meaning black draws this one.
  //   B0 = 1011 0000  01 = 0000 0001   |   60 = 0110 0000  C4 = 1100 0100
  const SIXTEEN = ['#.##...........#', '.##.....##...#..']

  it('decodes a known 16×2 bitmap to the exact pixels', () => {
    const decoded = decodeEposImage(doc('width="16" height="2" color="color_1" mode="mono"', 'sAFgxA=='))
    expect(decoded.width).toBe(16)
    expect(decoded.height).toBe(2)
    expect(decoded.pixels).toBeInstanceOf(Uint8ClampedArray)
    expect(decoded.pixels.length).toBe(16 * 2 * 4)
    expect(rows(decoded)).toEqual(SIXTEEN)
  })

  it('a set bit is BLACK (0,0,0) and a clear bit WHITE (255,255,255), fully opaque', () => {
    // One byte 0x80: only the leftmost of eight pixels is set.
    const d = decodeEposImage(doc('width="8" height="1" mode="mono"', 'gA=='))
    expect(Array.from(d.pixels.slice(0, 8))).toEqual([0, 0, 0, 255, 255, 255, 255, 255])
  })

  it('pads each row to a whole byte: a 12-wide row skips its last four bits', () => {
    // CA 90 / 35 60. Row 0 = 1100 1010 1001 (+0000 pad), row 1 = 0011 0101 0110 (+0000 pad). Read as one unbroken
    // bit stream the second row would begin inside the first row's padding and come out as something else.
    const decoded = decodeEposImage(doc('width="12" height="2" mode="mono"', 'ypA1YA=='))
    expect(rows(decoded)).toEqual(['##..#.#.#..#', '..##.#.#.##.'])
  })

  it('tolerates whitespace in the base64 and single-quoted attributes', () => {
    const decoded = decodeEposImage(doc("width='16' height='2'", 'sAFg\n xA=='))
    expect(rows(decoded)).toEqual(SIXTEEN)
  })

  it('returns null for xml with no image, with a gray image, or with a payload that does not fit its size', () => {
    expect(decodeEposImage('<epos-print><text>hello</text><cut/></epos-print>')).toBeNull()
    expect(decodeEposImage('')).toBeNull()
    expect(decodeEposImage(null)).toBeNull()
    expect(decodeEposImage(doc('width="16" height="2" mode="gray16"', 'sAFgxA=='))).toBeNull()
    // Four bytes are 16x2, not 16x3 and not 8x2 (which needs two).
    expect(decodeEposImage(doc('width="16" height="3" mode="mono"', 'sAFgxA=='))).toBeNull()
    expect(decodeEposImage(doc('width="8" height="2" mode="mono"', 'sAFgxA=='))).toBeNull()
    expect(decodeEposImage(doc('width="16" mode="mono"', 'sAFgxA=='))).toBeNull()
    expect(decodeEposImage(doc('width="0" height="2" mode="mono"', ''))).toBeNull()
    expect(decodeEposImage(doc('width="16" height="2" mode="mono"', 'not*base64!'))).toBeNull()
    expect(decodeEposImage(doc('width="16" height="2" mode="mono"', 'sAFgx'))).toBeNull()
    expect(decodeEposImage(doc('width="99999" height="99999" mode="mono"', 'sAFgxA=='))).toBeNull()
  })
})

describe('decodeEposImage size guard', () => {
  it('refuses a raster over the pixel cap even when its payload length matches its size', () => {
    // 8 x 2,100,000 = 16.8M pixels > 16Mi, and 2,100,000 zero bytes are exactly the length that size needs.
    const body = 'A'.repeat(2_800_000)
    expect(decodeEposImage(doc('width="8" height="2100000" mode="mono"', body))).toBeNull()
  })
})

describe('byteSize', () => {
  it('counts bytes, not characters', () => {
    expect(byteSize('abc')).toBe(3)
    expect(byteSize('Κουζίνα')).toBe(14)
    expect(byteSize(null)).toBe(0)
  })
})

describe('drawRaster', () => {
  it('hands the decoded pixels to the canvas unchanged and sizes it 1:1', () => {
    const decoded = decodeEposImage(doc('width="16" height="2" mode="mono"', 'sAFgxA=='))
    let put = null
    const context = {
      createImageData: (w, h) => ({ width: w, height: h, data: new Uint8ClampedArray(w * h * 4) }),
      putImageData: (image, x, y) => { put = { image, x, y } },
    }
    const canvas = { width: 0, height: 0, getContext: (kind) => (kind === '2d' ? context : null) }

    expect(drawRaster(canvas, decoded)).toBe(true)
    expect([canvas.width, canvas.height]).toEqual([16, 2])
    expect([put.x, put.y]).toEqual([0, 0])
    expect(Array.from(put.image.data)).toEqual(Array.from(decoded.pixels))
  })

  it('draws nothing when the canvas has no 2D context', () => {
    const decoded = decodeEposImage(doc('width="16" height="2" mode="mono"', 'sAFgxA=='))
    expect(drawRaster({ width: 0, height: 0, getContext: () => null }, decoded)).toBe(false)
  })
})
