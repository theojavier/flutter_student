import 'dart:convert';

import 'package:http/http.dart' as http;

import '../helpers/SecureStorageHelper.dart';

class LaravelApiException implements Exception {
  const LaravelApiException({
    required this.statusCode,
    required this.message,
    this.code,
    this.details = const {},
  });

  final int statusCode;
  final String message;
  final String? code;
  final Map<String, dynamic> details;

  @override
  String toString() => message;
}

class LaravelApiClient {
  LaravelApiClient({http.Client? client}) : _client = client ?? http.Client();

  static final LaravelApiClient instance = LaravelApiClient();
  static const _baseUrl = String.fromEnvironment(
    'LARAVEL_API_BASE_URL',
    defaultValue: 'http://127.0.0.1:8000',
  );

  final http.Client _client;
  String get baseUrl => _baseUrl;

  Uri _uri(String path) {
    final base = _baseUrl.replaceFirst(RegExp(r'/+$'), '');
    return Uri.parse('$base${path.startsWith('/') ? path : '/$path'}');
  }

  Future<Map<String, dynamic>> loginStudent({
    required String studentId,
    required String password,
  }) {
    return postFunction('loginWithStudentId', {
      'studentId': studentId,
      'password': password,
    }, authenticated: false);
  }

  Future<Map<String, dynamic>> postFunction(
    String name,
    Map<String, dynamic> data, {
    bool authenticated = true,
  }) {
    return _request(
      'POST',
      '/api/functions/$name',
      data: {'data': data},
      authenticated: authenticated,
    );
  }

  Future<Map<String, dynamic>> getJson(
    String path, {
    bool authenticated = true,
  }) {
    return _request('GET', path, authenticated: authenticated);
  }

  Future<Map<String, dynamic>> postJson(
    String path,
    Map<String, dynamic> data,
  ) {
    return _request('POST', path, data: data);
  }

  Future<http.Response> getBytes(String path) async {
    final token = await SecureStorageHelper.read('accessToken');
    final response = await _client
        .get(
          _uri(path),
          headers: {
            if (token != null && token.isNotEmpty)
              'Authorization': 'Bearer $token',
          },
        )
        .timeout(const Duration(seconds: 30));

    if (response.statusCode < 200 || response.statusCode >= 300) {
      throw _exception(response);
    }

    return response;
  }

  Future<Map<String, dynamic>> _request(
    String method,
    String path, {
    Map<String, dynamic>? data,
    bool authenticated = true,
  }) async {
    final headers = <String, String>{'Accept': 'application/json'};
    if (data != null) headers['Content-Type'] = 'application/json';
    if (authenticated) {
      final token = await SecureStorageHelper.read('accessToken');
      if (token == null || token.isEmpty) {
        throw const LaravelApiException(
          statusCode: 401,
          message: 'Please log in again.',
        );
      }
      headers['Authorization'] = 'Bearer $token';
    }

    final request = http.Request(method, _uri(path))..headers.addAll(headers);
    if (data != null) request.body = jsonEncode(data);
    final streamedResponse = await _client
        .send(request)
        .timeout(const Duration(seconds: 30));
    final response = await http.Response.fromStream(streamedResponse);
    final decoded = _decodeResponse(response);
    if (response.statusCode < 200 || response.statusCode >= 300) {
      throw _exception(response, decoded);
    }
    if (decoded is Map<String, dynamic>) return decoded;

    throw LaravelApiException(
      statusCode: response.statusCode,
      message: 'The server returned an unexpected response.',
    );
  }

  Object? _decodeResponse(http.Response response) {
    if (response.bodyBytes.isEmpty) return null;
    try {
      return jsonDecode(utf8.decode(response.bodyBytes));
    } on FormatException {
      return null;
    }
  }

  LaravelApiException _exception(http.Response response, [Object? decoded]) {
    final Map<String, dynamic> payload = decoded is Map
        ? Map<String, dynamic>.from(decoded)
        : const {};
    return LaravelApiException(
      statusCode: response.statusCode,
      message:
          payload['error']?.toString() ??
          payload['message']?.toString() ??
          'Request failed (${response.statusCode}).',
      code: payload['code']?.toString(),
      details: payload,
    );
  }
}
