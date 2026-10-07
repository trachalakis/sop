import SwiftUI

struct UpdateOrderView: View {
    @State var model: UpdateOrderViewModel
    let onFinished: () -> Void

    var body: some View {
        NavigationStack {
            Group {
                switch model.loadState {
                case .loading:
                    ProgressView()
                case .failed(let message):
                    VStack(spacing: 8) {
                        Text(message)
                        Button("Δοκιμάστε ξανά") { Task { await model.load() } }.buttonStyle(.bordered)
                    }
                case .loaded:
                    content
                }
            }
            .navigationTitle("Παραγγελία")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .topBarLeading) { Button("Άκυρο") { onFinished() } }
                ToolbarItem(placement: .topBarTrailing) {
                    Button { Task { await model.save() } } label: {
                        if model.isSaving { ProgressView() } else { Text("Αποθήκευση").bold() }
                    }
                    .disabled(model.isSaving)
                }
            }
            .task { await model.load() }
            .onChange(of: model.didSave) { _, saved in if saved { onFinished() } }
            .alert("Σφάλμα", isPresented: Binding(get: { model.saveError != nil }, set: { if !$0 { model.saveError = nil } })) {
                Button("OK", role: .cancel) { model.saveError = nil }
            } message: { Text(model.saveError ?? "") }
        }
    }

    @ViewBuilder private var content: some View {
        if model.order.table == nil {
            TablePickerView(tables: model.tables, isOccupied: { model.isTableOccupied($0) }, onPick: { model.order.table = $0 })
        } else if model.order.adults == nil {
            CoversPickerView(title: "Ενήλικες", range: Array(1...25)) { model.order.adults = $0 }
        } else if model.order.minors == nil {
            CoversPickerView(title: "Aνήλικοι", range: Array(0...25)) { model.order.minors = $0 }
        } else {
            UpdateOrderBuilderView(model: model)
        }
    }
}

private struct UpdateOrderBuilderView: View {
    @Bindable var model: UpdateOrderViewModel
    @State private var showSectionPicker = false
    @State private var optionsItem: MenuItem?
    @State private var editingNew: DraftOrderEntry?
    @State private var showNotes = false
    @State private var cancelTarget: LoadedOrderEntry?
    @State private var cancelReason = ""
    @State private var discountTarget: LoadedOrderEntry?
    @State private var transferTarget: LoadedOrderEntry?

    var body: some View {
        VStack(spacing: 0) {
            breadcrumb
            List {
                if !model.newEntries.isEmpty {
                    Section("Νέα") {
                        ForEach(0...6, id: \.self) { bucket in
                            ForEach(model.newGroupEntries(forTiming: bucket)) { entry in
                                NewEntryRow(model: model, entry: entry) { editingNew = entry }
                            }
                        }
                    }
                }
                ForEach(model.order.groups) { group in
                    Section(group.createdAt) {
                        ForEach(0...6, id: \.self) { bucket in
                            ForEach(model.existingEntries(group, timing: bucket)) { entry in
                                ExistingEntryRow(model: model,
                                                 entry: entry,
                                                 onCancel: { cancelTarget = entry; cancelReason = "" },
                                                 onDiscount: { discountTarget = entry })
                            }
                        }
                    }
                }
            }
            .listStyle(.plain)
        }
        .safeAreaInset(edge: .top) {
            HStack {
                Button("Προσθήκη") { showSectionPicker = true }.buttonStyle(.borderedProminent)
                Button("Σχόλια") { showNotes = true }.buttonStyle(.bordered)
            }
            .padding(8).frame(maxWidth: .infinity).background(.bar)
        }
        .sheet(isPresented: $showSectionPicker) {
            MenuSectionPickerView(menuSections: model.menuSections,
                onPickItem: { item in showSectionPicker = false; handlePick(item) },
                onOptionsItem: { item in showSectionPicker = false; optionsItem = item })
        }
        .sheet(item: $optionsItem) { item in
            ItemOptionsView(menuItem: item, defaultTiming: model.timing, defaultFamily: model.family,
                onAdd: { weight, extras, timing, family, notes in
                    model.addNewEntry(menuItem: item, timing: timing, family: family, notes: notes, extras: extras, weight: weight)
                    optionsItem = nil
                },
                onCancel: { optionsItem = nil })
        }
        .sheet(item: $editingNew) { entry in
            NewEntryEditView(model: model, entry: entry) { editingNew = nil }
        }
        .sheet(isPresented: $showNotes) {
            OrderNotesView(notes: $model.newGroupNotes) { showNotes = false }
        }
        .sheet(item: $discountTarget) { entry in
            DiscountView(model: model, entry: entry,
                         onTransfer: { discountTarget = nil; transferTarget = entry },
                         onDone: { discountTarget = nil })
        }
        .sheet(item: $transferTarget) { entry in
            TransferView(model: model, entry: entry) { transferTarget = nil }
        }
        .alert("Λόγος ακύρωσης", isPresented: Binding(get: { cancelTarget != nil }, set: { if !$0 { cancelTarget = nil } })) {
            TextField("Λόγος", text: $cancelReason)
            Button("Ok") { if let e = cancelTarget, !cancelReason.isEmpty { model.cancelExisting(e, reason: cancelReason) }; cancelTarget = nil }
            Button("Άκυρο", role: .cancel) { cancelTarget = nil }
        }
    }

