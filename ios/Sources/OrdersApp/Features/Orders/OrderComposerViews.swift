import SwiftUI

struct TablePickerView: View {
    var title: String = "Τραπέζι"
    let tables: [RestaurantTable]
    let isOccupied: (RestaurantTable) -> Bool
    let onPick: (RestaurantTable) -> Void
    private let columns = [GridItem(.adaptive(minimum: 100), spacing: 8)]

    var body: some View {
        ScrollView {
            Text(title).font(.headline).padding(.top)
            LazyVGrid(columns: columns, spacing: 8) {
                ForEach(tables, id: \.id) { table in
                    Button(table.name) { onPick(table) }
                        .buttonStyle(.bordered)
                        .frame(maxWidth: .infinity)
                        .disabled(isOccupied(table))
                }
            }.padding()
        }
    }
}

struct CoversPickerView: View {
    let title: String
    let range: [Int]
    let onPick: (Int) -> Void
    private let columns = [GridItem(.adaptive(minimum: 70), spacing: 8)]

    var body: some View {
        ScrollView {
            Text(title).font(.headline).padding(.top)
            LazyVGrid(columns: columns, spacing: 8) {
                ForEach(range, id: \.self) { n in
                    Button("\(n)") { onPick(n) }
                        .buttonStyle(.bordered)
                        .frame(maxWidth: .infinity)
                }
            }.padding()
        }
    }
}

struct MenuSectionPickerView: View {
    let menuSections: [MenuSection]
    let onPickItem: (MenuItem) -> Void
    let onOptionsItem: (MenuItem) -> Void
    @State private var activeSection: MenuSection?

    var body: some View {
        NavigationStack {
            List {
                if let section = activeSection {
                    ForEach(section.menuItems) { item in
                        HStack {
                            Button { onPickItem(item) } label: {
                                HStack {
                                    Text(item.nameEl)
                                    if item.priceUnit == "kg" {
                                        Text(String(format: "(€%.2f/Kg)", item.price)).foregroundStyle(.secondary)
                                    } else {
                                        Text(String(format: "(€%.2f)", item.price)).foregroundStyle(.secondary)
                                    }
                                    Spacer()
                                    if item.trackAvailableQuantity && item.availableQuantity <= 7 {
                                        Text("\(item.availableQuantity)")
                                            .font(.caption).padding(.horizontal, 6).padding(.vertical, 2)
                                            .background(.red, in: Capsule()).foregroundStyle(.white)
                                    }
                                }
                            }
                            .disabled(item.trackAvailableQuantity && item.availableQuantity == 0)
                            Spacer()
                            Button { onOptionsItem(item) } label: { Image(systemName: "ellipsis") }
                                .buttonStyle(.borderless)
                                .disabled(item.trackAvailableQuantity && item.availableQuantity == 0)
                        }
                    }
                } else {
                    ForEach(menuSections) { section in
                        Button(section.name) { activeSection = section }
                    }
                }
            }
            .navigationTitle(activeSection?.name ?? "Επιλογή κατηγορίας")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                if activeSection != nil {
                    ToolbarItem(placement: .topBarLeading) { Button("Πίσω") { activeSection = nil } }
                }
            }
        }
    }
}

struct ItemOptionsView: View {
    let menuItem: MenuItem
    let defaultTiming: Int
    let defaultFamily: Int
    let onAdd: (_ weight: Int?, _ extras: [Extra], _ timing: Int, _ family: Int, _ notes: String) -> Void
    let onCancel: () -> Void

    @State private var weightText = ""
    @State private var selectedExtras: [Extra] = []
    @State private var timing = 1
    @State private var family = 1
    @State private var notes = ""

    private var forcedTiming: Bool { menuItem.isBread || menuItem.isDrink }
    private var okDisabled: Bool { menuItem.priceUnit == "kg" && (Int(weightText) ?? 0) <= 0 }

    var body: some View {
        NavigationStack {
            Form {
                if menuItem.priceUnit == "kg" {
                    Section("Βάρος (γρ)") {
                        TextField("500", text: $weightText).keyboardType(.numberPad)
                    }
                }
                if !menuItem.extras.isEmpty {
                    Section("Επιλογές") {
                        ForEach(menuItem.extras) { extra in
                            Button { toggle(extra) } label: {
                                HStack {
                                    Image(systemName: selectedExtras.contains(extra) ? "checkmark.square" : "square")
                                    Text(extra.name)
                                    if extra.price != 0 { Text(String(format: "(€%.2f)", extra.price)).foregroundStyle(.secondary) }
                                }
                            }
                        }
                    }
                }
                if !forcedTiming {
                    Section("Χρόνος") {
                        Picker("Χρόνος", selection: $timing) { ForEach(1...5, id: \.self) { Text("\($0)") } }
                    }
                }
                Section("Οικογένεια") {
                    Picker("Οικογένεια", selection: $family) { ForEach(1...25, id: \.self) { Text("\($0)") } }
                }
                Section("Σχόλια") {
                    TextField("Σχόλια", text: $notes, axis: .vertical).lineLimit(2...4)
                }
            }
            .navigationTitle(menuItem.nameEl)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .topBarLeading) { Button("Πίσω") { onCancel() } }
                ToolbarItem(placement: .topBarTrailing) {
                    Button("Ok") {
                        let weight = menuItem.priceUnit == "kg" ? Int(weightText) : nil
                        onAdd(weight, selectedExtras, timing, family, notes)
                    }
                    .disabled(okDisabled)
                }
            }
            .onAppear { timing = defaultTiming; family = defaultFamily }
        }
    }

    private func toggle(_ extra: Extra) {
        if let i = selectedExtras.firstIndex(of: extra) { selectedExtras.remove(at: i) }
        else { selectedExtras.append(extra) }
    }
}

struct OrderNotesView: View {
    @Binding var notes: String
    let onDone: () -> Void
    private let presets = ["!!!ΠΡΟΣΟΧΗ!!!", "Ότι βγαίνει πάει", "Όλα μαζί", "Πρώτα δεύτερα μαζί", "Κυρίως μαζί"]

    var body: some View {
        NavigationStack {
            Form {
                Section { ForEach(presets, id: \.self) { preset in Button(preset) { notes = preset } } }
                Section("Σχόλια") { TextField("Σχόλια", text: $notes, axis: .vertical).lineLimit(3...6) }
            }
            .navigationTitle("Σχόλια")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar { ToolbarItem(placement: .topBarTrailing) { Button("Κλείσιμο") { onDone() } } }
        }
    }
}
