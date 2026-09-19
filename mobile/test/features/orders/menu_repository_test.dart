import 'dart:convert';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:orders_app/core/graphql_client.dart';
import 'package:orders_app/data/token_store.dart';
import 'package:orders_app/features/orders/menu_repository.dart';

void main() {
  test('fetchDefaultMenuSections sends token + Default menu, maps sections', () async {
    final store = InMemoryTokenStore();
    await store.write('T');
    late Map<String, dynamic> body;
    late http.Request captured;
    final client = GraphQlClient(
      baseUrl: 'https://example.test',
      httpClient: MockClient((req) async {
        captured = req;
        body = jsonDecode(req.body) as Map<String, dynamic>;
        return http.Response(jsonEncode({'data': {'menuSections': [
          {'id': 's1', 'translations': [{'name': 'Ποτά', 'language': 'el'}],
           'activeMenuItems': [{'id': 'm1', 'price': 3.5, 'priceUnit': 'each', 'translations': [{'name': 'Νερό', 'language': 'el'}]}]},
        ]}}), 200, headers: {'content-type': 'application/json'});
      }),
    );
    final repo = MenuRepository(client, store);

    final sections = await repo.fetchDefaultMenuSections();

    expect(captured.headers['Authorization'], 'Bearer T');
    expect((body['variables'] as Map)['menu'], 'Default');
    expect(sections.single.name, 'Ποτά');
    expect(sections.single.items.single.name, 'Νερό');
  });
}
