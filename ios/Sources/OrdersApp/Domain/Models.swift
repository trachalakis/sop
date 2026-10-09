import Foundation

func stringId(_ any: Any?) -> String {
    if let s = any as? String { return s }
    if let i = any as? Int { return String(i) }
    if let d = any as? Double { return String(Int(d)) }
    if let n = any as? NSNumber { return n.stringValue }
    return ""
}

enum OrderDateFormat {
    static let formatter: DateFormatter = {
        let f = DateFormatter()
        f.locale = Locale(identifier: "en_US_POSIX")
        f.timeZone = TimeZone.current
        f.dateFormat = "yyyy-MM-dd HH:mm:ss"
        return f
    }()

    /// Hour and minute in 24h format, for display in the order list.
    static let timeFormatter: DateFormatter = {
        let f = DateFormatter()
        f.locale = Locale(identifier: "en_US_POSIX")
        f.timeZone = TimeZone.current
        f.dateFormat = "HH:mm"
        return f
    }()
}

struct AppUser: Equatable {
    let id: String
    let fullName: String

    init(id: String, fullName: String) { self.id = id; self.fullName = fullName }

    init(json: [String: Any]) {
        self.id = stringId(json["id"])
        self.fullName = (json["fullName"] as? String) ?? ""
    }
}

struct RestaurantTable: Equatable {
    let id: String
    let name: String

    init(id: String, name: String) { self.id = id; self.name = name }

    init(json: [String: Any]) {
        self.id = stringId(json["id"])
        self.name = (json["name"] as? String) ?? ""
    }
}

struct OrderSummary: Equatable, Identifiable {
    let id: String
    let status: String
    let price: Double
    let createdAt: Date?
    let table: RestaurantTable?

    var isTakeAway: Bool { table == nil }

    init(id: String, status: String, price: Double, createdAt: Date?, table: RestaurantTable?) {
        self.id = id; self.status = status; self.price = price; self.createdAt = createdAt; self.table = table
    }

    init(json: [String: Any]) {
        self.id = stringId(json["id"])
        self.status = (json["status"] as? String) ?? ""
        if let n = json["price"] as? NSNumber { self.price = n.doubleValue } else { self.price = 0 }
        if let s = json["createdAt"] as? String { self.createdAt = OrderDateFormat.formatter.date(from: s) } else { self.createdAt = nil }
        if let t = json["table"] as? [String: Any] { self.table = RestaurantTable(json: t) } else { self.table = nil }
    }
}

struct Extra: Equatable, Identifiable {
    let id: String
    let name: String
    let price: Double

    init(id: String, name: String, price: Double) { self.id = id; self.name = name; self.price = price }

    init(json: [String: Any]) {
        self.id = stringId(json["id"])
        self.name = (json["name"] as? String) ?? ""
        self.price = (json["price"] as? NSNumber)?.doubleValue ?? 0
    }
}

struct MenuItem: Equatable, Identifiable {
    let id: String
    let nameEl: String
    let nameEn: String
    let price: Double
    let priceUnit: String
    let isDrink: Bool
    let trackAvailableQuantity: Bool
    let availableQuantity: Int
    let menuPosition: Int
    let extras: [Extra]

    var isBread: Bool { nameEn == "Bread" }

    init(id: String, nameEl: String, nameEn: String, price: Double, priceUnit: String, isDrink: Bool, trackAvailableQuantity: Bool, availableQuantity: Int, menuPosition: Int, extras: [Extra]) {
        self.id = id; self.nameEl = nameEl; self.nameEn = nameEn; self.price = price
        self.priceUnit = priceUnit; self.isDrink = isDrink
        self.trackAvailableQuantity = trackAvailableQuantity; self.availableQuantity = availableQuantity
        self.menuPosition = menuPosition; self.extras = extras
    }

    init(json: [String: Any]) {
        self.id = stringId(json["id"])
        let translations = (json["translations"] as? [[String: Any]]) ?? []
        func name(_ lang: String) -> String {
            for t in translations where (t["language"] as? String) == lang { return (t["name"] as? String) ?? "" }
            return ""
        }
        self.nameEl = name("el")
        self.nameEn = name("en")
        self.price = (json["price"] as? NSNumber)?.doubleValue ?? 0
        self.priceUnit = (json["priceUnit"] as? String) ?? ""
        self.isDrink = (json["isDrink"] as? Bool) ?? false
        self.trackAvailableQuantity = (json["trackAvailableQuantity"] as? Bool) ?? false
        self.availableQuantity = (json["availableQuantity"] as? NSNumber)?.intValue ?? 0
        self.menuPosition = (json["menuPosition"] as? NSNumber)?.intValue ?? 0
        self.extras = ((json["extras"] as? [[String: Any]]) ?? []).map { Extra(json: $0) }
    }
}

struct MenuSection: Equatable, Identifiable {
    let id: String
    let name: String
    let menuItems: [MenuItem]

    init(id: String, name: String, menuItems: [MenuItem]) { self.id = id; self.name = name; self.menuItems = menuItems }

    init(json: [String: Any]) {
        self.id = stringId(json["id"])
        let translations = (json["translations"] as? [[String: Any]]) ?? []
        self.name = translations.first(where: { ($0["language"] as? String) == "el" })
            .flatMap { $0["name"] as? String } ?? ""
        self.menuItems = ((json["menuItems"] as? [[String: Any]]) ?? []).map { MenuItem(json: $0) }
    }
}