    private func handlePick(_ item: MenuItem) {
        if item.priceUnit == "kg" || !item.extras.isEmpty {
            optionsItem = item
        } else {
            model.addNewEntry(menuItem: item, timing: model.timing, family: model.family, notes: "", extras: [], weight: nil)
        }
    }

    private var breadcrumb: some View {
        HStack {
            Button(model.order.table?.name ?? "—") { model.order.table = nil }
            Text("/")
            Button("\(model.order.adults ?? 0)") { model.order.adults = nil }
            Text("/")
            Button("\(model.order.minors ?? 0)") { model.order.minors = nil }
            Spacer()
            Text(String(format: "€%.1f", model.totalPrice)).bold()
        }
        .font(.subheadline).padding(.horizontal).padding(.vertical, 6)
    }
}

private struct NewEntryRow: View {
    @Bindable var model: UpdateOrderViewModel
    let entry: DraftOrderEntry
    let onTap: () -> Void

    var body: some View {
        VStack(alignment: .leading, spacing: 2) {
            HStack {
                Text("\(entry.quantity) × \(entry.menuItem.nameEl)")
                Spacer()
                Text(String(format: "€%.1f", model.entryPrice(entry))).foregroundStyle(.secondary)
                Button { model.decrementNew(entry) } label: { Image(systemName: "minus") }.buttonStyle(.bordered)
                Button { model.incrementNew(entry) } label: { Image(systemName: "plus") }.buttonStyle(.bordered)
            }
            detailLines
        }
        .contentShape(Rectangle())
        .onTapGesture(perform: onTap)
    }

    @ViewBuilder private var detailLines: some View {
        let hasWeight = (entry.weight ?? 0) > 0
        if hasWeight || model.orderHasManyFamilies {
            HStack(spacing: 4) {
                if hasWeight { Text("βάρος \(entry.weight ?? 0)gr").font(.caption) }
                if model.orderHasManyFamilies { Text("οικογένεια \(entry.family)").font(.caption) }
            }.foregroundStyle(.secondary)
        }
        if !entry.extras.isEmpty { Text(entry.extras.map(\.name).joined(separator: " / ")).font(.caption).foregroundStyle(.secondary) }
        if !entry.notes.isEmpty { Text(entry.notes).font(.caption).foregroundStyle(.secondary) }
    }
}

private struct ExistingEntryRow: View {
    @Bindable var model: UpdateOrderViewModel
    let entry: LoadedOrderEntry
    let onCancel: () -> Void
    let onDiscount: () -> Void

