import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:orders_app/features/auth/auth_controller.dart';
import 'package:orders_app/features/auth/login_screen.dart';
import 'package:orders_app/providers.dart';

class _FakeAuthController extends AuthController {
  _FakeAuthController(this._onLogin, [this._initialState = const AuthUnauthenticated()]);
  final void Function(String, String) _onLogin;
  final AuthState _initialState;

  @override
  AuthState build() => _initialState;

  @override
  Future<void> login(String email, String password) async {
    _onLogin(email, password);
  }
}

void main() {
  testWidgets('entering credentials and tapping submit calls login', (tester) async {
    String? gotEmail;
    String? gotPassword;

    await tester.pumpWidget(ProviderScope(
      overrides: [
        authControllerProvider.overrideWith(
            () => _FakeAuthController((e, p) { gotEmail = e; gotPassword = p; })),
      ],
      child: const MaterialApp(home: LoginScreen()),
    ));

    await tester.enterText(find.byKey(const Key('login-email')), 'boss@example.test');
    await tester.enterText(find.byKey(const Key('login-password')), 'secret');
    await tester.tap(find.byKey(const Key('login-submit')));
    await tester.pump();

    expect(gotEmail, 'boss@example.test');
    expect(gotPassword, 'secret');
  });

  testWidgets('shows the error banner when unauthenticated with an error', (tester) async {
    await tester.pumpWidget(ProviderScope(
      overrides: [
        authControllerProvider.overrideWith(
            () => _FakeAuthController((_, _) {}, const AuthUnauthenticated(error: 'Invalid credentials.'))),
      ],
      child: const MaterialApp(home: LoginScreen()),
    ));
    await tester.pump();

    expect(find.text('Invalid credentials.'), findsOneWidget);
  });
}
