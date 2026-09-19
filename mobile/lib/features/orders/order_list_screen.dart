import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../providers.dart';
import 'orders_providers.dart';
import 'update_order_screen.dart';

class OrderListScreen extends ConsumerWidget {
  const OrderListScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final ordersAsync = ref.watch(activeOrdersProvider);

    return Scaffold(
      appBar: AppBar(
        title: const Text('Παραγγελίες'),
        actions: [
          IconButton(
            icon: const Icon(Icons.refresh),
            onPressed: () => ref.invalidate(activeOrdersProvider),
          ),
          IconButton(
            icon: const Icon(Icons.logout),
            onPressed: () => ref.read(authControllerProvider.notifier).logout(),
          ),
        ],
      ),
      body: ordersAsync.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (err, _) => Center(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Text('Σφάλμα φόρτωσης'),
              const SizedBox(height: 8),
              FilledButton(
                key: const Key('orders-retry'),
                onPressed: () => ref.invalidate(activeOrdersProvider),
                child: const Text('Δοκιμάστε ξανά'),
              ),
            ],
          ),
        ),
        data: (orders) => orders.isEmpty
            ? const Center(child: Text('Καμία ανοιχτή παραγγελία'))
            : ListView.separated(
                itemCount: orders.length,
                separatorBuilder: (_, _) => const Divider(height: 1),
                itemBuilder: (context, i) {
                  final o = orders[i];
                  return ListTile(
                    title: Text(o.isTakeAway ? 'Take away' : o.table!.name),
                    trailing: Text('€${o.price.toStringAsFixed(2)}'),
                    onTap: o.isTakeAway
                        ? null
                        : () => Navigator.of(context).push(
                              MaterialPageRoute(
                                builder: (_) => UpdateOrderScreen(orderId: o.id),
                              ),
                            ),
                  );
                },
              ),
      ),
    );
  }
}
