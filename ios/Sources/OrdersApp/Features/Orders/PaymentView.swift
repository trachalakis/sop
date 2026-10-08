import SwiftUI

struct PaymentView: View {
    @State var model: PaymentViewModel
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
            .navigationTitle("Πληρωμή")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .topBarLeading) {
                    Button("Άκυρο") { onFinished() }
                }
                ToolbarItem(placement: .topBarTrailing) {
                    Button {
                        Task { await model.pay() }
                    } label: {
                        if model.isSaving { ProgressView() } else { Text("Πληρωμή").bold() }
                    }
                    .disabled(model.isSaving || model.selectedEntryIds.isEmpty)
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
        VStack(spacing: 0) {
            breadcrumb
            if model.orderFamilies.count > 1 { familyButtons }
            List {
                ForEach(model.order.groups) { group in
                    Section {
                        ForEach(0...6, id: \.self) { bucket in
                            let entries = group.entries.filter { $0.timing == bucket }
                            ForEach(entries) { entry in
                                PaymentEntryRow(model: model, entry: entry)
                            }
                        }
                    } header: {
                        Text(groupHeader(group))
                    }
                }
            }
            .listStyle(.plain)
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

    private var familyButtons: some View {
        ScrollView(.horizontal, showsIndicators: false) {
            HStack(spacing: 8) {
                Button("Όλα") { model.toggleAll() }
                    .buttonStyle(.bordered)
                    .tint(model.allSelected ? .accentColor : .secondary)
                ForEach(model.orderFamilies, id: \.self) { family in
                    Button("Οικογένεια \(family)") { model.selectFamily(family) }
                        .buttonStyle(.bordered)
                        .tint(model.entriesBelongTo(family) ? .accentColor : .secondary)
                }
            }
            .padding(.horizontal)
            .padding(.bottom, 6)
        }
    }
}

private struct PaymentEntryRow: View {
    @Bindable var model: PaymentViewModel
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
            if entry.isPaid {
                Image(systemName: "checkmark.seal.fill").foregroundStyle(.green)
            } else {
                Image(systemName: model.isSelected(entry) ? "checkmark.square.fill" : "square")
                    .foregroundStyle(model.isSelected(entry) ? Color.accentColor : .secondary)
            }
        }
        .foregroundStyle(entry.isPaid ? .secondary : .primary)
        .contentShape(Rectangle())
        .onTapGesture { model.toggle(entry) }
    }
}
