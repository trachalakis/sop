import 'dart:convert';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:orders_app/core/graphql_client.dart';
import 'package:orders_app/data/token_store.dart';
import 'package:orders_app/features/orders/orders_repository.dart';

void main() {
  test('fetchOrder sends token and parses OrderDetail', () async {
    final store = InMemoryTokenStore();
    await store.write('T');
    late http.Request captured;
    final client = GraphQlClient(
      baseUrl: 'https://example.test',
      httpClient: MockClient((req) async {
        captured = req;
        return http.Response(jsonEncode({'data': {'order': {
          'id': '5', 'status': 'OPEN', 'adults': 1, 'minors': 0,
          'table': {'id': '2', 'name': 'B2'},
          'orderEntryGroups': [{'id': 'g1', 'orderEntries': [{
            'id': 'e1', 'quantity': 1, 'discount': 0.0, 'discountReason': null,
            'family': 1, 'timing': 1, 'notes': '', 'menuItemPrice': 3.5,
            'menuItem': {'id': 'm1', 'price': 3.5, 'priceUnit': 'each', 'translations': [{'name': 'Νερό', 'language': 'el'}]},
          }]}],
        }}}), 200, headers: {'content-type': 'application/json'});
      }),
    );
    final repo = OrdersRepository(client, store);

    final order = await repo.fetchOrder('5');

    expect(captured.headers['Authorization'], 'Bearer T');
    expect(order.id, '5');
    expect(order.groups.single.entries.single.menuItem.name, 'Νερό');
  });

  test('updateOrder sends the input variable and token', () async {
    final store = InMemoryTokenStore();
    await store.write('T');
    late Map<String, dynamic> body;
    final client = GraphQlClient(
      baseUrl: 'https://example.test',
      httpClient: MockClient((req) async {
        body = jsonDecode(req.body) as Map<String, dynamic>;
        return http.Response(jsonEncode({'data': {'updateOrder': {'id': '5'}}}), 200, headers: {'content-type': 'application/json'});
      }),
    );
    final repo = OrdersRepository(client, store);

    await repo.updateOrder({'order': {'id': '5'}, 'newOrderEntryGroup': {'notes': '', 'orderEntries': []}});

    expect((body['variables'] as Map)['input'], isA<Map>());
    expect(((body['variables'] as Map)['input'] as Map)['order'], isA<Map>());
  });
}
