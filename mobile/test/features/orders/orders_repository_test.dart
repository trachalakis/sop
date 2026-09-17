import 'dart:convert';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:orders_app/core/graphql_client.dart';
import 'package:orders_app/data/token_store.dart';
import 'package:orders_app/features/orders/orders_repository.dart';

void main() {
  test('fetchActiveOrders sends the token and maps orders', () async {
    final store = InMemoryTokenStore();
    await store.write('T-active');
    late http.Request captured;
    final client = GraphQlClient(
      baseUrl: 'https://example.test',
      httpClient: MockClient((req) async {
        captured = req;
        return http.Response(
          jsonEncode({
            'data': {
              'activeOrders': [
                {'id': '1', 'status': 'OPEN', 'price': 12.0, 'createdAt': '2026-09-17 12:00:00', 'table': {'id': '2', 'name': 'B2'}},
                {'id': '2', 'status': 'OPEN', 'price': 7.5, 'createdAt': '2026-09-17 12:05:00', 'table': null},
              ],
            },
          }),
          200,
        );
      }),
    );
    final repo = OrdersRepository(client, store);

    final orders = await repo.fetchActiveOrders();

    expect(captured.headers['Authorization'], 'Bearer T-active');
    expect(orders, hasLength(2));
    expect(orders.first.table!.name, 'B2');
    expect(orders[1].isTakeAway, isTrue);
  });

  test('fetchActiveOrders returns empty list when none', () async {
    final store = InMemoryTokenStore();
    await store.write('T');
    final client = GraphQlClient(
      baseUrl: 'https://example.test',
      httpClient: MockClient((_) async => http.Response(jsonEncode({'data': {'activeOrders': []}}), 200)),
    );
    final repo = OrdersRepository(client, store);

    expect(await repo.fetchActiveOrders(), isEmpty);
  });
}
