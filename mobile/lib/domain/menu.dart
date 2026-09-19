import 'order_detail.dart' show localizedName;

class MenuItemOption {
  const MenuItemOption({
    required this.id,
    required this.name,
    required this.price,
    required this.priceUnit,
  });

  final String id;
  final String name;
  final double price;
  final String priceUnit;

  factory MenuItemOption.fromJson(Map<String, dynamic> json) => MenuItemOption(
        id: json['id'].toString(),
        name: localizedName((json['translations'] as List?) ?? const []),
        price: (json['price'] as num?)?.toDouble() ?? 0.0,
        priceUnit: (json['priceUnit'] as String?) ?? 'each',
      );
}

class MenuSection {
  const MenuSection({required this.id, required this.name, required this.items});

  final String id;
  final String name;
  final List<MenuItemOption> items;

  factory MenuSection.fromJson(Map<String, dynamic> json) => MenuSection(
        id: json['id'].toString(),
        name: localizedName((json['translations'] as List?) ?? const []),
        items: ((json['activeMenuItems'] as List?) ?? const [])
            .map((m) => MenuItemOption.fromJson(m as Map<String, dynamic>))
            .toList(),
      );
}
