import SwiftUI

struct RootView: View {
    @Bindable var auth: AuthViewModel
    let makeOrderListModel: () -> OrderListViewModel
    let makeCreateOrderModel: () -> CreateOrderViewModel
    let makeUpdateOrderModel: (String) -> UpdateOrderViewModel

    var body: some View {
        switch auth.state {
        case .authenticated:
            OrderListView(auth: auth, model: makeOrderListModel(), makeCreateOrderModel: makeCreateOrderModel, makeUpdateOrderModel: makeUpdateOrderModel)
        case .unauthenticated:
            LoginView(auth: auth)
        case .unknown, .loading:
            ProgressView()
        }
    }
}
