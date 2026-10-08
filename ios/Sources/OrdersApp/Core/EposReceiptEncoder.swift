import Foundation

struct ReceiptBitmap {
    let pixels: [UInt8]   // row-major RGBA8, row 0 = visual top, opaque
    let width: Int
    let height: Int
}

enum EposReceiptEncoder {
    /// Verbatim from epos-2.24.0.js `toMonoImage` m8 (8x8 Bayer ordered-dither matrix).
    private static let bayer8: [[Int]] = [
        [  2, 130,  34, 162,  10, 138,  42, 170],
        [194,  66, 226,  98, 202,  74, 234, 106],
        [ 50, 178,  18, 146,  58, 186,  26, 154],
        [242, 114, 210,  82, 250, 122, 218,  90],
        [ 14, 142,  46, 174,   6, 134,  38, 166],
        [206,  78, 238, 110, 198,  70, 230, 102],
        [ 62, 190,  30, 158,  54, 182,  22, 150],
        [254, 126, 222,  94, 246, 118, 214,  86],
    ]

    /// Port of toMonoImage(imgdata, halftone=0, brightness=1) for opaque pixels.
    static func monoRaster(pixels: [UInt8], width: Int, height: Int) -> [UInt8] {
        var out = [UInt8]()
        out.reserveCapacity(((width + 7) >> 3) * height)
        for y in 0..<height {
            var n = 0
            let row = bayer8[y & 7]
            for x in 0..<width {
                let p = (y * width + x) * 4
                let v = Int(Double(pixels[p]) * 0.29891
                          + Double(pixels[p + 1]) * 0.58661
                          + Double(pixels[p + 2]) * 0.11448)   // truncates toward 0, as JS |0
                let bit = x & 7
                if v < row[bit] { n |= 128 >> bit }
                if bit == 7 || x == width - 1 {
                    out.append(UInt8(n == 16 ? 32 : n))         // 0x10 -> 0x20 quirk, verbatim
                    n = 0
                }
            }
        }
        return out
    }

    static func encode(_ bitmap: ReceiptBitmap) -> String {
        let base64 = Data(monoRaster(pixels: bitmap.pixels, width: bitmap.width, height: bitmap.height))
            .base64EncodedString()
        let image = "<image width=\"\(bitmap.width)\" height=\"\(bitmap.height)\" color=\"color_1\" mode=\"mono\">\(base64)</image>"
        let message = image + "<feed line=\"3\"/>" + "<cut type=\"feed\"/>"
        return "<epos-print xmlns=\"http://www.epson-pos.com/schemas/2011/03/epos-print\">" + message + "</epos-print>"
    }
}
