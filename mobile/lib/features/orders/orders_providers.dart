import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../domain/models.dart';
import '../../providers.dart';

final activeOrdersProvider =
    FutureProvider.autoDispose<List<OrderSummary>>(
  (ref) => ref.watch(ordersRepositoryProvider).fetchActiveOrders(),
);
