import '../../core/app_config.dart';
import '../../core/graphql_client.dart';
import '../../data/token_store.dart';
import '../../domain/models.dart';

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
}
