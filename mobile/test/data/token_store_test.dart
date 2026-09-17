import 'package:flutter_test/flutter_test.dart';
import 'package:orders_app/data/token_store.dart';

void main() {
  test('InMemoryTokenStore round-trips and clears', () async {
    final TokenStore store = InMemoryTokenStore();

    expect(await store.read(), isNull);

    await store.write('abc');
    expect(await store.read(), 'abc');

    await store.clear();
    expect(await store.read(), isNull);
  });
}
