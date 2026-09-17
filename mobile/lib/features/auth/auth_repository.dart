import '../../core/app_config.dart';
import '../../core/graphql_client.dart';
import '../../data/token_store.dart';
import '../../domain/models.dart';

const _loginMutation = r'''
mutation($e: String!, $p: String!, $d: String) {
  login(emailAddress: $e, password: $p, deviceName: $d) {
    token
    user { id fullName }
  }
}
''';

const _logoutMutation = 'mutation { logout }';

class AuthRepository {
  AuthRepository(this._client, this._tokenStore);

  final GraphQlClient _client;
  final TokenStore _tokenStore;

  Future<String?> currentToken() => _tokenStore.read();

  Future<AppUser> login(String email, String password, {String? deviceName}) async {
    final data = await _client.execute(
      AppConfig.loginPath,
      query: _loginMutation,
      variables: {'e': email, 'p': password, 'd': deviceName},
    );
    final login = data['login'] as Map<String, dynamic>?;
    if (login == null) {
      throw const GraphQlException('Login failed');
    }
    await _tokenStore.write(login['token'] as String);
    return AppUser.fromJson(login['user'] as Map<String, dynamic>);
  }

  Future<void> logout() async {
    final token = await _tokenStore.read();
    if (token != null) {
      try {
        await _client.execute(AppConfig.graphQlPath,
            query: _logoutMutation, bearerToken: token);
      } catch (_) {
        // Best-effort server revoke; always clear locally below.
      }
    }
    await _tokenStore.clear();
  }
}
