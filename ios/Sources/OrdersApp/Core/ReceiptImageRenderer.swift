import UIKit
import CoreGraphics

struct ReceiptImageRenderer {
    private let W = 576
    private let PAD: CGFloat = 3

    func render(order: OrderDetail, family: Int, isoCode: String, hasManyFamilies: Bool) -> ReceiptBitmap {
        let ops = layout(order: order, family: family, isoCode: isoCode, hasManyFamilies: hasManyFamilies)
        let height = max(1, Int(ceil(ops.height)))

        let fmt = UIGraphicsImageRendererFormat.default()
        fmt.scale = 1; fmt.opaque = true
        let uiImage = UIGraphicsImageRenderer(size: CGSize(width: W, height: height), format: fmt).image { ctx in
            let cg = ctx.cgContext
            UIColor.white.setFill(); cg.fill(CGRect(x: 0, y: 0, width: W, height: height))
            ops.draw(cg)
        }
        return Self.topFirstBitmap(from: uiImage.cgImage!, width: W, height: height)
    }

    // MARK: shared price formula (verbatim copy — see Global Constraints)
    func entryPrice(_ e: LoadedOrderEntry) -> Double {
        guard e.quantity > 0 else { return 0 }
        var price = e.menuItemPrice
        if let w = e.weight, w > 0 {
            if w < 1000 { price -= price * (Double(1000 - w) / 1000) }
            else { price += price * (Double(w - 1000) / 1000) }
        }
        for extra in e.extras { price += extra.price }
        return ((price * Double(e.quantity) - e.discount) * 10).rounded() / 10
    }

    // MARK: - pixel extraction (top row first)
    static func topFirstBitmap(from image: CGImage, width: Int, height: Int) -> ReceiptBitmap {
        var px = [UInt8](repeating: 255, count: width * 4 * height)
        let cs = CGColorSpace(name: CGColorSpace.sRGB)!
        px.withUnsafeMutableBytes { buf in
            let ctx = CGContext(data: buf.baseAddress, width: width, height: height, bitsPerComponent: 8,
                                bytesPerRow: width * 4, space: cs,
                                bitmapInfo: CGImageAlphaInfo.noneSkipLast.rawValue)!
            // No flip: a CGContext bitmap buffer is stored top row first, so drawing the
            // upright CGImage unflipped leaves memory row 0 = visual top.
            ctx.draw(image, in: CGRect(x: 0, y: 0, width: width, height: height))
        }
        return ReceiptBitmap(pixels: px, width: width, height: height)
    }

    // Orientation test helper: a `barRows`-tall black bar at the TOP, rest white.
    static func debugTopBarBitmap(width: Int, height: Int, barRows: Int) -> ReceiptBitmap {
        let fmt = UIGraphicsImageRendererFormat.default(); fmt.scale = 1; fmt.opaque = true
        let img = UIGraphicsImageRenderer(size: CGSize(width: width, height: height), format: fmt).image { ctx in
            UIColor.white.setFill(); ctx.fill(CGRect(x: 0, y: 0, width: width, height: height))
            UIColor.black.setFill(); ctx.fill(CGRect(x: 0, y: 0, width: width, height: barRows))
        }
        return topFirstBitmap(from: img.cgImage!, width: width, height: height)
    }
}

private extension ReceiptImageRenderer {
    struct DrawOps { let height: CGFloat; let draw: (CGContext) -> Void }

    func money(_ v: Double) -> String {
        let r = (v * 10).rounded() / 10
        return r == r.rounded() ? String(Int(r)) : String(format: "%.1f", r)
    }

    // JS String.prototype.substring(0, end): negative/overflow end clamps to [0, len].
    func jsSubstringPrefix(_ s: String, end: Int) -> String {
        let n = max(0, min(end, s.count))
        return String(s.prefix(n))
    }

    func name(_ mi: MenuItem, _ isoCode: String) -> String { isoCode == "el" ? mi.nameEl : mi.nameEn }

