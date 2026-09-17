import 'dart:io';

import 'package:flutter/foundation.dart' show kDebugMode;
import 'package:http/http.dart' as http;
import 'package:http/io_client.dart';

import 'app_config.dart';

/// In DEBUG builds only, returns an HTTP client that accepts the local DDEV
/// development certificate for the configured API host.
///
/// DDEV serves HTTPS with an mkcert-signed certificate that Dart's TLS stack
/// does not trust (and the iOS Simulator keychain is not consulted by
/// `dart:io`), so talking to `https://<dev host>` otherwise fails with
/// CERTIFICATE_VERIFY_FAILED. The override is scoped to the single dev host
/// derived from [AppConfig.baseUrl] and is compiled out of release builds:
/// this returns null in release, so the default client with full certificate
/// validation is used in production.
http.Client? devHttpClientOrNull() {
  if (!kDebugMode) return null;

  final devHost = Uri.parse(AppConfig.baseUrl).host;
  final inner = HttpClient()
    ..badCertificateCallback = (cert, host, port) => host == devHost;
  return IOClient(inner);
}
