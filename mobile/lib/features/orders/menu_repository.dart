import '../../core/app_config.dart';
import '../../core/graphql_client.dart';
import '../../data/token_store.dart';
import '../../domain/menu.dart';

class MenuRepository {
  MenuRepository(this._client, this._tokenStore);

  final GraphQlClient _client;
  final TokenStore _tokenStore;

  static const _menuQuery = r'''
query($menu: String!) {
  menuSections(menu: $menu) {
    id
    translations { name language }
    activeMenuItems { id price priceUnit translations { name language } }
  }
}
''';

  Future<List<MenuSection>> fetchDefaultMenuSections() async {
    final token = await _tokenStore.read();
    final data = await _client.execute(
      AppConfig.graphQlPath,
      query: _menuQuery,
      variables: {'menu': AppConfig.defaultMenuName},
      bearerToken: token,
    );
    final list = (data['menuSections'] as List?) ?? const [];
    return list.map((e) => MenuSection.fromJson(e as Map<String, dynamic>)).toList();
  }
}
