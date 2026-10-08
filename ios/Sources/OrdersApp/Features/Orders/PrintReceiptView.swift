import SwiftUI

struct PrintReceiptView: View {
    @State var model: PrintReceiptViewModel
    let onFinished: () -> Void

    init(model: PrintReceiptViewModel, onFinished: @escaping () -> Void) {
        _model = State(initialValue: model)
        self.onFinished = onFinished
    }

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
            .navigationTitle("Εκτύπωση")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .topBarLeading) {
                    Button("Άκυρο") { onFinished() }
                }
            }
            .task { await model.load() }
            .onChange(of: model.didPrint) { _, printed in if printed { onFinished() } }
            .alert("Σφάλμα", isPresented: Binding(get: { model.printError != nil }, set: { if !$0 { model.printError = nil } })) {
                Button("OK", role: .cancel) { model.printError = nil }
            } message: { Text(model.printError ?? "") }
        }
    }

    @ViewBuilder private var content: some View {
        VStack(spacing: 0) {
            breadcrumb
            languagePicker
            if model.orderHasManyFamilies { familyButtons }
            List {
                ForEach(model.order.groups) { group in
                    Section {
                        ForEach(model.timings, id: \.self) { timing in
                            ForEach(model.entries(in: group, timing: timing)) { entry in
                                PrintEntryRow(model: model, entry: entry)
                            }
                        }
                    } header: {
                        Text(groupHeader(group))
                    }
                }
            }
            .listStyle(.plain)
            printerControl
        }
    }

    private func groupHeader(_ group: LoadedEntryGroup) -> String {
        let time = group.createdAt.count >= 16
            ? String(group.createdAt[group.createdAt.index(group.createdAt.startIndex, offsetBy: 11)..<group.createdAt.index(group.createdAt.startIndex, offsetBy: 16)])
            : group.createdAt
        return group.notes.isEmpty ? time : "\(time) / \(group.notes)"
    }

    private var breadcrumb: some View {
        HStack {
            Text("\(model.order.table?.name ?? "—") / \(model.order.adults ?? 0) / \(model.order.minors ?? 0)")
            Spacer()
            Text(String(format: "€%.1f", model.totalPrice)).bold()
        }
        .font(.subheadline)
        .padding(.horizontal)
        .padding(.vertical, 6)
    }

    private var languagePicker: some View {
        Picker("Γλώσσα", selection: $model.isoCode) {
            Text("Ελληνικά").tag("el")
            Text("English").tag("en")
        }
        .pickerStyle(.segmented)
        .padding(.horizontal)
        .padding(.bottom, 6)
    }

    private var familyButtons: some View {
        ScrollView(.horizontal, showsIndicators: false) {
            HStack(spacing: 8) {
                Button("Όλες") { model.toggleAll() }
                    .buttonStyle(.bordered)
                    .tint(model.allFamiliesSelected ? Color.accentColor : Color.secondary)
                ForEach(model.orderFamilies, id: \.self) { family in
                    Button("Οικογένεια \(family)") { model.toggleFamily(family) }
                        .buttonStyle(.bordered)
                        .tint(model.isFamilySelected(family) ? Color.accentColor : Color.secondary)
                }
            }
            .padding(.horizontal)
            .padding(.bottom, 6)
        }
    }

    private var printDisabled: Bool {
        model.selectedFamilies.isEmpty || model.isPrinting
    }

    @ViewBuilder private var printerControl: some View {
        VStack(spacing: 6) {
            if model.printers.isEmpty {
                Text("Δεν υπάρχει εκτυπωτής.").font(.caption).foregroundStyle(.secondary)
                Button("Εκτύπωση") {}
                    .buttonStyle(.borderedProminent)
                    .disabled(true)
            } else if model.printers.count == 1 {
                let printer = model.printers[0]
                Button {
                    Task { await model.print(printer: printer) }
                } label: {
                    if model.isPrinting { ProgressView() } else { Text(printer.name).bold() }
                }
                .buttonStyle(.borderedProminent)
                .disabled(printDisabled)
            } else {
                Menu {
                    ForEach(model.printers, id: \.name) { printer in
                        Button(printer.name) { Task { await model.print(printer: printer) } }
                    }
                } label: {
                    if model.isPrinting { ProgressView() } else { Text("Εκτύπωση").bold() }
                }
                .buttonStyle(.borderedProminent)
                .disabled(printDisabled)
            }
        }
        .padding()
    }
}

private struct PrintEntryRow: View {
    let model: PrintReceiptViewModel
    let entry: LoadedOrderEntry

    var body: some View {
        HStack(alignment: .top) {
            VStack(alignment: .leading, spacing: 2) {
                Text("\(entry.quantity) × \(entry.menuItem.nameEl)")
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
                ForEach(Array(entry.cancellations.enumerated()), id: \.offset) { _, c in
                    Text(c.cancellationReason).font(.caption).foregroundStyle(.red)
                }
            }
            Spacer()
            Text(String(format: "€%.1f", model.entryPrice(entry))).foregroundStyle(.secondary)
        }
    }
}
