import 'dart:convert';
import 'package:http/http.dart' as http;

class GraphQlException implements Exception {
  const GraphQlException(this.message, {this.statusCode});
  final String message;
  final int? statusCode;

  @override
  String toString() => 'GraphQlException($statusCode): $message';
}

class GraphQlClient {
  GraphQlClient({required this.baseUrl, http.Client? httpClient})
      : _http = httpClient ?? http.Client();

  final String baseUrl;
  final http.Client _http;

  Future<Map<String, dynamic>> execute(
    String path, {
    required String query,
    Map<String, dynamic>? variables,
    String? bearerToken,
  }) async {
    final uri = Uri.parse('$baseUrl$path');
    final headers = <String, String>{'Content-Type': 'application/json'};
    if (bearerToken != null) {
      headers['Authorization'] = 'Bearer $bearerToken';
    }

    final body = <String, dynamic>{'query': query};
    if (variables != null) {
      body['variables'] = variables;
    }

    final http.Response resp;
    try {
      resp = await _http.post(
        uri,
        headers: headers,
        body: jsonEncode(body),
      );
    } catch (e) {
      throw GraphQlException('Network error: $e');
    }

    if (resp.statusCode == 401) {
      throw const GraphQlException('Unauthorized', statusCode: 401);
    }
    if (resp.statusCode == 403) {
      throw const GraphQlException('Forbidden', statusCode: 403);
    }
    if (resp.statusCode >= 400) {
      throw GraphQlException('HTTP ${resp.statusCode}', statusCode: resp.statusCode);
    }

    final Map<String, dynamic> decoded;
    try {
      decoded = jsonDecode(resp.body) as Map<String, dynamic>;
    } catch (_) {
      throw const GraphQlException('Malformed response');
    }

    final errors = decoded['errors'];
    if (errors is List && errors.isNotEmpty) {
      final first = errors.first;
      final message = first is Map && first['message'] != null
          ? first['message'].toString()
          : 'GraphQL error';
      throw GraphQlException(message);
    }

    return (decoded['data'] as Map<String, dynamic>?) ?? <String, dynamic>{};
  }
}
