import 'package:flutter_test/flutter_test.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:orders_app/domain/models.dart';
import 'package:orders_app/data/token_store.dart';
import 'package:orders_app/providers.dart';
import 'package:orders_app/features/auth/auth_controller.dart';
import 'package:orders_app/features/auth/login_screen.dart';
import 'package:orders_app/features/orders/order_list_screen.dart';
import 'package:orders_app/features/orders/orders_providers.dart';
import 'package:orders_app/main.dart';

class _AuthedController extends AuthController {
  @override
  AuthState build() => const AuthAuthenticated(AppUser(id: '1', fullName: 'Boss'));
  @override
  Future<void> restore() async {}
}

void main() {
  testWidgets('shows LoginScreen when unauthenticated', (tester) async {
    await tester.pumpWidget(ProviderScope(
      overrides: [
        tokenStoreProvider.overrideWithValue(InMemoryTokenStore()),
      ],
      child: const OrdersApp(),
    ));
    await tester.pump(); // let restore() resolve to unauthenticated (no token)
    expect(find.byType(LoginScreen), findsOneWidget);
  });

  testWidgets('shows OrderListScreen when authenticated', (tester) async {
    await tester.pumpWidget(ProviderScope(
      overrides: [
        authControllerProvider.overrideWith(_AuthedController.new),
        activeOrdersProvider.overrideWith((ref) async => []),
      ],
      child: const OrdersApp(),
    ));
    await tester.pumpAndSettle();
    expect(find.byType(OrderListScreen), findsOneWidget);
  });
}
