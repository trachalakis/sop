import 'models.dart';

String localizedName(List<dynamic> translations, [String lang = 'el']) {
  if (translations.isEmpty) return '';
  for (final t in translations) {
    if (t is Map && t['language'] == lang) {
      return (t['name'] as String?) ?? '';
    }
  }
  final first = translations.first;
  return first is Map ? ((first['name'] as String?) ?? '') : '';
}

class MenuItemRef {
  const MenuItemRef({
    required this.id,
    required this.name,
    required this.price,
    required this.priceUnit,
  });

  final String id;
  final String name;
  final double price;
  final String priceUnit;

  factory MenuItemRef.fromMenuItemJson(Map<String, dynamic> json) => MenuItemRef(
        id: json['id'].toString(),
        name: localizedName((json['translations'] as List?) ?? const []),
        price: (json['price'] as num?)?.toDouble() ?? 0.0,
        priceUnit: (json['priceUnit'] as String?) ?? 'each',
      );
}

class OrderEntryDetail {
  const OrderEntryDetail({
    required this.id,
    required this.quantity,
    required this.discount,
    required this.discountReason,
    required this.family,
    required this.timing,
    required this.notes,
    required this.menuItemPrice,
    required this.menuItem,
  });

  final String id;
  final int quantity;
  final double discount;
  final String? discountReason;
  final int family;
  final int timing;
  final String notes;
  final double menuItemPrice;
  final MenuItemRef menuItem;

  factory OrderEntryDetail.fromJson(Map<String, dynamic> json) => OrderEntryDetail(
        id: json['id'].toString(),
        quantity: (json['quantity'] as num?)?.toInt() ?? 0,
        discount: (json['discount'] as num?)?.toDouble() ?? 0.0,
        discountReason: json['discountReason'] as String?,
        family: (json['family'] as num?)?.toInt() ?? 1,
        timing: (json['timing'] as num?)?.toInt() ?? 1,
        notes: (json['notes'] as String?) ?? '',
        menuItemPrice: (json['menuItemPrice'] as num?)?.toDouble() ?? 0.0,
        menuItem: MenuItemRef.fromMenuItemJson(json['menuItem'] as Map<String, dynamic>),
      );
}

class OrderEntryGroupDetail {
  const OrderEntryGroupDetail({required this.id, required this.entries});

  final String id;
  final List<OrderEntryDetail> entries;

  factory OrderEntryGroupDetail.fromJson(Map<String, dynamic> json) => OrderEntryGroupDetail(
        id: json['id'].toString(),
        entries: ((json['orderEntries'] as List?) ?? const [])
            .map((e) => OrderEntryDetail.fromJson(e as Map<String, dynamic>))
            .toList(),
      );
}

class OrderDetail {
  const OrderDetail({
    required this.id,
    required this.status,
    required this.adults,
    required this.minors,
    required this.table,
    required this.groups,
  });

  final String id;
  final String status;
  final int adults;
  final int minors;
  final RestaurantTable table;
  final List<OrderEntryGroupDetail> groups;

  factory OrderDetail.fromJson(Map<String, dynamic> json) => OrderDetail(
        id: json['id'].toString(),
        status: (json['status'] as String?) ?? '',
        adults: (json['adults'] as num?)?.toInt() ?? 0,
        minors: (json['minors'] as num?)?.toInt() ?? 0,
        table: RestaurantTable.fromJson(json['table'] as Map<String, dynamic>),
        groups: ((json['orderEntryGroups'] as List?) ?? const [])
            .map((g) => OrderEntryGroupDetail.fromJson(g as Map<String, dynamic>))
            .toList(),
      );
}
