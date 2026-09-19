import 'package:flutter_test/flutter_test.dart';
import 'package:orders_app/domain/menu.dart';
import 'package:orders_app/domain/order_detail.dart';
import 'package:orders_app/features/orders/update_order_controller.dart';

void main() {
  test('buildUpdateInput echoes order + existing quantities and adds new entries', () {
    final order = OrderDetail.fromJson({
      'id': '5', 'status': 'OPEN', 'adults': 2, 'minors': 1,
      'table': {'id': '3', 'name': 'A3'},
      'orderEntryGroups': [{'id': 'g1', 'orderEntries': [{
        'id': 'e1', 'quantity': 1, 'discount': 0.0, 'discountReason': 'x',
        'family': 1, 'timing': 1, 'notes': '', 'menuItemPrice': 3.5,
        'menuItem': {'id': 'm1', 'price': 3.5, 'priceUnit': 'each', 'translations': [{'name': 'Νερό', 'language': 'el'}]},
      }]}],
    });

    final input = buildUpdateInput(
      order: order,
      quantities: {'e1': 4},
      pending: [PendingEntry(menuItemId: 'm9', name: 'Ουζο', price: 5.0)..quantity = 2..family = 3],
    );

    final orderMap = input['order'] as Map<String, dynamic>;
    expect(orderMap['id'], '5');
    expect((orderMap['table'] as Map)['id'], '3');
    expect(orderMap['adults'], 2);
    final existing = ((orderMap['orderEntryGroups'] as List).first as Map)['orderEntries'] as List;
    expect((existing.first as Map)['id'], 'e1');
    expect((existing.first as Map)['quantity'], 4); // edited
    expect((existing.first as Map)['discount'], 0.0); // echoed
    expect((existing.first as Map)['discountReason'], 'x');
    expect((existing.first as Map)['orderEntryCancellations'], isEmpty);

    final newGroup = input['newOrderEntryGroup'] as Map<String, dynamic>;
    final newEntries = newGroup['orderEntries'] as List;
    expect(newEntries, hasLength(1));
    expect((newEntries.first as Map)['menuItem'], {'id': 'm9'});
    expect((newEntries.first as Map)['quantity'], 2);
    expect((newEntries.first as Map)['family'], 3);
    expect((newEntries.first as Map)['orderEntryExtras'], isEmpty);
    expect((newEntries.first as Map)['weight'], 0);
    expect((newEntries.first as Map)['discount'], 0);
  });

  test('addPending / setExistingQuantity mutate a ready draft', () {
    final order = OrderDetail.fromJson({
      'id': '5', 'status': 'OPEN', 'adults': 1, 'minors': 0,
      'table': {'id': '3', 'name': 'A3'},
      'orderEntryGroups': [{'id': 'g1', 'orderEntries': [{
        'id': 'e1', 'quantity': 1, 'discount': 0.0, 'discountReason': null,
        'family': 1, 'timing': 1, 'notes': '', 'menuItemPrice': 3.5,
        'menuItem': {'id': 'm1', 'price': 3.5, 'priceUnit': 'each', 'translations': [{'name': 'Νερό', 'language': 'el'}]},
      }]}],
    });
    var state = UpdateOrderReady(order: order, quantities: {'e1': 1}, pending: const []);

    state = state.withExistingQuantity('e1', 3);
    expect(state.quantities['e1'], 3);

    state = state.withPendingAdded(const MenuItemOption(id: 'm9', name: 'Ουζο', price: 5, priceUnit: 'each'));
    expect(state.pending.single.menuItemId, 'm9');
    expect(state.pending.single.quantity, 1);
  });
}