    func layout(order: OrderDetail, family: Int, isoCode: String, hasManyFamilies: Bool) -> DrawOps {
        // ---- gather grouped entries for the family (port of familyOrderEntries + groupedOrderEntries) ----
        let all = order.groups.flatMap { $0.entries }
        let fam = all.filter { $0.family == family }
        struct G { let mi: MenuItem; var quantity: Int; var price: Double }
        var grouped: [G] = []
        for e in fam where e.quantity > 0 && e.menuItemPrice > 0 {
            if let i = grouped.firstIndex(where: { $0.mi.id == e.menuItem.id }) {
                grouped[i].quantity += e.quantity; grouped[i].price += entryPrice(e)
            } else {
                grouped.append(G(mi: e.menuItem, quantity: e.quantity, price: entryPrice(e)))
            }
        }
        let familyTotal = (grouped.reduce(0) { $0 + $1.price } * 10).rounded() / 10

        // ---- header strings ----
        let now = Date(); let cal = Calendar.current
        let hh = cal.component(.hour, from: now); let mm = cal.component(.minute, from: now)
        let hm = "\(hh):\(mm < 10 ? "0\(mm)" : "\(mm)")"
        let familyBlock = hasManyFamilies ? "\(family)/" : ""
        let header = "\((order.table?.name ?? ""))/\(familyBlock)\(hm)"
        let totalLine: String = {
            let s = isoCode == "el" ? "Σύνολο %s€" : "Total %s€"
            return s.replacingOccurrences(of: "%s", with: money(familyTotal))
        }()
        let thankYou = isoCode == "el" ? "Ευχαριστούμε πολύ!" : "Thank you!"

        // ---- build a command list with a cursor; run once to measure, once to draw ----
        enum Cmd { case center(String, CGFloat, Bool), left(String, CGFloat, Bool),
                        right(String, CGFloat, Bool), separator, image(CGFloat, CGFloat), gap(CGFloat) }
        var cmds: [Cmd] = []
        cmds.append(.center(header, 18, false))
        cmds.append(.gap(16))
        cmds.append(.image(500, 148))
        cmds.append(.gap(16))
        cmds.append(.separator)
        for g in grouped {
            let qty = g.quantity
            var nm = name(g.mi, isoCode)
            var block = "\(qty) x \(nm)"
            if block.count >= 31 {                       // verbatim truncation rule
                // JS: name.indexOf('/') is the index, or -1 when absent.
                let slashIdx = nm.firstIndex(of: "/").map { nm.distance(from: nm.startIndex, to: $0) } ?? -1
                nm = jsSubstringPrefix(nm, end: slashIdx - (String(qty).count - 1))
                block = "\(qty) x \(nm)"
            }
            let priceBlock = "€\(money(g.price))"
            var dots = ""
            if block.count + priceBlock.count <= 31 {
                dots = String(repeating: ".", count: 31 - (block.count + priceBlock.count))
            }
            cmds.append(.left(block + dots + priceBlock, 30, true))
        }
        cmds.append(.separator)
        cmds.append(.right(totalLine, 32, false))
        cmds.append(.gap(48))
        cmds.append(.center(thankYou, 44, false))
        cmds.append(.gap(16))
        if isoCode == "en" { cmds.append(.center("Tips not required but greatly appreciated.", 20, false)) }

        // ---- cursor pass to measure, closure to draw (baseline-positioned text) ----
        func font(_ size: CGFloat, _ bold: Bool) -> UIFont {
            .monospacedSystemFont(ofSize: size, weight: bold ? .bold : .regular)
        }
        let logo = UIImage(named: "logo")
        func run(_ ctx: CGContext?) -> CGFloat {
            var y: CGFloat = 0
            for c in cmds {
                switch c {
                case let .center(t, fs, b), let .left(t, fs, b), let .right(t, fs, b):
                    let f = font(fs, b)
                    let attrs: [NSAttributedString.Key: Any] = [.font: f, .foregroundColor: UIColor.black]
                    let str = NSAttributedString(string: t, attributes: attrs)
                    y += fs
                    if let ctx { // draw
                        let tw = str.size().width
                        var x: CGFloat = PAD
                        if case .center = c { x = CGFloat(W) / 2 - tw / 2 }
                        if case .right = c { x = CGFloat(W) - PAD - tw }
                        UIGraphicsPushContext(ctx)
                        str.draw(at: CGPoint(x: x, y: y - f.ascender))   // baseline at y
                        UIGraphicsPopContext()
                    }
                    y += 8
                case .separator:
                    y += 8
                    if let ctx {
                        ctx.setStrokeColor(UIColor.black.cgColor); ctx.setLineWidth(2)
                        ctx.move(to: CGPoint(x: 0, y: y)); ctx.addLine(to: CGPoint(x: CGFloat(W), y: y)); ctx.strokePath()
                    }
                    y += 12
                case let .image(w, h):
                    let x = (CGFloat(W) - w) / 2
                    if let ctx, let logo { UIGraphicsPushContext(ctx); logo.draw(in: CGRect(x: x, y: y, width: w, height: h)); UIGraphicsPopContext() }
                    y += h + 8
                case let .gap(px):
                    y += px
                }
            }
            return y
        }
        let height = run(nil)
        return DrawOps(height: height) { ctx in _ = run(ctx) }
    }
}

protocol ReceiptPayloadBuilding {
    func buildXml(order: OrderDetail, family: Int, isoCode: String, hasManyFamilies: Bool) -> String
}

struct ReceiptPayloadBuilder: ReceiptPayloadBuilding {
    var renderer = ReceiptImageRenderer()
    func buildXml(order: OrderDetail, family: Int, isoCode: String, hasManyFamilies: Bool) -> String {
        EposReceiptEncoder.encode(renderer.render(order: order, family: family, isoCode: isoCode, hasManyFamilies: hasManyFamilies))
    }
}
