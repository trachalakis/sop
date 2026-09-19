/// Static app configuration. Override the base URL at build/run time with
/// `--dart-define=API_BASE_URL=https://your-host`.
class AppConfig {
  const AppConfig._();

  static const String baseUrl =
      String.fromEnvironment('API_BASE_URL', defaultValue: 'https://sop.ddev.site');

  static const String defaultMenuName = 'Default';
  static const String loginPath = '/api/login';
  static const String graphQlPath = '/api/graph-ql';
}
