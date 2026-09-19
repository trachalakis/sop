import '../../core/app_config.dart';
import '../../core/graphql_client.dart';
import '../../data/token_store.dart';
import '../../domain/models.dart';
import '../../domain/order_detail.dart';

const _activeOrdersQuery = r'''
{
  activeOrders {
    id
    status
    price
    createdAt
    table { id name }
  }
}
''';

const _orderQuery = r'''
query($id: ID!) {
  order(id: $id) {
    id status adults minors
    table { id name }
    orderEntryGroups {
      id
      orderEntries {
        id quantity discount discountReason family timing notes menuItemPrice
        menuItem { id price priceUnit translations { name language } }
      }
    }
  }
}
''';

const _updateOrderMutation =
    r'mutation($input: Json!) { updateOrder(input: $input) { id } }';

class OrdersRepository {
  OrdersRepository(this._client, this._tokenStore);

  final GraphQlClient _client;
  final TokenStore _tokenStore;

  Future<List<OrderSummary>> fetchActiveOrders() async {
    final token = await _tokenStore.read();
    final data = await _client.execute(
      AppConfig.graphQlPath,
      query: _activeOrdersQuery,
      bearerToken: token,
    );
    final list = (data['activeOrders'] as List?) ?? const [];
    return list
        .map((e) => OrderSummary.fromJson(e as Map<String, dynamic>))
        .toList();
  }

  Future<OrderDetail> fetchOrder(String id) async {
    final token = await _tokenStore.read();
    final data = await _client.execute(
      AppConfig.graphQlPath,
      query: _orderQuery,
      variables: {'id': id},
      bearerToken: token,
    );
    return OrderDetail.fromJson(data['order'] as Map<String, dynamic>);
  }

  Future<void> updateOrder(Map<String, dynamic> input) async {
    final token = await _tokenStore.read();
    await _client.execute(
      AppConfig.graphQlPath,
      query: _updateOrderMutation,
      variables: {'input': input},
      bearerToken: token,
    );
  }
}
