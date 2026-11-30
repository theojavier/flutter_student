import 'package:flutter/foundation.dart';

import '../helpers/SecureStorageHelper.dart';
import 'laravel_api_client.dart';

@immutable
class LaravelSession {
  const LaravelSession({
    required this.uid,
    required this.email,
    required this.role,
    required this.name,
    required this.studentId,
    required this.accessToken,
    required this.mustChangePassword,
    required this.loginTime,
  });

  final String uid;
  final String email;
  final String role;
  final String name;
  final String studentId;
  final String accessToken;
  final bool mustChangePassword;
  final DateTime loginTime;
}

class LaravelSessionStore {
  LaravelSessionStore._();

  static final ValueNotifier<LaravelSession?> current =
      ValueNotifier<LaravelSession?>(null);

  static String? get uid => current.value?.uid;

  static Future<void> restore() async {
    final values = await Future.wait([
      SecureStorageHelper.read('accessToken'),
      SecureStorageHelper.read('userId'),
      SecureStorageHelper.read('email'),
      SecureStorageHelper.read('role'),
      SecureStorageHelper.read('name'),
      SecureStorageHelper.read('studentId'),
      SecureStorageHelper.read('mustChangePassword'),
      SecureStorageHelper.read('loginTime'),
    ]);

    final token = values[0];
    final uid = values[1];
    final loginTime = DateTime.tryParse(values[7] ?? '');
    if (token == null ||
        token.isEmpty ||
        uid == null ||
        uid.isEmpty ||
        loginTime == null) {
      await SecureStorageHelper.deleteAll();
      current.value = null;
      return;
    }

    current.value = LaravelSession(
      uid: uid,
      email: values[2] ?? '',
      role: values[3] ?? '',
      name: values[4] ?? '',
      studentId: values[5] ?? '',
      accessToken: token,
      mustChangePassword: values[6] == 'true',
      loginTime: loginTime,
    );
  }

  static Future<LaravelSession> signIn(
    Map<String, dynamic> response, {
    required String studentId,
  }) async {
    final token = response['accessToken'];
    final uid = response['uid'];
    if (token is! String || token.isEmpty || uid is! String || uid.isEmpty) {
      throw const LaravelApiException(
        statusCode: 502,
        message: 'The server did not return a valid login session.',
      );
    }

    final loginTime = DateTime.now();
    final session = LaravelSession(
      uid: uid,
      email: response['email']?.toString() ?? '',
      role: response['role']?.toString() ?? '',
      name: response['name']?.toString() ?? '',
      studentId: studentId,
      accessToken: token,
      mustChangePassword: response['mustChangePassword'] == true,
      loginTime: loginTime,
    );
    await Future.wait([
      SecureStorageHelper.write('accessToken', session.accessToken),
      SecureStorageHelper.write('userId', session.uid),
      SecureStorageHelper.write('email', session.email),
      SecureStorageHelper.write('role', session.role),
      SecureStorageHelper.write('name', session.name),
      SecureStorageHelper.write('studentId', session.studentId),
      SecureStorageHelper.write(
        'mustChangePassword',
        session.mustChangePassword.toString(),
      ),
      SecureStorageHelper.write('loginTime', loginTime.toIso8601String()),
      if (response['program'] != null)
        SecureStorageHelper.write('program', response['program'].toString()),
      if (response['programAcronym'] != null)
        SecureStorageHelper.write(
          'programCode',
          response['programAcronym'].toString(),
        ),
      if (response['yearBlock'] != null)
        SecureStorageHelper.write(
          'yearBlock',
          response['yearBlock'].toString(),
        ),
    ]);

    current.value = session;
    return session;
  }

  static Future<void> changePassword({
    required String currentPassword,
    required String newPassword,
  }) async {
    final session = current.value;
    if (session == null) {
      throw const LaravelApiException(
        statusCode: 401,
        message: 'Please log in again.',
      );
    }

    await LaravelApiClient.instance.postFunction('changeOwnPassword', {
      'currentPassword': currentPassword,
      'newPassword': newPassword,
    });

    await SecureStorageHelper.write('mustChangePassword', 'false');
    current.value = LaravelSession(
      uid: session.uid,
      email: session.email,
      role: session.role,
      name: session.name,
      studentId: session.studentId,
      accessToken: session.accessToken,
      mustChangePassword: false,
      loginTime: session.loginTime,
    );
  }

  static Future<void> signOut() async {
    await SecureStorageHelper.deleteAll();
    current.value = null;
  }
}
