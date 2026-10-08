import SwiftUI

struct OrderListView: View {
    @Bindable var auth: AuthViewModel
    @State var model: OrderListViewModel
    let makeCreateOrderModel: () -> CreateOrderViewModel
    let makeUpdateOrderModel: (String) -> UpdateOrderViewModel
    let makePaymentModel: (String) -> PaymentViewModel
    let makePrintReceiptModel: (String) -> PrintReceiptViewModel
    @State private var creatingOrder = false
    @State private var updatingOrderId: String?
    @State private var payingOrderId: String?
    @State private var printingOrderId: String?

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
                                    Text(order.isTakeAway ? "Take away" : (order.table?.name ?? ""))
                                    Spacer()
                                    Text(String(format: "€%.2f", order.price)).foregroundStyle(.secondary)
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
            .navigationTitle("Παραγγελίες")
            .toolbar {
                ToolbarItem(placement: .topBarLeading) {
                    Button { creatingOrder = true } label: { Image(systemName: "plus") }
                }
                ToolbarItem(placement: .topBarTrailing) {
                    Button("Έξοδος") { Task { await auth.logout() } }
                }
            }
            .task { await model.load() }
            .fullScreenCover(isPresented: $creatingOrder) {
                CreateOrderView(model: makeCreateOrderModel()) {
                    creatingOrder = false
                    Task { await model.load() }
                }
            }
            .fullScreenCover(item: $updatingOrderId) { orderId in
                UpdateOrderView(model: makeUpdateOrderModel(orderId)) {
                    updatingOrderId = nil
                    Task { await model.load() }
                }
            }
            .fullScreenCover(item: $payingOrderId) { orderId in
                PaymentView(model: makePaymentModel(orderId)) {
                    payingOrderId = nil
                    Task { await model.load() }
                }
            }
            .fullScreenCover(item: $printingOrderId) { orderId in
                PrintReceiptView(model: makePrintReceiptModel(orderId)) {
                    printingOrderId = nil
                    Task { await model.load() }
                }
            }
        }
    }
}

extension String: Identifiable { public var id: String { self } }
