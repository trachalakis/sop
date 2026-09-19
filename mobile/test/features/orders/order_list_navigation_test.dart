import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:orders_app/domain/models.dart';
import 'package:orders_app/features/orders/order_list_screen.dart';
import 'package:orders_app/features/orders/orders_providers.dart';
import 'package:orders_app/features/orders/update_order_controller.dart';
import 'package:orders_app/providers.dart';

// Keep the update screen from doing real work when navigated to: force its
// controller into a simple loading state for any order id.
class _LoadingController extends UpdateOrderController {
  @override
  UpdateOrderState build(String orderId) => const UpdateOrderLoading();
}

void main() {
  testWidgets('tapping an order navigates to the update screen', (tester) async {
    final orders = [
      OrderSummary(id: '5', status: 'OPEN', price: 12.0, createdAt: DateTime(2026, 9, 18), table: const RestaurantTable(id: '3', name: 'A3')),
    ];

    await tester.pumpWidget(ProviderScope(
      overrides: [
        activeOrdersProvider.overrideWith((ref) async => orders),
        updateOrderControllerProvider.overrideWith(() => _LoadingController()),
      ],
      child: const MaterialApp(home: OrderListScreen()),
    ));
    await tester.pumpAndSettle();

    await tester.tap(find.text('A3'));
    // Not pumpAndSettle: the update screen's loading state renders an
    // indeterminate CircularProgressIndicator, whose animation never
    // settles. Pump once for the tap, then advance past the push
    // transition explicitly.
    await tester.pump();
    await tester.pump(const Duration(seconds: 1));

    // The update screen's loading spinner is now shown (we've left the list).
    expect(find.byType(OrderListScreen), findsNothing);
    expect(find.byType(CircularProgressIndicator), findsOneWidget);
  });
}
