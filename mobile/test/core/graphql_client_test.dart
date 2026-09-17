import 'dart:convert';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:orders_app/core/graphql_client.dart';

void main() {
  GraphQlClient clientReturning(http.Response Function(http.Request) handler) {
    return GraphQlClient(baseUrl: 'https://example.test', httpClient: MockClient((req) async => handler(req)));
  }

  test('returns data map on success and sends bearer header', () async {
    late http.Request captured;
    final client = clientReturning((req) {
      captured = req;
      return http.Response(jsonEncode({'data': {'activeUser': {'id': '1'}}}), 200,
          headers: {'content-type': 'application/json'});
    });

    final data = await client.execute('/api/graph-ql',
        query: '{ activeUser { id } }', bearerToken: 'tok123');

    expect(data['activeUser']['id'], '1');
    expect(captured.headers['Authorization'], 'Bearer tok123');
    expect(jsonDecode(captured.body)['query'], '{ activeUser { id } }');
  });

  test('throws Unauthorized on 401', () async {
    final client = clientReturning((_) => http.Response('{"error":"Unauthorized"}', 401));
    expect(
      () => client.execute('/api/graph-ql', query: '{x}', bearerToken: 'bad'),
      throwsA(isA<GraphQlException>().having((e) => e.statusCode, 'statusCode', 401)),
    );
  });

  test('throws with the first GraphQL error message', () async {
    final client = clientReturning((_) => http.Response(
        jsonEncode({'data': null, 'errors': [{'message': 'Invalid credentials.'}]}), 200));
    expect(
      () => client.execute('/api/login', query: 'mutation{login}'),
      throwsA(isA<GraphQlException>().having((e) => e.message, 'message', 'Invalid credentials.')),
    );
  });

  test('omits Authorization header when no token given', () async {
    late http.Request captured;
    final client = clientReturning((req) {
      captured = req;
      return http.Response(jsonEncode({'data': {}}), 200);
    });
    await client.execute('/api/login', query: 'mutation{login}');
    expect(captured.headers.containsKey('Authorization'), isFalse);
  });
}
