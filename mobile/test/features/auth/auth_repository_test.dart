import 'dart:convert';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:orders_app/core/graphql_client.dart';
import 'package:orders_app/data/token_store.dart';
import 'package:orders_app/features/auth/auth_repository.dart';

void main() {
  test('login stores the token and returns the user', () async {
    final store = InMemoryTokenStore();
    final client = GraphQlClient(
      baseUrl: 'https://example.test',
      httpClient: MockClient((req) async {
        expect(req.url.path, '/api/login');
        expect(req.headers.containsKey('Authorization'), isFalse);
        return http.Response(
          jsonEncode({'data': {'login': {'token': 'T-1', 'user': {'id': '1', 'fullName': 'Boss'}}}}),
          200,
        );
      }),
    );
    final repo = AuthRepository(client, store);

    final user = await repo.login('boss@example.test', 'pw', deviceName: 'iPhone');

    expect(user.fullName, 'Boss');
    expect(await store.read(), 'T-1');
  });

  test('login propagates invalid-credentials error and stores no token', () async {
    final store = InMemoryTokenStore();
    final client = GraphQlClient(
      baseUrl: 'https://example.test',
      httpClient: MockClient((_) async => http.Response(
          jsonEncode({'data': null, 'errors': [{'message': 'Invalid credentials.'}]}), 200)),
    );
    final repo = AuthRepository(client, store);

    await expectLater(
      repo.login('x@example.test', 'bad'),
      throwsA(isA<GraphQlException>()),
    );
    expect(await store.read(), isNull);
  });

  test('logout clears the token even if the server call fails', () async {
    final store = InMemoryTokenStore();
    await store.write('T-9');
    final client = GraphQlClient(
      baseUrl: 'https://example.test',
      httpClient: MockClient((_) async => http.Response('boom', 500)),
    );
    final repo = AuthRepository(client, store);

    await repo.logout();

    expect(await store.read(), isNull);
  });
}
