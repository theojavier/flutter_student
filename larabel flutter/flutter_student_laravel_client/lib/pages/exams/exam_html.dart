import 'dart:async';
import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';
import '../../helpers/ExamLockState.dart';
import '../../helpers/platform_utils.dart';
import '../../services/laravel_session.dart';
import '../../services/laravel_api_client.dart';
import 'exam_view.dart';

class ExamHtmlPage extends StatefulWidget {
  final String examId;
  final String studentId;

  const ExamHtmlPage({
    super.key,
    required this.examId,
    required this.studentId,
  });

  @override
  State<ExamHtmlPage> createState() => _ExamHtmlPageState();
}

class _ExamHtmlPageState extends State<ExamHtmlPage> {
  String? _resolvedStudentId;
  String? _authUid;
  bool _finishHandled = false;

  DateTime? _toDateTime(dynamic value) {
    if (value is DateTime) return value;
    if (value is num) {
      final millis = value.toInt();
      return DateTime.fromMillisecondsSinceEpoch(
        millis.abs() < 100000000000 ? millis * 1000 : millis,
      );
    }
    if (value is String) return DateTime.tryParse(value);
    return null;
  }

  @override
  void initState() {
    super.initState();

    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) ExamLockState.isInExam.value = true;
    });

    _authUid = LaravelSessionStore.uid;
    if (_authUid == null) {
      debugPrint("No authenticated user — blocking exam");
      return;
    }
    checkExamStatusAndNavigate();

    fetchStudentAndCheckEligibility().then((allowed) {
      if (!allowed) {
        WidgetsBinding.instance.addPostFrameCallback((_) {
          if (mounted) {
            context.go('/home');
          }
        });
        return;
      }

      // Student is allowed - proceed with exam view
      if (!mounted || _resolvedStudentId == null) return;

      final isReload = isPageReload();
      if (isReload) {
        setReloadingFlag(true);
      } else {
        setReloadingFlag(false);
      }

      WidgetsBinding.instance.addPostFrameCallback((_) {
        clearReloadingFlag();
      });
    });
  }

  Future<bool> fetchStudentAndCheckEligibility() async {
    final uid = LaravelSessionStore.uid;
    if (uid == null) return false;

    final response = await LaravelApiClient.instance.getJson(
      '/api/student/exams/${Uri.encodeComponent(widget.examId)}',
    );
    final examValue = response['exam'];
    if (examValue is! Map) return false;
    final examData = Map<String, dynamic>.from(examValue);
    final studentId = LaravelSessionStore.current.value?.studentId;
    if (studentId == null || studentId.isEmpty) return false;
    if (examData['monitoringEnabled'] != true) return false;

    final startTime = _toDateTime(examData['startTime']);
    final endTime = _toDateTime(examData['endTime']);
    if (startTime == null || endTime == null) return false;
    final DateTime now = DateTime.now();

    final attemptValue = response['attempt'];
    final attempt = attemptValue is Map
        ? Map<String, dynamic>.from(attemptValue)
        : <String, dynamic>{};
    final attemptStatus = attempt["status"]?.toString();
    final hasStartedAttempt = attemptStatus == 'in-progress';
    final rawLateEntryMinutes = examData["lateEntryMinutes"];
    if (rawLateEntryMinutes != null &&
        (rawLateEntryMinutes is! int ||
            rawLateEntryMinutes < 5 ||
            rawLateEntryMinutes > 60)) {
      return false;
    }

    final latestStart = rawLateEntryMinutes is int
        ? startTime.add(Duration(minutes: rawLateEntryMinutes))
        : endTime;

    // If exam not yet started, the entry window has closed, or exam ended - reject
    if (now.isBefore(startTime) || now.isAfter(endTime)) {
      return false;
    }
    if (!hasStartedAttempt && now.isAfter(latestStart)) return false;

    // resolve studentId
    if (!mounted) return false;
    setState(() {
      _resolvedStudentId = studentId;
    });

    return true;
  }

  Future<void> checkExamStatusAndNavigate() async {
    final uid = LaravelSessionStore.uid;
    if (uid == null) return;

    try {
      final response = await LaravelApiClient.instance.getJson(
        '/api/student/exams/${Uri.encodeComponent(widget.examId)}',
      );
      final attemptValue = response['attempt'];
      if (attemptValue is Map) {
        final status = attemptValue['status'];
        debugPrint('Exam status check: $status');

        if (status == 'completed' || status == 'incomplete') {
          debugPrint('Exam is $status, navigating to result page');
          WidgetsBinding.instance.addPostFrameCallback((_) {
            if (mounted) context.go('/exam-result/${widget.examId}');
          });
          return;
        }
      }
    } catch (e) {
      debugPrint('Error checking exam status: $e');
    }

    return;
  }

  @override
  void didUpdateWidget(covariant ExamHtmlPage oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.examId != widget.examId ||
        oldWidget.studentId != widget.studentId) {
      if (_resolvedStudentId == null || _resolvedStudentId!.isEmpty) {
        debugPrint("StudentId not resolved yet, skipping Firestore call");
        return;
      }
      setState(() {});
      print(
        "ExamHtmlPage updated iframe src for examId=${widget.examId}, studentId=$_resolvedStudentId",
      );
    }
  }

  @override
  void dispose() {
    final isReload = isPageReload();

    if (!isReload && _authUid != null && _resolvedStudentId != null) {
      unawaited(_markIncompleteOnServer());
    }

    WidgetsBinding.instance.addPostFrameCallback((_) {
      ExamLockState.isInExam.value = false;
    });
    super.dispose();
  }

  Future<void> _markIncompleteOnServer() async {
    try {
      await LaravelApiClient.instance.postFunction('markExamIncomplete', {
        'examId': widget.examId,
      });
    } catch (error) {
      debugPrint('Could not mark exam incomplete: $error');
    }
  }

  void _handleFinish(String examId) {
    if (_finishHandled || !mounted) return;
    _finishHandled = true;
    debugPrint('finishExam received, navigating to /exam-result/$examId');
    context.go('/exam-result/$examId');
  }

  void _handleNavigate(String path) {
    if (!mounted) return;
    debugPrint('navigate received: $path');
    context.go(path);
  }

  @override
  Widget build(BuildContext context) {
    if (_resolvedStudentId == null) {
      return const Scaffold(body: Center(child: CircularProgressIndicator()));
    }

    return Scaffold(
      backgroundColor: const Color(0xFFF7F8F6),
      body: SafeArea(
        child: ExamView(
          key: ValueKey('exam-view-${widget.examId}-$_resolvedStudentId'),
          examId: widget.examId,
          studentId: _resolvedStudentId!,
          onFinish: _handleFinish,
          onNavigate: _handleNavigate,
        ),
      ),
    );
  }
}
