import SwiftUI

struct OrderListView: View {
    @Bindable var auth: AuthViewModel
    @State var model: OrderListViewModel
    let makeCreateOrderModel: () -> CreateOrderViewModel
    let makeUpdateOrderModel: (String) -> UpdateOrderViewModel
    let makePaymentModel: (String) -> PaymentViewModel
    let makePrintReceiptModel: (String) -> PrintReceiptViewModel
    @State private var creatingOrder = false
    @State private var clickedGrid = false
    @State private var updatingOrderId: String?
    @State private var payingOrderId: String?
    @State private var printingOrderId: String?
    @Environment(\.scenePhase) private var scenePhase

    private var isAnyCoverPresented: Bool {
        creatingOrder || updatingOrderId != nil || payingOrderId != nil || printingOrderId != nil
    }

    /// Poll only while the list is the active, unobscured screen: no full-screen
    /// cover up and the app in the foreground.
    private var shouldPoll: Bool {
        scenePhase == .active && !isAnyCoverPresented
    }

    var body: some View {
        NavigationStack {
            Group {
                switch model.state {
                case .loading:
                    ProgressView()
                case .error(let message):
                    VStack(spacing: 8) {
                        Text(message)
                        Button("Δοκιμάστε ξανά") { Task { await model.load() } }
                            .buttonStyle(.bordered)
                    }
                case .loaded(let orders):
                    if orders.isEmpty {
                        Text("Καμία ανοιχτή παραγγελία")
                    } else {
                        List(orders) { order in
                            Button { updatingOrderId = order.id } label: {
                                HStack {
                                    Text(order.table?.name ?? "").font(.title)
                                    Text("/").foregroundStyle(.secondary).font(.title)
                                    Text(String(format: "€%.2f", order.price)).font(.title)
                                    Text("/").foregroundStyle(.secondary).font(.title)
                                    if let createdAt = order.createdAt {
                                        Text(OrderDateFormat.timeFormatter.string(from: createdAt)).font(.title)
                                    }
                                }
                                .contentShape(Rectangle())
                            }
                            .buttonStyle(.plain)
                            .swipeActions(edge: .trailing) {
                                Button("Πληρωμή") { payingOrderId = order.id }
                                    .tint(.green)
                                Button("Εκτύπωση") { printingOrderId = order.id }
                                    .tint(.blue)
                            }
                        }
                    }
                }
            }
            //.navigationTitle("Παραγγελίες")
            .toolbar {
                /*ToolbarItem(placement: .topBarLeading) {
                    Button { creatingOrder = true } label: { Image(systemName: "plus") }
                }*/
                ToolbarItem(placement: .topBarLeading) {
                    Button { clickedGrid = true } label: { Image(systemName: "square.grid.3x3") }
                }
                ToolbarItem(placement: .topBarTrailing) {
                    //Button("Έξοδος") { Task { await auth.logout() } }
                    Button { creatingOrder = true } label: { Image(systemName: "plus") }
                }
            }
            .task { await model.load() }
            .task(id: shouldPoll) {
                guard shouldPoll else { return }
                while !Task.isCancelled {
                    try? await Task.sleep(for: .seconds(5))
                    if Task.isCancelled { break }
                    await model.refresh()
                }
            }
            .fullScreenCover(isPresented: $creatingOrder) {
                CreateOrderView(model: makeCreateOrderModel()) {
                    creatingOrder = false
                    Task { await model.refresh() }
                }
            }
            .fullScreenCover(item: $updatingOrderId) { orderId in
                UpdateOrderView(model: makeUpdateOrderModel(orderId)) {
                    updatingOrderId = nil
                    Task { await model.refresh() }
                }
            }
            .fullScreenCover(item: $payingOrderId) { orderId in
                PaymentView(model: makePaymentModel(orderId)) {
                    payingOrderId = nil
                    Task { await model.refresh() }
                }
            }
            .fullScreenCover(item: $printingOrderId) { orderId in
                PrintReceiptView(model: makePrintReceiptModel(orderId)) {
                    printingOrderId = nil
                    Task { await model.refresh() }
                }
            }
        }
    }
}

extension String: Identifiable { public var id: String { self } }
