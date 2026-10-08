import SwiftUI

@main
struct OrdersAppApp: App {
    private let auth: AuthViewModel
    private let makeOrderListModel: () -> OrderListViewModel
    private let makeCreateOrderModel: () -> CreateOrderViewModel
    private let makeUpdateOrderModel: (String) -> UpdateOrderViewModel
    private let makePaymentModel: (String) -> PaymentViewModel
    private let makePrintReceiptModel: (String) -> PrintReceiptViewModel

    init() {
        let session = makeAppSession()
        let client = GraphQLClient(baseURL: AppConfig.baseURL, session: session)
        let tokenStore = KeychainTokenStore()
        let authService = AuthService(client: client, tokenStore: tokenStore)
        let authVM = AuthViewModel(service: authService)
        self.auth = authVM
        self.makeOrderListModel = {
            OrderListViewModel(
                service: OrdersService(client: client, tokenStore: tokenStore),
                onUnauthorized: { Task { await authVM.logout() } }
            )
        }
        self.makeCreateOrderModel = {
            CreateOrderViewModel(
                service: CreateOrderService(client: client, tokenStore: tokenStore),
                onUnauthorized: { Task { await authVM.logout() } }
            )
        }
        self.makeUpdateOrderModel = { orderId in
            UpdateOrderViewModel(
                orderId: orderId,
                service: UpdateOrderService(client: client, tokenStore: tokenStore),
                onUnauthorized: { Task { await authVM.logout() } }
            )
        }
        self.makePaymentModel = { orderId in
            PaymentViewModel(
                orderId: orderId,
                service: PaymentService(client: client, tokenStore: tokenStore),
                onUnauthorized: { Task { await authVM.logout() } }
            )
        }
        self.makePrintReceiptModel = { orderId in
            PrintReceiptViewModel(
                orderId: orderId,
                service: PrintReceiptService(client: client, tokenStore: tokenStore),
                payloadBuilder: ReceiptPayloadBuilder(),
                onUnauthorized: { Task { await authVM.logout() } }
            )
        }
    }

    var body: some Scene {
        WindowGroup {
            RootView(auth: auth, makeOrderListModel: makeOrderListModel, makeCreateOrderModel: makeCreateOrderModel, makeUpdateOrderModel: makeUpdateOrderModel, makePaymentModel: makePaymentModel, makePrintReceiptModel: makePrintReceiptModel)
                .onAppear { auth.restore() }
        }
    }
}
