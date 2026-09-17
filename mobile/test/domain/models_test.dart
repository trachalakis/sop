import 'package:flutter_test/flutter_test.dart';
import 'package:orders_app/domain/models.dart';

void main() {
  test('AppUser.fromJson', () {
    final u = AppUser.fromJson({'id': '7', 'fullName': 'Maria'});
    expect(u.id, '7');
    expect(u.fullName, 'Maria');
  });

  test('OrderSummary.fromJson with a table', () {
    final o = OrderSummary.fromJson({
      'id': '12',
      'status': 'OPEN',
      'price': 23.5,
      'createdAt': '2026-09-17 14:30:00',
      'table': {'id': '3', 'name': 'A3'},
    });
    expect(o.id, '12');
    expect(o.status, 'OPEN');
    expect(o.price, 23.5);
    expect(o.createdAt, DateTime(2026, 9, 17, 14, 30, 0));
    expect(o.table!.name, 'A3');
  });

  test('OrderSummary.fromJson with null table (take-away) and int price', () {
    final o = OrderSummary.fromJson({
      'id': '9',
      'status': 'OPEN',
      'price': 10,
      'createdAt': '2026-09-17 09:05:00',
      'table': null,
    });
    expect(o.table, isNull);
    expect(o.price, 10.0);
  });
}
