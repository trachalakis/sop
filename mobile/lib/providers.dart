import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'core/app_config.dart';
import 'core/graphql_client.dart';

final graphQlClientProvider = Provider<GraphQlClient>(
  (ref) => GraphQlClient(baseUrl: AppConfig.baseUrl),
);
