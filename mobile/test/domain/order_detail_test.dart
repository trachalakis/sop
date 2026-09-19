import 'package:flutter_test/flutter_test.dart';
import 'package:orders_app/domain/order_detail.dart';

void main() {
  test('localizedName prefers el, falls back to first', () {
    final tr = [
      {'name': 'Water', 'language': 'en'},
      {'name': 'Νερό', 'language': 'el'},
    ];
    expect(localizedName(tr), 'Νερό');
    expect(localizedName([{'name': 'Only', 'language': 'en'}]), 'Only');
    expect(localizedName(const []), '');
  });

  test('OrderDetail.fromJson parses groups, entries, menuItem name', () {
    final json = {
      'id': '12', 'status': 'OPEN', 'adults': 2, 'minors': 1,
      'table': {'id': '3', 'name': 'A3'},
      'orderEntryGroups': [
        {
          'id': 'g1',
          'orderEntries': [
            {
              'id': 'e1', 'quantity': 2, 'discount': 0.0, 'discountReason': null,
              'family': 1, 'timing': 1, 'notes': '', 'menuItemPrice': 3.5,
              'menuItem': {
                'id': 'm1', 'price': 3.5, 'priceUnit': 'each',
                'translations': [{'name': 'Νερό', 'language': 'el'}],
              },
            },
          ],
        },
      ],
    };

    final o = OrderDetail.fromJson(json);
    expect(o.id, '12');
    expect(o.adults, 2);
    expect(o.table.name, 'A3');
    expect(o.groups.single.entries.single.quantity, 2);
    expect(o.groups.single.entries.single.menuItem.name, 'Νερό');
    expect(o.groups.single.entries.single.menuItemPrice, 3.5);
  });
}
