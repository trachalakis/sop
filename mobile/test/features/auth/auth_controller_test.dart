import 'dart:convert';
import 'package:flutter_test/flutter_test.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:orders_app/core/graphql_client.dart';
import 'package:orders_app/data/token_store.dart';
import 'package:orders_app/features/auth/auth_controller.dart';
import 'package:orders_app/providers.dart';

ProviderContainer containerWith(http.Client mock, TokenStore store) {
  return ProviderContainer(overrides: [
    graphQlClientProvider.overrideWithValue(
        GraphQlClient(baseUrl: 'https://example.test', httpClient: mock)),
    tokenStoreProvider.overrideWithValue(store),
  ]);
}

void main() {
  test('successful login moves state to AuthAuthenticated', () async {
    final c = containerWith(
      MockClient((_) async => http.Response(
          jsonEncode({'data': {'login': {'token': 'T', 'user': {'id': '1', 'fullName': 'Boss'}}}}), 200)),
      InMemoryTokenStore(),
    );
    addTearDown(c.dispose);

    await c.read(authControllerProvider.notifier).login('a@b.c', 'pw');

    final state = c.read(authControllerProvider);
    expect(state, isA<AuthAuthenticated>());
    expect((state as AuthAuthenticated).user.fullName, 'Boss');
  });

  test('failed login moves state to AuthUnauthenticated with an error', () async {
    final c = containerWith(
      MockClient((_) async => http.Response(
          jsonEncode({'data': null, 'errors': [{'message': 'Invalid credentials.'}]}), 200)),
      InMemoryTokenStore(),
    );
    addTearDown(c.dispose);

    await c.read(authControllerProvider.notifier).login('a@b.c', 'bad');

    final state = c.read(authControllerProvider);
    expect(state, isA<AuthUnauthenticated>());
    expect((state as AuthUnauthenticated).error, contains('Invalid credentials'));
  });

  test('restore with a stored token authenticates', () async {
    final store = InMemoryTokenStore();
    await store.write('T-existing');
    final c = containerWith(MockClient((_) async => http.Response('{}', 200)), store);
    addTearDown(c.dispose);

    await c.read(authControllerProvider.notifier).restore();

    expect(c.read(authControllerProvider), isA<AuthAuthenticated>());
  });

  test('restore with no token is unauthenticated', () async {
    final c = containerWith(MockClient((_) async => http.Response('{}', 200)), InMemoryTokenStore());
    addTearDown(c.dispose);

    await c.read(authControllerProvider.notifier).restore();

    expect(c.read(authControllerProvider), isA<AuthUnauthenticated>());
  });
}
