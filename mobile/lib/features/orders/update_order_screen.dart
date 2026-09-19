import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../domain/menu.dart';
import '../../providers.dart';
import 'menu_picker_screen.dart';
import 'orders_providers.dart';
import 'update_order_controller.dart';

class UpdateOrderScreen extends ConsumerWidget {
  const UpdateOrderScreen({required this.orderId, super.key});

  final String orderId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final state = ref.watch(updateOrderControllerProvider(orderId));
    final controller = ref.read(updateOrderControllerProvider(orderId).notifier);

    return Scaffold(
      appBar: AppBar(
        title: Text(switch (state) {
          UpdateOrderReady(:final order) => order.table.name,
          _ => 'Παραγγελία',
        }),
      ),
      body: switch (state) {
        UpdateOrderLoading() => const Center(child: CircularProgressIndicator()),
        UpdateOrderError(:final message) => Center(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Text(message),
                const SizedBox(height: 8),
                FilledButton(
                  key: const Key('update-retry'),
                  onPressed: () =>
                      ref.invalidate(updateOrderControllerProvider(orderId)),
                  child: const Text('Δοκιμάστε ξανά'),
                ),
              ],
            ),
          ),
        UpdateOrderReady() => _ReadyBody(orderId: orderId, state: state, controller: controller),
      },
    );
  }
}

class _ReadyBody extends ConsumerWidget {
  const _ReadyBody({
    required this.orderId,
    required this.state,
    required this.controller,
  });

  final String orderId;
  final UpdateOrderReady state;
  final UpdateOrderController controller;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    return Column(
      children: [
        Expanded(
          child: ListView(
            children: [
              for (final group in state.order.groups)
                for (final entry in group.entries)
                  ListTile(
                    title: Text(entry.menuItem.name),
                    trailing: _Stepper(
                      keyValue: 'qty-${entry.id}',
                      quantity: state.quantities[entry.id] ?? entry.quantity,
                      onChanged: (q) => controller.setExistingQuantity(entry.id, q),
                    ),
                  ),
              if (state.pending.isNotEmpty) const Divider(),
              for (var i = 0; i < state.pending.length; i++)
                ListTile(
                  leading: const Icon(Icons.fiber_new),
                  title: Text(state.pending[i].name),
                  trailing: Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      _Stepper(
                        keyValue: 'pending-qty-$i',
                        quantity: state.pending[i].quantity,
                        onChanged: (q) => controller.setPendingQuantity(i, q),
                      ),
                      IconButton(
                        icon: const Icon(Icons.delete_outline),
                        onPressed: () => controller.removePending(i),
                      ),
                    ],
                  ),
                ),
              Padding(
                padding: const EdgeInsets.all(12),
                child: OutlinedButton.icon(
                  key: const Key('add-item'),
                  icon: const Icon(Icons.add),
                  label: const Text('Προσθήκη είδους'),
                  onPressed: () async {
                    final picked = await Navigator.of(context).push<MenuItemOption>(
                      MaterialPageRoute(builder: (_) => const MenuPickerScreen()),
                    );
                    if (picked != null) controller.addPending(picked);
                  },
                ),
              ),
            ],
          ),
        ),
        SafeArea(
          child: Padding(
            padding: const EdgeInsets.all(12),
            child: SizedBox(
              width: double.infinity,
              child: FilledButton(
                key: const Key('save-order'),
                onPressed: state.saving
                    ? null
                    : () async {
                        final ok = await controller.save();
                        if (!context.mounted) return;
                        if (ok) {
                          ref.invalidate(activeOrdersProvider);
                          Navigator.of(context).pop();
                        } else {
                          ScaffoldMessenger.of(context).showSnackBar(
                            SnackBar(content: Text(state.saveError ?? 'Σφάλμα αποθήκευσης')),
                          );
                        }
                      },
                child: state.saving
                    ? const SizedBox(height: 20, width: 20, child: CircularProgressIndicator(strokeWidth: 2))
                    : const Text('Αποθήκευση'),
              ),
            ),
          ),
        ),
      ],
    );
  }
}

class _Stepper extends StatelessWidget {
  const _Stepper({required this.keyValue, required this.quantity, required this.onChanged});

  final String keyValue;
  final int quantity;
  final ValueChanged<int> onChanged;

  @override
  Widget build(BuildContext context) {
    return Row(
      key: Key(keyValue),
      mainAxisSize: MainAxisSize.min,
      children: [
        IconButton(icon: const Icon(Icons.remove), onPressed: () => onChanged(quantity - 1)),
        Text('$quantity'),
        IconButton(icon: const Icon(Icons.add), onPressed: () => onChanged(quantity + 1)),
      ],
    );
  }
}
