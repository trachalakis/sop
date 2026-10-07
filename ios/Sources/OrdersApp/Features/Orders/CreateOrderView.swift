import SwiftUI

struct CreateOrderView: View {
    @State var model: CreateOrderViewModel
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
                        Button("Δοκιμάστε ξανά") { Task { await model.load() } }
                            .buttonStyle(.bordered)
                    }
                case .loaded:
                    content
                }
            }
            .navigationTitle("Νέα παραγγελία")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .topBarLeading) {
                    Button("Άκυρο") { onFinished() }
                }
                ToolbarItem(placement: .topBarTrailing) {
                    Button {
                        Task { await model.save() }
                    } label: {
                        if model.isSaving { ProgressView() } else { Text("Αποθήκευση").bold() }
                    }
                    .disabled(model.isSaving || model.draft.entries.isEmpty)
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
        if model.draft.table == nil {
            TablePickerView(tables: model.tables, isOccupied: { model.isTableOccupied($0) }, onPick: { model.draft.table = $0 })
        } else if model.draft.adults == nil {
            CoversPickerView(title: "Ενήλικες", range: Array(1...25)) { model.draft.adults = $0 }
        } else if model.draft.minors == nil {
            CoversPickerView(title: "Aνήλικοι", range: Array(0...25)) { model.draft.minors = $0 }
        } else {
            OrderBuilderView(model: model)
        }
    }
}

private struct OrderBuilderView: View {
    @Bindable var model: CreateOrderViewModel
    @State private var showSectionPicker = false
    @State private var optionsItem: MenuItem?
    @State private var editingEntry: DraftOrderEntry?
    @State private var showNotes = false

    var body: some View {
        VStack(spacing: 0) {
            breadcrumb
            List {
                ForEach(0...6, id: \.self) { bucket in
                    let entries = model.entries(forTiming: bucket)
                    if !entries.isEmpty {
                        Section {
                            ForEach(entries) { entry in
                                OrderEntryRow(model: model, entry: entry) { editingEntry = entry }
                            }
                        }
                    }
                }
            }
            .listStyle(.plain)
        }
        .safeAreaInset(edge: .top) {
            HStack {
                Button("Προσθήκη") { showSectionPicker = true }
                    .buttonStyle(.borderedProminent)
                Button("Σχόλια") { showNotes = true }
                    .buttonStyle(.bordered)
            }
            .padding(8)
            .frame(maxWidth: .infinity)
            .background(.bar)
        }
        .sheet(isPresented: $showSectionPicker) {
            MenuSectionPickerView(menuSections: model.menuSections,
                onPickItem: { item in showSectionPicker = false; handlePick(item) },
                onOptionsItem: { item in showSectionPicker = false; optionsItem = item })
        }
        .sheet(item: $optionsItem) { item in
            ItemOptionsView(menuItem: item, defaultTiming: model.timing, defaultFamily: model.family,
                onAdd: { weight, extras, timing, family, notes in
                    model.addEntry(menuItem: item, timing: timing, family: family, notes: notes, extras: extras, weight: weight)
                    optionsItem = nil
                },
                onCancel: { optionsItem = nil })
        }
        .sheet(item: $editingEntry) { entry in
            EditEntryView(model: model, entry: entry) { editingEntry = nil }
        }
        .sheet(isPresented: $showNotes) {
            OrderNotesView(notes: $model.draft.notes) { showNotes = false }
        }
    }

    private func handlePick(_ item: MenuItem) {
        // kg items or items with extras need the options sheet; otherwise add directly.
        if item.priceUnit == "kg" || !item.extras.isEmpty {
            optionsItem = item
        } else {
            model.addEntry(menuItem: item, timing: model.timing, family: model.family, notes: "", extras: [], weight: nil)
        }
    }

    private var breadcrumb: some View {
        HStack {
            Button(model.draft.table?.name ?? "—") { model.draft.table = nil }
            Text("/")
            Button("\(model.draft.adults ?? 0)") { model.draft.adults = nil }
            Text("/")
            Button("\(model.draft.minors ?? 0)") { model.draft.minors = nil }
            Spacer()
            Text(String(format: "€%.1f", model.totalPrice)).bold()
        }
        .font(.subheadline)
        .padding(.horizontal)
        .padding(.vertical, 6)
    }
}

private struct OrderEntryRow: View {
    @Bindable var model: CreateOrderViewModel
    let entry: DraftOrderEntry
    let onTap: () -> Void

    var body: some View {
        VStack(alignment: .leading, spacing: 2) {
            HStack {
                Text("\(entry.quantity) × \(entry.menuItem.nameEl)")
                Spacer()
                Text(String(format: "€%.1f", model.entryPrice(entry))).foregroundStyle(.secondary)
                Button { model.decrementQuantity(entry) } label: { Image(systemName: "minus") }
                    .buttonStyle(.bordered)
                Button { model.incrementQuantity(entry) } label: { Image(systemName: "plus") }
                    .buttonStyle(.bordered)
            }
            let hasWeight = (entry.weight ?? 0) > 0
            if hasWeight || model.orderHasManyFamilies {
                HStack(spacing: 4) {
                    if hasWeight { Text("βάρος \(entry.weight ?? 0)gr").font(.caption) }
                    if model.orderHasManyFamilies { Text("οικογένεια \(entry.family)").font(.caption) }
                }.foregroundStyle(.secondary)
            }
            if !entry.extras.isEmpty {
                Text(entry.extras.map(\.name).joined(separator: " / ")).font(.caption).foregroundStyle(.secondary)
            }
            if !entry.notes.isEmpty {
                Text(entry.notes).font(.caption).foregroundStyle(.secondary)
            }
        }
        .contentShape(Rectangle())
        .onTapGesture(perform: onTap)
    }
}

private struct EditEntryView: View {
    @Bindable var model: CreateOrderViewModel
    let entry: DraftOrderEntry
    let onDone: () -> Void

    @State private var family = 1
    @State private var notes = ""

    var body: some View {
        NavigationStack {
            Form {
                Section("Οικογένεια") {
                    Picker("Οικογένεια", selection: $family) { ForEach(1...25, id: \.self) { Text("\($0)") } }
                }
                Section("Σχόλια") {
                    TextField("Σχόλια", text: $notes, axis: .vertical).lineLimit(2...4)
                }
                Section {
                    Button("Διαγραφή", role: .destructive) { model.deleteEntry(entry); onDone() }
                }
            }
            .navigationTitle(entry.menuItem.nameEl)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .topBarTrailing) {
                    Button("Ok") {
                        if let i = model.draft.entries.firstIndex(where: { $0.id == entry.id }) {
                            model.draft.entries[i].family = family
                            model.draft.entries[i].notes = notes
                        }
                        onDone()
                    }
                }
            }
            .onAppear { family = entry.family; notes = entry.notes }
        }
    }
}

