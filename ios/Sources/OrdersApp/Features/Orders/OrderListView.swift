import SwiftUI

struct OrderListView: View {
    @Bindable var auth: AuthViewModel
    @State var model: OrderListViewModel
    let makeCreateOrderModel: () -> CreateOrderViewModel
    @State private var creatingOrder = false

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
                            HStack {
                                Text(order.isTakeAway ? "Take away" : (order.table?.name ?? ""))
                                Spacer()
                                Text(String(format: "€%.2f", order.price)).foregroundStyle(.secondary)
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
        }
    }
}
