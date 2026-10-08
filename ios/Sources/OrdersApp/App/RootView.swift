import SwiftUI

struct RootView: View {
    @Bindable var auth: AuthViewModel
    let makeOrderListModel: () -> OrderListViewModel
    let makeCreateOrderModel: () -> CreateOrderViewModel
    let makeUpdateOrderModel: (String) -> UpdateOrderViewModel
    let makePaymentModel: (String) -> PaymentViewModel
    let makePrintReceiptModel: (String) -> PrintReceiptViewModel

    var body: some View {
        switch auth.state {
        case .authenticated:
            OrderListView(auth: auth, model: makeOrderListModel(), makeCreateOrderModel: makeCreateOrderModel, makeUpdateOrderModel: makeUpdateOrderModel, makePaymentModel: makePaymentModel, makePrintReceiptModel: makePrintReceiptModel)
        case .unauthenticated:
            LoginView(auth: auth)
        case .unknown, .loading:
            ProgressView()
        }
    }
}
