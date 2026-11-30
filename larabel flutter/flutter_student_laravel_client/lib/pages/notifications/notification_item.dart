class NotificationItem {
  final String examId;
  final String title;
  final DateTime createdAt;
  final bool viewed;

  final String? teacherId;
  final int? startMillis;
  final int? endMillis;

  NotificationItem({
    required this.examId,
    required this.title,
    required this.createdAt,
    required this.viewed,
    this.teacherId,
    this.startMillis,
    this.endMillis,
  });

  factory NotificationItem.fromMap(Map<String, dynamic> map, String id) {
    final rawCreatedAt = map['createdAt'];
    final createdAt = rawCreatedAt is String
        ? DateTime.tryParse(rawCreatedAt)
        : rawCreatedAt is int
        ? DateTime.fromMillisecondsSinceEpoch(rawCreatedAt)
        : null;
    return NotificationItem(
      examId: id,
      title: (map['subject'] ?? map['title'] ?? 'New Exam').toString(),
      createdAt: createdAt ?? DateTime.now(),
      viewed: map['read'] == true || map['viewed'] == true,
    );
  }
}
