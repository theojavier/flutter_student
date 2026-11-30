import 'package:flutter_test/flutter_test.dart';
import 'package:my_flutter_app/models/exam_history_model.dart';

void main() {
  group('ExamHistoryModel.fromMap', () {
    test('parses Laravel result fields and ISO timestamps', () {
      final result = ExamHistoryModel.fromMap({
        'examId': 'exam-1',
        'subject': 'Midterm',
        'status': 'completed',
        'score': 8.5,
        'total': '10',
        'submittedAt': '2026-11-20T14:00:00+00:00',
      }, studentId: 'S-100');

      expect(result.id, 'exam-1');
      expect(result.examId, 'exam-1');
      expect(result.studentId, 'S-100');
      expect(result.subject, 'Midterm');
      expect(result.score, 8);
      expect(result.total, 10);
      expect(result.submittedAt, DateTime.parse('2026-11-20T14:00:00+00:00'));
    });

    test('uses safe defaults for missing history fields', () {
      final result = ExamHistoryModel.fromMap({
        'examId': 'exam-2',
        'subject': ' ',
        'score': null,
        'total': 'not-a-number',
        'submittedAt': null,
      }, studentId: 'S-200');

      expect(result.subject, 'Exam exam-2');
      expect(result.score, 0);
      expect(result.total, 0);
      expect(result.submittedAt, isNull);
    });
  });
}
