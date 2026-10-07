import SwiftUI

@main
struct OrdersAppApp: App {
    private let auth: AuthViewModel
    private let makeOrderListModel: () -> OrderListViewModel
    private let makeCreateOrderModel: () -> CreateOrderViewModel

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
    }

    var body: some Scene {
        WindowGroup {
            RootView(auth: auth, makeOrderListModel: makeOrderListModel, makeCreateOrderModel: makeCreateOrderModel)
                .onAppear { auth.restore() }
        }
    }
}
