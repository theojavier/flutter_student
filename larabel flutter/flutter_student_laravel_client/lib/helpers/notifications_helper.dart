import 'package:flutter/foundation.dart';

import '../services/laravel_api_client.dart';

Future<void> markExamNotificationViewed(String examId) async {
  if (examId.isEmpty) return;

  try {
    await LaravelApiClient.instance.postJson(
      '/api/student/notifications/${Uri.encodeComponent(examId)}/read',
      {},
    );
  } catch (error, stackTrace) {
    debugPrint('Could not mark notification $examId as viewed: $error');
    debugPrintStack(stackTrace: stackTrace);
  }
}
