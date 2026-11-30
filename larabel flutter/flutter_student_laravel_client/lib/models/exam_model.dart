// lib/models/exam_model.dart
import 'package:cloud_firestore/cloud_firestore.dart';
import 'package:intl/intl.dart';

class ExamModel {
  final String id;
  final String? subject;
  final String? program;
  final String? yearBlock;
  final String? status;
  final String? teacherId;
  final Timestamp? startTime;
  final Timestamp? endTime;
  final Timestamp? createdAt;

  ExamModel({
    required this.id,
    this.subject,
    this.program,
    this.yearBlock,
    this.status,
    this.teacherId,
    this.startTime,
    this.endTime,
    this.createdAt,
  });

  factory ExamModel.fromDoc(DocumentSnapshot doc) {
    final data = doc.data() as Map<String, dynamic>;
    return ExamModel.fromData(doc.id, data);
  }

  factory ExamModel.fromData(String id, Map<String, dynamic> data) {
    return ExamModel(
      id: id,
      subject: data['subject'],
      program: data['program'],
      yearBlock: data['yearBlock'],
      status: data['status'],
      teacherId: data['teacherId'],
      startTime: _asTimestamp(data['startTime']),
      endTime: _asTimestamp(data['endTime']),
      createdAt: _asTimestamp(data['createdAt']),
    );
  }

  String getFormattedLoginTime() {
    if (startTime == null || endTime == null) return "No time";
    final start = startTime!.toDate();
    final end = endTime!.toDate();
    final day = DateFormat('EEEE, d MMMM yyyy').format(start);
    final startTimeStr = DateFormat('h:mm a').format(start);
    final endTimeStr = DateFormat('h:mm a').format(end);
    return "$day / $startTimeStr - $endTimeStr";
  }

  String getFormattedPostedDate() {
    if (createdAt == null) return "Unknown";
    final date = createdAt!.toDate();
    return DateFormat("MMMM d, yyyy 'at' h:mm a").format(date);
  }
}

Timestamp? _asTimestamp(dynamic value) {
  if (value is Timestamp) return value;
  if (value is DateTime) return Timestamp.fromDate(value);
  if (value is num) {
    final millis = value.toInt();
    return Timestamp.fromMillisecondsSinceEpoch(
      millis.abs() < 100000000000 ? millis * 1000 : millis,
    );
  }
  if (value is String) {
    final date = DateTime.tryParse(value);
    if (date != null) return Timestamp.fromDate(date);
  }
  return null;
}
