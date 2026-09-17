import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:orders_app/domain/models.dart';
import 'package:orders_app/features/orders/order_list_screen.dart';
import 'package:orders_app/features/orders/orders_providers.dart';

void main() {
  testWidgets('renders active orders', (tester) async {
    final orders = [
      OrderSummary(id: '1', status: 'OPEN', price: 12.0, createdAt: DateTime(2026, 9, 17, 12), table: const RestaurantTable(id: '2', name: 'B2')),
      OrderSummary(id: '2', status: 'OPEN', price: 7.5, createdAt: DateTime(2026, 9, 17, 12, 5), table: null),
    ];

    await tester.pumpWidget(ProviderScope(
      overrides: [
        activeOrdersProvider.overrideWith((ref) async => orders),
      ],
      child: const MaterialApp(home: OrderListScreen()),
    ));
    await tester.pumpAndSettle();

    expect(find.text('B2'), findsOneWidget);
    expect(find.textContaining('Take away'), findsOneWidget);
  });

  testWidgets('shows an error with a retry button on failure', (tester) async {
    await tester.pumpWidget(ProviderScope(
      overrides: [
        activeOrdersProvider.overrideWith((ref) async => throw Exception('offline')),
      ],
      child: const MaterialApp(home: OrderListScreen()),
    ));
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('orders-retry')), findsOneWidget);
  });
}