struct DraftOrderEntry: Identifiable, Equatable {
    let id: UUID
    var menuItem: MenuItem
    var quantity: Int
    var family: Int
    var timing: Int
    var notes: String
    var weight: Int?
    var extras: [Extra]
    var discount: Double

    init(id: UUID = UUID(), menuItem: MenuItem, quantity: Int, family: Int, timing: Int, notes: String, weight: Int?, extras: [Extra], discount: Double = 0) {
        self.id = id; self.menuItem = menuItem; self.quantity = quantity; self.family = family
        self.timing = timing; self.notes = notes; self.weight = weight; self.extras = extras; self.discount = discount
    }
}

struct DraftOrder: Equatable {
    var table: RestaurantTable?
    var adults: Int?
    var minors: Int?
    var notes: String
    var entries: [DraftOrderEntry]
}

struct EntryCancellation: Equatable {
    var id: String?
    var createdAt: String?
    var cancellationReason: String

    init(id: String? = nil, createdAt: String? = nil, cancellationReason: String) {
        self.id = id; self.createdAt = createdAt; self.cancellationReason = cancellationReason
    }

    init(json: [String: Any]) {
        if let raw = json["id"], !(raw is NSNull) { self.id = stringId(raw) } else { self.id = nil }
        self.createdAt = json["createdAt"] as? String
        self.cancellationReason = (json["cancellationReason"] as? String) ?? ""
    }
}

struct LoadedOrderEntry: Identifiable, Equatable {
    let id: String
    let menuItem: MenuItem
    let menuItemPrice: Double
    var quantity: Int
    var discount: Double
    var discountReason: String?
    let timing: Int
    let family: Int
    let notes: String
    let weight: Int?
    let extras: [Extra]
    var cancellations: [EntryCancellation]
    let isPaid: Bool

    init(id: String, menuItem: MenuItem, menuItemPrice: Double, quantity: Int, discount: Double, discountReason: String?, timing: Int, family: Int, notes: String, weight: Int?, extras: [Extra], cancellations: [EntryCancellation], isPaid: Bool = false) {
        self.id = id; self.menuItem = menuItem; self.menuItemPrice = menuItemPrice; self.quantity = quantity
        self.discount = discount; self.discountReason = discountReason; self.timing = timing; self.family = family
        self.notes = notes; self.weight = weight; self.extras = extras; self.cancellations = cancellations
        self.isPaid = isPaid
    }

    init(json: [String: Any]) {
        self.id = stringId(json["id"])
        self.menuItem = MenuItem(json: (json["menuItem"] as? [String: Any]) ?? [:])
        self.menuItemPrice = (json["menuItemPrice"] as? NSNumber)?.doubleValue ?? 0
        self.quantity = (json["quantity"] as? NSNumber)?.intValue ?? 0
        self.discount = (json["discount"] as? NSNumber)?.doubleValue ?? 0
        self.discountReason = json["discountReason"] as? String
        self.timing = (json["timing"] as? NSNumber)?.intValue ?? 0
        self.family = (json["family"] as? NSNumber)?.intValue ?? 1
        self.notes = (json["notes"] as? String) ?? ""
        if let w = json["weight"] as? NSNumber { self.weight = w.intValue } else { self.weight = nil }
        self.extras = ((json["orderEntryExtras"] as? [[String: Any]]) ?? []).map { Extra(json: $0) }
        self.cancellations = ((json["orderEntryCancellations"] as? [[String: Any]]) ?? []).map { EntryCancellation(json: $0) }
        self.isPaid = (json["isPaid"] as? Bool) ?? false
    }
}

struct LoadedEntryGroup: Identifiable, Equatable {
    let id: String
    let createdAt: String
    let notes: String
    var entries: [LoadedOrderEntry]

    init(id: String, createdAt: String, notes: String, entries: [LoadedOrderEntry]) {
        self.id = id; self.createdAt = createdAt; self.notes = notes; self.entries = entries
    }

    init(json: [String: Any]) {
        self.id = stringId(json["id"])
        self.createdAt = (json["createdAt"] as? String) ?? ""
        self.notes = (json["notes"] as? String) ?? ""
        self.entries = ((json["orderEntries"] as? [[String: Any]]) ?? []).map { LoadedOrderEntry(json: $0) }
    }
}

struct OrderDetail: Equatable {
    let id: String
    var table: RestaurantTable?
    var adults: Int?
    var minors: Int?
    var groups: [LoadedEntryGroup]

    init(id: String, table: RestaurantTable?, adults: Int?, minors: Int?, groups: [LoadedEntryGroup]) {
        self.id = id; self.table = table; self.adults = adults; self.minors = minors; self.groups = groups
    }

    init(json: [String: Any]) {
        self.id = stringId(json["id"])
        if let t = json["table"] as? [String: Any] { self.table = RestaurantTable(json: t) } else { self.table = nil }
        self.adults = (json["adults"] as? NSNumber)?.intValue
        self.minors = (json["minors"] as? NSNumber)?.intValue
        self.groups = ((json["orderEntryGroups"] as? [[String: Any]]) ?? []).map { LoadedEntryGroup(json: $0) }
    }
}

struct ReceiptPrinter: Identifiable, Equatable {
    let id: String
    let name: String
    let isReceiptPrinter: Bool

    init(id: String, name: String, isReceiptPrinter: Bool) {
        self.id = id; self.name = name; self.isReceiptPrinter = isReceiptPrinter
    }

    init(json: [String: Any]) {
        self.id = stringId(json["id"])
        self.name = (json["name"] as? String) ?? ""
        self.isReceiptPrinter = (json["isReceiptPrinter"] as? Bool) ?? false
    }
}