    var body: some View {
        VStack(alignment: .leading, spacing: 2) {
            HStack {
                Text("\(entry.quantity) × \(entry.menuItem.nameEl)")
                Button { onDiscount() } label: { Text(String(format: "€%.1f", model.entryPrice(entry))).foregroundStyle(.blue) }
                    .buttonStyle(.plain)
                Spacer()
                Button { onCancel() } label: { Image(systemName: "minus") }.buttonStyle(.bordered).disabled(entry.quantity == 0)
                Button { model.incrementExisting(entry) } label: { Image(systemName: "plus") }.buttonStyle(.bordered)
            }
            let hasWeight = (entry.weight ?? 0) > 0
            if hasWeight || model.orderHasManyFamilies {
                HStack(spacing: 4) {
                    if hasWeight { Text("βάρος \(entry.weight ?? 0)gr").font(.caption) }
                    if model.orderHasManyFamilies { Text("οικογένεια \(entry.family)").font(.caption) }
                }.foregroundStyle(.secondary)
            }
            if !entry.extras.isEmpty { Text(entry.extras.map(\.name).joined(separator: " / ")).font(.caption).foregroundStyle(.secondary) }
            if !entry.notes.isEmpty { Text(entry.notes).font(.caption).foregroundStyle(.secondary) }
            ForEach(Array(entry.cancellations.enumerated()), id: \.offset) { _, c in
                Text(c.cancellationReason).font(.caption).foregroundStyle(.red)
            }
            if entry.discount > 0 {
                Text(entry.discountReason == "ON_THE_HOUSE" ? "Κέρασμα από μαγαζί (-€\(String(format: "%.1f", entry.discount)))" : "-€\(String(format: "%.1f", entry.discount))")
                    .font(.caption).foregroundStyle(.red)
            }
        }
    }
}

private struct NewEntryEditView: View {
    @Bindable var model: UpdateOrderViewModel
    let entry: DraftOrderEntry
    let onDone: () -> Void
    @State private var family = 1
    @State private var notes = ""
    @State private var discountText = ""

    var body: some View {
        NavigationStack {
            Form {
                Section("Οικογένεια") { Picker("Οικογένεια", selection: $family) { ForEach(1...25, id: \.self) { Text("\($0)") } } }
                Section("Έκπτωση") { TextField("0", text: $discountText).keyboardType(.decimalPad) }
                Section("Σχόλια") { TextField("Σχόλια", text: $notes, axis: .vertical).lineLimit(2...4) }
                Section { Button("Διαγραφή", role: .destructive) { model.deleteNew(entry); onDone() } }
            }
            .navigationTitle(entry.menuItem.nameEl)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .topBarTrailing) {
                    Button("Ok") {
                        model.updateNewEntry(entry, family: family, notes: notes, discount: Double(discountText) ?? 0)
                        onDone()
                    }
                }
            }
            .onAppear { family = entry.family; notes = entry.notes; discountText = entry.discount == 0 ? "" : String(entry.discount) }
        }
    }
}

private struct DiscountView: View {
    @Bindable var model: UpdateOrderViewModel
    let entry: LoadedOrderEntry
    let onTransfer: () -> Void
    let onDone: () -> Void
    @State private var discountText = ""

    var body: some View {
        NavigationStack {
            Form {
                Section("Έκπτωση (€)") {
                    TextField("0", text: $discountText).keyboardType(.decimalPad)
                    Button("Μάγαζι") { model.onTheHouse(entry); onDone() }
                }
                Section { Button("Μεταφορά") { onTransfer() } }
            }
            .navigationTitle(entry.menuItem.nameEl)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .topBarLeading) { Button("Άκυρο") { onDone() } }
                ToolbarItem(placement: .topBarTrailing) {
                    Button("Ok") { model.applyDiscount(entry, amount: Double(discountText) ?? 0, reason: nil); onDone() }
                }
            }
            .onAppear { discountText = entry.discount == 0 ? "" : String(entry.discount) }
        }
    }
}

private struct TransferView: View {
    @Bindable var model: UpdateOrderViewModel
    let entry: LoadedOrderEntry
    let onDone: () -> Void

    var body: some View {
        NavigationStack {
            List(model.activeOrders.filter { $0.id != model.order.id }) { target in
                Button(target.table?.name ?? "—") {
                    Task { await model.transfer(entry, toOrderId: target.id); onDone() }
                }
            }
            .navigationTitle("Μεταφορά σε τραπέζι")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar { ToolbarItem(placement: .topBarTrailing) { Button("Πίσω") { onDone() } } }
        }
    }
}
