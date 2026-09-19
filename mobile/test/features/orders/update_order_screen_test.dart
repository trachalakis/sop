import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:orders_app/domain/order_detail.dart';
import 'package:orders_app/features/orders/update_order_controller.dart';
import 'package:orders_app/features/orders/update_order_screen.dart';
import 'package:orders_app/providers.dart';

class _ReadyController extends UpdateOrderController {
  _ReadyController(this._order);
  final OrderDetail _order;
  @override
  UpdateOrderState build(String orderId) => UpdateOrderReady(
        order: _order,
        quantities: {
          for (final g in _order.groups)
            for (final e in g.entries) e.id: e.quantity,
        },
        pending: const [],
      );
}

OrderDetail _order() => OrderDetail.fromJson({
      'id': '5', 'status': 'OPEN', 'adults': 1, 'minors': 0,
      'table': {'id': '3', 'name': 'A3'},
      'orderEntryGroups': [{'id': 'g1', 'orderEntries': [{
        'id': 'e1', 'quantity': 2, 'discount': 0.0, 'discountReason': null,
        'family': 1, 'timing': 1, 'notes': '', 'menuItemPrice': 3.5,
        'menuItem': {'id': 'm1', 'price': 3.5, 'priceUnit': 'each', 'translations': [{'name': 'Νερό', 'language': 'el'}]},
      }]}],
    });

void main() {
  testWidgets('renders existing entries with quantity and a save button', (tester) async {
    await tester.pumpWidget(ProviderScope(
      overrides: [
        updateOrderControllerProvider.overrideWith(() => _ReadyController(_order())),
      ],
      child: const MaterialApp(home: UpdateOrderScreen(orderId: '5')),
    ));
    await tester.pump();

    expect(find.text('Νερό'), findsOneWidget);
    expect(find.byKey(const Key('qty-e1')), findsOneWidget);
    expect(find.text('2'), findsWidgets); // the quantity is shown
    expect(find.byKey(const Key('save-order')), findsOneWidget);
    expect(find.byKey(const Key('add-item')), findsOneWidget);
  });
}
