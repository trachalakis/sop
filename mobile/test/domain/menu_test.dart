import 'package:flutter_test/flutter_test.dart';
import 'package:orders_app/domain/menu.dart';

void main() {
  test('MenuSection.fromJson parses el name + active items', () {
    final json = {
      'id': 's1',
      'translations': [{'name': 'Ποτά', 'language': 'el'}, {'name': 'Drinks', 'language': 'en'}],
      'activeMenuItems': [
        {'id': 'm1', 'price': 3.5, 'priceUnit': 'each', 'translations': [{'name': 'Νερό', 'language': 'el'}]},
      ],
    };
    final s = MenuSection.fromJson(json);
    expect(s.name, 'Ποτά');
    expect(s.items.single.name, 'Νερό');
    expect(s.items.single.price, 3.5);
  });
}
