import 'package:flutter_test/flutter_test.dart';
import 'package:orders_app/core/result.dart';

void main() {
  test('Success carries the value and reports success', () {
    const Result<int> r = Success(42);
    expect(r.isSuccess, isTrue);
    expect(r.valueOrNull, 42);
  });

  test('Failure carries a message and reports not-success', () {
    const Result<int> r = Failure('boom');
    expect(r.isSuccess, isFalse);
    expect(r.valueOrNull, isNull);
    expect((r as Failure).message, 'boom');
  });
}
