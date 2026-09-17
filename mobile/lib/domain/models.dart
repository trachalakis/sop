class AppUser {
  const AppUser({required this.id, required this.fullName});

  final String id;
  final String fullName;

  factory AppUser.fromJson(Map<String, dynamic> json) => AppUser(
        id: json['id'].toString(),
        fullName: (json['fullName'] as String?) ?? '',
      );
}

class RestaurantTable {
  const RestaurantTable({required this.id, required this.name});

  final String id;
  final String name;

  factory RestaurantTable.fromJson(Map<String, dynamic> json) => RestaurantTable(
        id: json['id'].toString(),
        name: (json['name'] as String?) ?? '',
      );
}

class OrderSummary {
  const OrderSummary({
    required this.id,
    required this.status,
    required this.price,
    required this.createdAt,
    this.table,
  });

  final String id;
  final String status;
  final double price;
  final DateTime createdAt;
  final RestaurantTable? table;

  bool get isTakeAway => table == null;

  factory OrderSummary.fromJson(Map<String, dynamic> json) => OrderSummary(
        id: json['id'].toString(),
        status: (json['status'] as String?) ?? '',
        price: (json['price'] as num?)?.toDouble() ?? 0.0,
        createdAt: DateTime.parse(json['createdAt'] as String),
        table: json['table'] == null
            ? null
            : RestaurantTable.fromJson(json['table'] as Map<String, dynamic>),
      );
}
