import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:orders_app/domain/menu.dart';
import 'package:orders_app/features/orders/menu_picker_screen.dart';

void main() {
  testWidgets('renders sections + items and pops the tapped item', (tester) async {
    const section = MenuSection(id: 's1', name: 'Ποτά', items: [
      MenuItemOption(id: 'm1', name: 'Νερό', price: 0.5, priceUnit: 'each'),
    ]);
    MenuItemOption? popped;

    await tester.pumpWidget(ProviderScope(
      overrides: [menuSectionsProvider.overrideWith((ref) async => [section])],
      child: MaterialApp(
        home: Builder(
          builder: (context) => Scaffold(
            body: ElevatedButton(
              onPressed: () async {
                popped = await Navigator.of(context).push<MenuItemOption>(
                  MaterialPageRoute(builder: (_) => const MenuPickerScreen()),
                );
              },
              child: const Text('open'),
            ),
          ),
        ),
      ),
    ));

    await tester.tap(find.text('open'));
    await tester.pumpAndSettle();
    expect(find.text('Ποτά'), findsOneWidget);
    expect(find.text('Νερό'), findsOneWidget);

    await tester.tap(find.byKey(const Key('menu-item-m1')));
    await tester.pumpAndSettle();
    expect(popped?.id, 'm1');
  });
}
