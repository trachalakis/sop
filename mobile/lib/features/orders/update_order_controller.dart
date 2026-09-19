import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../domain/menu.dart';
import '../../domain/order_detail.dart';
import '../../providers.dart';

class PendingEntry {
  PendingEntry({
    required this.menuItemId,
    required this.name,
    required this.price,
    this.quantity = 1,
    this.family = 1,
    this.timing = 1,
    this.notes = '',
  });

  final String menuItemId;
  final String name;
  final double price;
  int quantity;
  int family;
  int timing;
  String notes;
}

sealed class UpdateOrderState {
  const UpdateOrderState();
}

class UpdateOrderLoading extends UpdateOrderState {
  const UpdateOrderLoading();
}

class UpdateOrderError extends UpdateOrderState {
  const UpdateOrderError(this.message);
  final String message;
}

class UpdateOrderReady extends UpdateOrderState {
  const UpdateOrderReady({
    required this.order,
    required this.quantities,
    required this.pending,
    this.saving = false,
    this.saveError,
  });

  final OrderDetail order;
  final Map<String, int> quantities;
  final List<PendingEntry> pending;
  final bool saving;
  final String? saveError;

  UpdateOrderReady copyWith({
    Map<String, int>? quantities,
    List<PendingEntry>? pending,
    bool? saving,
    String? saveError,
    bool clearSaveError = false,
  }) =>
      UpdateOrderReady(
        order: order,
        quantities: quantities ?? this.quantities,
        pending: pending ?? this.pending,
        saving: saving ?? this.saving,
        saveError: clearSaveError ? null : (saveError ?? this.saveError),
      );

  UpdateOrderReady withExistingQuantity(String entryId, int qty) =>
      copyWith(quantities: {...quantities, entryId: qty});

  UpdateOrderReady withPendingAdded(MenuItemOption item) => copyWith(
        pending: [
          ...pending,
          PendingEntry(menuItemId: item.id, name: item.name, price: item.price),
        ],
      );

  UpdateOrderReady withPendingRemoved(int index) =>
      copyWith(pending: [...pending]..removeAt(index));
}

Map<String, dynamic> buildUpdateInput({
  required OrderDetail order,
  required Map<String, int> quantities,
  required List<PendingEntry> pending,
}) {
  return {
    'order': {
      'id': order.id,
      'table': {'id': order.table.id},
      'adults': order.adults,
      'minors': order.minors,
      'orderEntryGroups': order.groups
          .map((g) => {
                'orderEntries': g.entries
                    .map((e) => {
                          'id': e.id,
                          'quantity': quantities[e.id] ?? e.quantity,
                          'discount': e.discount,
                          'discountReason': e.discountReason,
                          'orderEntryCancellations': const [],
                        })
                    .toList(),
              })
          .toList(),
    },
    'newOrderEntryGroup': {
      'notes': '',
      'orderEntries': pending
          .map((p) => {
                'menuItem': {'id': p.menuItemId},
                'quantity': p.quantity,
                'family': p.family,
                'timing': p.timing,
                'notes': p.notes,
                'weight': 0,
                'discount': 0,
                'orderEntryExtras': const [],
              })
          .toList(),
    },
  };
}

class UpdateOrderController extends AutoDisposeFamilyNotifier<UpdateOrderState, String> {
  @override
  UpdateOrderState build(String orderId) {
    _load(orderId);
    return const UpdateOrderLoading();
  }

  Future<void> _load(String orderId) async {
    try {
      final order = await ref.read(ordersRepositoryProvider).fetchOrder(orderId);
      final quantities = <String, int>{
        for (final g in order.groups)
          for (final e in g.entries) e.id: e.quantity,
      };
      state = UpdateOrderReady(order: order, quantities: quantities, pending: const []);
    } catch (e) {
      state = UpdateOrderError(_clean(e.toString()));
    }
  }

  void setExistingQuantity(String entryId, int qty) {
    final s = state;
    if (s is UpdateOrderReady) state = s.withExistingQuantity(entryId, qty < 0 ? 0 : qty);
  }

  void addPending(MenuItemOption item) {
    final s = state;
    if (s is UpdateOrderReady) state = s.withPendingAdded(item);
  }

  void removePending(int index) {
    final s = state;
    if (s is UpdateOrderReady) state = s.withPendingRemoved(index);
  }

  void setPendingQuantity(int index, int qty) {
    final s = state;
    if (s is UpdateOrderReady) {
      final list = [...s.pending];
      list[index].quantity = qty < 1 ? 1 : qty;
      state = s.copyWith(pending: list);
    }
  }

  Future<bool> save() async {
    final s = state;
    if (s is! UpdateOrderReady) return false;
    state = s.copyWith(saving: true, clearSaveError: true);
    try {
      final input = buildUpdateInput(
        order: s.order,
        quantities: s.quantities,
        pending: s.pending,
      );
      await ref.read(ordersRepositoryProvider).updateOrder(input);
      state = s.copyWith(saving: false);
      return true;
    } catch (e) {
      state = s.copyWith(saving: false, saveError: _clean(e.toString()));
      return false;
    }
  }

  String _clean(String raw) =>
      raw.replaceFirst(RegExp(r'^GraphQlException\([^)]*\):\s*'), '');
}
