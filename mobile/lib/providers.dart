import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'core/app_config.dart';
import 'core/dev_http_client.dart';
import 'core/graphql_client.dart';
import 'data/token_store.dart';
import 'features/auth/auth_repository.dart';
import 'features/auth/auth_controller.dart';
import 'features/orders/orders_repository.dart';
import 'features/orders/menu_repository.dart';
import 'features/orders/update_order_controller.dart';

final graphQlClientProvider = Provider<GraphQlClient>(
  (ref) => GraphQlClient(
    baseUrl: AppConfig.baseUrl,
    httpClient: devHttpClientOrNull(),
  ),
);

final tokenStoreProvider = Provider<TokenStore>((ref) => SecureTokenStore());

final authRepositoryProvider = Provider<AuthRepository>(
  (ref) => AuthRepository(ref.watch(graphQlClientProvider), ref.watch(tokenStoreProvider)),
);

final authControllerProvider =
    NotifierProvider<AuthController, AuthState>(AuthController.new);

final ordersRepositoryProvider = Provider<OrdersRepository>(
  (ref) => OrdersRepository(ref.watch(graphQlClientProvider), ref.watch(tokenStoreProvider)),
);

final menuRepositoryProvider = Provider<MenuRepository>(
  (ref) => MenuRepository(ref.watch(graphQlClientProvider), ref.watch(tokenStoreProvider)),
);

final updateOrderControllerProvider = NotifierProvider.autoDispose
    .family<UpdateOrderController, UpdateOrderState, String>(
  UpdateOrderController.new,
);
