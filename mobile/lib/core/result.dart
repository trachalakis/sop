sealed class Result<T> {
  const Result();

  bool get isSuccess => this is Success<T>;
  T? get valueOrNull => this is Success<T> ? (this as Success<T>).value : null;
}

class Success<T> extends Result<T> {
  const Success(this.value);
  final T value;
}

class Failure<T> extends Result<T> {
  const Failure(this.message);
  final String message;
}
