import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:my_flutter_app/services/laravel_api_client.dart';

void main() {
  test(
    'login sends the callable payload without requiring an existing token',
    () async {
      late http.Request capturedRequest;
      final client = LaravelApiClient(
        client: MockClient((request) async {
          capturedRequest = request;
          return http.Response(
            jsonEncode({
              'accessToken': 'test-token',
              'uid': 'student-1',
              'role': 'student',
            }),
            200,
            headers: {'content-type': 'application/json'},
          );
        }),
      );

      final response = await client.loginStudent(
        studentId: 'S-100',
        password: 'temporary-password',
      );

      expect(capturedRequest.url.path, '/api/functions/loginWithStudentId');
      expect(capturedRequest.headers.containsKey('Authorization'), isFalse);
      expect(jsonDecode(capturedRequest.body), {
        'data': {'studentId': 'S-100', 'password': 'temporary-password'},
      });
      expect(response['uid'], 'student-1');
    },
  );

  test('Laravel API errors preserve status, code, and retry details', () async {
    final client = LaravelApiClient(
      client: MockClient(
        (_) async => http.Response(
          jsonEncode({
            'error': 'Too many attempts.',
            'code': 'rate_limited',
            'attemptsRemaining': 0,
          }),
          429,
          headers: {'content-type': 'application/json'},
        ),
      ),
    );

    await expectLater(
      client.loginStudent(studentId: 'S-100', password: 'wrong-password'),
      throwsA(
        isA<LaravelApiException>()
            .having((error) => error.statusCode, 'statusCode', 429)
            .having((error) => error.code, 'code', 'rate_limited')
            .having(
              (error) => error.details['attemptsRemaining'],
              'attemptsRemaining',
              0,
            ),
      ),
    );
  });
}
