class ExamHistoryModel {
  final String id;
  final String examId;
  final String studentId;
  final String status;
  final String subject;
  final int score;
  final int total;
  final DateTime? submittedAt;

  ExamHistoryModel({
    required this.id,
    required this.examId,
    required this.studentId,
    required this.status,
    required this.subject,
    required this.score,
    required this.total,
    this.submittedAt,
  });

  factory ExamHistoryModel.fromMap(
    Map<String, dynamic> data, {
    required String studentId,
  }) {
    final examId = (data['examId'] ?? '').toString();
    final subject = data['subject']?.toString().trim();

    return ExamHistoryModel(
      id: examId,
      examId: data['examId']?.toString() ?? examId,
      studentId: data['studentId']?.toString() ?? studentId,
      status: data['status']?.toString() ?? '',
      subject: subject == null || subject.isEmpty ? 'Exam $examId' : subject,
      score: _intValue(data['score']),
      total: _intValue(data['total']),
      submittedAt: _dateTime(data['submittedAt']),
    );
  }

  static int _intValue(dynamic value) {
    if (value is num) return value.toInt();
    return int.tryParse(value?.toString() ?? '') ?? 0;
  }

  static DateTime? _dateTime(dynamic value) {
    if (value is DateTime) return value;
    if (value is String) return DateTime.tryParse(value);
    if (value is num) {
      final timestamp = value.abs() < 100000000000
          ? (value * 1000).round()
          : value.round();
      return DateTime.fromMillisecondsSinceEpoch(timestamp);
    }
    return null;
  }
}
