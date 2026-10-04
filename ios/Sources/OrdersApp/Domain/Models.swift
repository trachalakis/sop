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
