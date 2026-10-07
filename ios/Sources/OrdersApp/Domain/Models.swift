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

    init(id: UUID = UUID(), menuItem: MenuItem, quantity: Int, family: Int, timing: Int, notes: String, weight: Int?, extras: [Extra]) {
        self.id = id; self.menuItem = menuItem; self.quantity = quantity; self.family = family
        self.timing = timing; self.notes = notes; self.weight = weight; self.extras = extras
    }
}

struct DraftOrder: Equatable {
    var table: RestaurantTable?
    var adults: Int?
    var minors: Int?
    var notes: String
    var entries: [DraftOrderEntry]
}
