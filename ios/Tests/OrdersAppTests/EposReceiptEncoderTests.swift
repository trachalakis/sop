import XCTest
@testable import OrdersApp

final class EposReceiptEncoderTests: XCTestCase {
    /// Build an opaque RGBA8 buffer, row 0 = top.
    private func rgba(_ w: Int, _ h: Int, _ fn: (Int, Int) -> (UInt8, UInt8, UInt8)) -> [UInt8] {
        var px = [UInt8](repeating: 0, count: w * h * 4)
        for y in 0..<h { for x in 0..<w {
            let (r, g, b) = fn(x, y); let p = (y * w + x) * 4
            px[p] = r; px[p+1] = g; px[p+2] = b; px[p+3] = 255
        } }
        return px
    }

    func test_mono_blackWhite_rows() {
        let px = rgba(8, 2) { _, y in y == 0 ? (0,0,0) : (255,255,255) }
        XCTAssertEqual(EposReceiptEncoder.monoRaster(pixels: px, width: 8, height: 2), [0xFF, 0x00])
    }

    func test_mono_gradient_orderedDither() {
        let px = rgba(8, 1) { x, _ in let v = UInt8(x * 32); return (v, v, v) }
        XCTAssertEqual(EposReceiptEncoder.monoRaster(pixels: px, width: 8, height: 1), [0xD0])
    }

    func test_mono_widthNotMultipleOf8_rowStride() {
        let px = rgba(5, 1) { _, _ in (0,0,0) }                 // 5 black px -> 1 byte 0xF8
        XCTAssertEqual(EposReceiptEncoder.monoRaster(pixels: px, width: 5, height: 1), [0xF8])
    }

    func test_mono_0x10_remapped_to_0x20() {
        let px = rgba(8, 1) { x, _ in x == 3 ? (0,0,0) : (255,255,255) } // only x3 black -> 0x10 -> 0x20
        XCTAssertEqual(EposReceiptEncoder.monoRaster(pixels: px, width: 8, height: 1), [0x20])
    }

    func test_encode_fullEnvelope() {
        let px = rgba(8, 2) { _, y in y == 0 ? (0,0,0) : (255,255,255) }
        let xml = EposReceiptEncoder.encode(ReceiptBitmap(pixels: px, width: 8, height: 2))
        XCTAssertEqual(xml, #"<epos-print xmlns="http://www.epson-pos.com/schemas/2011/03/epos-print"><image width="8" height="2" color="color_1" mode="mono">/wA=</image><feed line="3"/><cut type="feed"/></epos-print>"#)
    }
}
