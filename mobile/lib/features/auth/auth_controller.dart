import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../domain/models.dart';
import '../../providers.dart';

sealed class AuthState {
  const AuthState();
}

class AuthUnknown extends AuthState {
  const AuthUnknown();
}

class AuthLoading extends AuthState {
  const AuthLoading();
}

class AuthUnauthenticated extends AuthState {
  const AuthUnauthenticated({this.error});
  final String? error;
}

class AuthAuthenticated extends AuthState {
  const AuthAuthenticated(this.user);
  final AppUser user;
}

class AuthController extends Notifier<AuthState> {
  @override
  AuthState build() => const AuthUnknown();

  Future<void> restore() async {
    final repo = ref.read(authRepositoryProvider);
    final token = await repo.currentToken();
    state = token == null
        ? const AuthUnauthenticated()
        : const AuthAuthenticated(AppUser(id: '', fullName: ''));
  }

  Future<void> login(String email, String password) async {
    state = const AuthLoading();
    try {
      final user = await ref.read(authRepositoryProvider).login(email, password);
      state = AuthAuthenticated(user);
    } catch (e) {
      final message = e is Exception ? e.toString() : 'Login failed';
      state = AuthUnauthenticated(error: _clean(message));
    }
  }

  Future<void> logout() async {
    await ref.read(authRepositoryProvider).logout();
    state = const AuthUnauthenticated();
  }

  String _clean(String raw) =>
      raw.replaceFirst(RegExp(r'^GraphQlException\([^)]*\):\s*'), '');
}
