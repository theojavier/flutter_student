import 'package:flutter_test/flutter_test.dart';
import 'package:my_flutter_app/pages/notifications/notification_item.dart';

void main() {
  test('NotificationItem parses Laravel timestamps and read state', () {
    final notification = NotificationItem.fromMap({
      'subject': 'Midterm',
      'createdAt': '2026-11-20T10:00:00+00:00',
      'read': true,
    }, 'exam-1');

    expect(notification.examId, 'exam-1');
    expect(notification.title, 'Midterm');
    expect(notification.createdAt, DateTime.parse('2026-11-20T10:00:00+00:00'));
    expect(notification.viewed, isTrue);
  });
}
