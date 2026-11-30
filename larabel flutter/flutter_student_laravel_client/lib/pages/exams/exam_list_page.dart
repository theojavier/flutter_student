import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart';

import '../../models/exam_model.dart';
import '../../services/laravel_api_client.dart';
import '../../services/laravel_session.dart';
import '../../widgets/pull_to_refresh_shell.dart';

class ExamListPage extends StatefulWidget {
  const ExamListPage({super.key});

  @override
  State<ExamListPage> createState() => _ExamListPageState();
}

// HELPERS

String _text(dynamic v, [String fallback = '']) {
  final s = (v ?? '').toString().trim();
  return s.isEmpty ? fallback : s;
}

class _ExamEntry {
  const _ExamEntry({required this.exam, required this.status});

  final ExamModel exam;
  final String? status;

  bool get taken => status != null;
}

// PAGE

class _ExamListPageState extends State<ExamListPage> {
  // FOTS editorial palette (green) — same as ClassExamPage
  static const Color _bg = Color(0xFFF7F8F6);
  static const Color _ink = Color(0xFF111217);
  static const Color _accent = Color(0xFF087B4F);
  static const Color _accentSoft = Color(0xFFE8F5EB);
  static const Color _line = Color(0xFFDFE2DF);
  static const Color _muted = Color(0xFF6F7276);
  static const Color _muted2 = Color(0xFF8A8D91);
  static const String _mono = 'monospace';

  String? _program;
  String? _yearBlock;
  String? _loadError;
  bool _loading = true;
  List<_ExamEntry> _entries = const [];
  int _loadGeneration = 0;

  @override
  void initState() {
    super.initState();
    AppRefresh.tick.addListener(_refreshExamList);
    _loadDashboard();
  }

  @override
  void dispose() {
    AppRefresh.tick.removeListener(_refreshExamList);
    super.dispose();
  }

  void _refreshExamList() {
    if (!mounted) return;
    setState(() {
      _loading = true;
      _loadError = null;
    });
    _loadDashboard();
  }

  Future<void> _loadDashboard() async {
    final generation = ++_loadGeneration;
    final uid = LaravelSessionStore.uid;
    if (uid == null) {
      if (!mounted || generation != _loadGeneration) return;
      setState(() {
        _loadError = 'Sign in to view your exams.';
        _loading = false;
      });
      return;
    }

    try {
      final response = await LaravelApiClient.instance.getJson(
        '/api/student/dashboard',
      );
      final profileValue = response['profile'];
      final examsValue = response['exams'];
      final resultsValue = response['results'];
      if (profileValue is! Map ||
          examsValue is! List ||
          resultsValue is! List) {
        throw const FormatException(
          'The server returned invalid exam list data.',
        );
      }

      final profile = Map<String, dynamic>.from(profileValue);
      final statuses = <String, String>{};
      for (final resultValue in resultsValue) {
        if (resultValue is! Map) {
          throw const FormatException(
            'The server returned an invalid exam result.',
          );
        }
        final result = Map<String, dynamic>.from(resultValue);
        final examId = _text(result['examId']);
        final status = _text(result['status']).toLowerCase();
        if (examId.isEmpty || status.isEmpty) {
          throw const FormatException(
            'The server returned an exam result without its identity or status.',
          );
        }
        statuses[examId] = status;
      }

      final entries = <_ExamEntry>[];
      for (final examValue in examsValue) {
        if (examValue is! Map) {
          throw const FormatException('The server returned an invalid exam.');
        }
        final item = Map<String, dynamic>.from(examValue);
        final id = _text(item['id']);
        final dataValue = item['data'];
        if (id.isEmpty || dataValue is! Map) {
          throw const FormatException(
            'The server returned an exam without its details.',
          );
        }
        entries.add(
          _ExamEntry(
            exam: ExamModel.fromData(id, Map<String, dynamic>.from(dataValue)),
            status: statuses[id],
          ),
        );
      }

      if (!mounted || generation != _loadGeneration) return;
      setState(() {
        _program = profile['program']?.toString();
        _yearBlock = profile['yearBlock']?.toString();
        _entries = entries;
        _loadError = null;
        _loading = false;
      });
    } on LaravelApiException catch (error) {
      if (!mounted || generation != _loadGeneration) return;
      setState(() {
        _loadError = error.message;
        _loading = false;
      });
    } on FormatException catch (error) {
      if (!mounted || generation != _loadGeneration) return;
      setState(() {
        _loadError = error.message;
        _loading = false;
      });
    } catch (error) {
      if (!mounted || generation != _loadGeneration) return;
      setState(() {
        _loadError = 'Unable to load exams: $error';
        _loading = false;
      });
    }
  }

  Map<String, DateTime> _weekRange() {
    final now = DateTime.now();
    final monday = now.subtract(Duration(days: now.weekday - 1));
    final weekStart = DateTime(monday.year, monday.month, monday.day, 0, 0, 0);
    final weekEnd = weekStart.add(
      const Duration(days: 6, hours: 23, minutes: 59, seconds: 59),
    );
    return {'start': weekStart, 'end': weekEnd};
  }

  // STYLES

  TextStyle _monoStyle(double size, {Color color = _muted2}) => TextStyle(
    fontFamily: _mono,
    fontSize: size,
    color: color,
    letterSpacing: 0.8,
    fontWeight: FontWeight.w500,
  );

  TextStyle _display(double size, {Color color = _ink, double h = 1.0}) =>
      TextStyle(
        fontSize: size,
        height: h,
        color: color,
        fontWeight: FontWeight.w700,
        letterSpacing: -size * 0.05,
      );

  BoxDecoration _cardBox({Color color = Colors.white, double radius = 10}) =>
      BoxDecoration(
        color: color,
        borderRadius: BorderRadius.circular(radius),
        border: Border.all(color: _line),
      );

  // BUILD

  @override
  Widget build(BuildContext context) {
    if (_loading) {
      return const Scaffold(
        backgroundColor: _bg,
        body: Center(child: CircularProgressIndicator(color: _accent)),
      );
    }

    if (LaravelSessionStore.uid == null) {
      return _pageScaffold(
        _card(
          _stateBox(
            Icons.lock_outline,
            'Not logged in',
            'Please login to see your exams.',
          ),
        ),
      );
    }

    if (_loadError != null) {
      return _pageScaffold(
        _card(
          Column(
            children: [
              _stateBox(
                Icons.error_outline,
                'Could not load exams',
                _loadError!,
              ),
              Center(
                child: TextButton.icon(
                  onPressed: _refreshExamList,
                  icon: const Icon(Icons.refresh),
                  label: const Text('Try again'),
                ),
              ),
            ],
          ),
        ),
      );
    }

    return _pageScaffold(_examsSection());
  }

  Widget _pageScaffold(Widget body) {
    return Scaffold(
      backgroundColor: _bg,
      body: SafeArea(
        child: SingleChildScrollView(
          physics: const AlwaysScrollableScrollPhysics(),
          padding: const EdgeInsets.fromLTRB(16, 24, 16, 40),
          child: Center(
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 1250),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [_pageHead(), const SizedBox(height: 22), body],
              ),
            ),
          ),
        ),
      ),
    );
  }

  // PAGE HEAD

  Widget _pageHead() {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text("FOTS / ALL EXAMS", style: _monoStyle(11, color: _accent)),
        const SizedBox(height: 10),
        Text("My exams.", style: _display(38, h: 1.08)),
        const SizedBox(height: 7),
        const Text(
          "Your quizzes and exams scheduled this week.",
          style: TextStyle(color: _muted, fontSize: 13, height: 1.6),
        ),
      ],
    );
  }

  // EXAMS

  Widget _examsSection() {
    final range = _weekRange();
    final exams =
        _entries.where((entry) {
          final start = entry.exam.startTime?.toDate();
          final end = entry.exam.endTime?.toDate();
          return start != null &&
              end != null &&
              !start.isBefore(range['start']!) &&
              !end.isAfter(range['end']!);
        }).toList()..sort((a, b) {
          if (a.taken != b.taken) return a.taken ? 1 : -1;
          return a.exam.startTime!.compareTo(b.exam.startTime!);
        });

    return _examsCard(exams);
  }

  Widget _examsCard(List<_ExamEntry> exams) {
    final course = [
      _text(_program),
      _text(_yearBlock),
    ].where((s) => s.isNotEmpty).join(' · ');

    return _card(
      Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Container(
            padding: const EdgeInsets.fromLTRB(20, 17, 20, 15),
            decoration: const BoxDecoration(
              border: Border(bottom: BorderSide(color: _line)),
            ),
            child: Row(
              children: [
                const Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        "This week's assessments",
                        style: TextStyle(
                          fontSize: 15,
                          fontWeight: FontWeight.w800,
                          color: _ink,
                        ),
                      ),
                      SizedBox(height: 4),
                      Text(
                        "Quizzes and exams scheduled this week",
                        style: TextStyle(
                          color: _muted2,
                          fontFamily: _mono,
                          fontSize: 9,
                        ),
                      ),
                    ],
                  ),
                ),
                Container(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 10,
                    vertical: 7,
                  ),
                  decoration: BoxDecoration(
                    color: _accentSoft,
                    borderRadius: BorderRadius.circular(6),
                  ),
                  child: Text(
                    exams.length == 1
                        ? '1 ASSESSMENT'
                        : '${exams.length} ASSESSMENTS',
                    style: _monoStyle(9, color: _accent),
                  ),
                ),
              ],
            ),
          ),
          if (exams.isEmpty)
            _stateBox(
              Icons.event_available_outlined,
              'No exams scheduled for this week',
              'Quizzes and exams scheduled for this week will appear here.',
            )
          else
            Padding(
              padding: const EdgeInsets.all(16),
              child: LayoutBuilder(
                builder: (context, constraints) {
                  final columns = constraints.maxWidth >= 900
                      ? 3
                      : constraints.maxWidth >= 560
                      ? 2
                      : 1;
                  const spacing = 12.0;
                  final cardWidth =
                      (constraints.maxWidth - spacing * (columns - 1)) /
                      columns;
                  return Wrap(
                    spacing: spacing,
                    runSpacing: spacing,
                    children: [
                      for (var index = 0; index < exams.length; index++)
                        SizedBox(
                          width: cardWidth,
                          child: _assessmentCard(exams[index], course, index),
                        ),
                    ],
                  );
                },
              ),
            ),
        ],
      ),
    );
  }

  // Even index = white, odd index = black (same as ClassExamPage)
  Widget _assessmentCard(_ExamEntry entry, String course, int index) {
    final exam = entry.exam;
    final start = exam.startTime!.toDate();
    final end = exam.endTime?.toDate();
    final minutes = end?.difference(start).inMinutes;
    final durationLabel = (minutes ?? 0) <= 0 ? 'Not set' : '$minutes min';
    final title = exam.subject?.trim().isNotEmpty == true
        ? exam.subject!.trim()
        : 'Untitled assessment';
    final assessmentType =
        RegExp(r'\bquiz\b', caseSensitive: false).hasMatch(title)
        ? 'QUIZ'
        : 'EXAM';
    final dark = index.isOdd;
    final foreground = dark ? Colors.white : _ink;
    final secondary = dark ? const Color(0xFFD0D0D5) : _muted;
    final borderColor = dark
        ? const Color(0xFF34343B)
        : entry.taken
        ? _line
        : const Color(0xFFB8DCCB);

    void openAssessment() {
      if (entry.status == 'completed') {
        context.go('/exam-result/${Uri.encodeComponent(exam.id)}');
        return;
      }
      context.go(
        '/take-exam/${Uri.encodeComponent(exam.id)}',
        extra: {
          'examId': exam.id,
          'subject': exam.subject,
          'teacherId': exam.teacherId,
          'startMillis': start.millisecondsSinceEpoch,
          'endMillis': end?.millisecondsSinceEpoch,
        },
      );
    }

    return Material(
      color: dark ? _ink : Colors.white,
      borderRadius: BorderRadius.circular(9),
      child: InkWell(
        onTap: openAssessment,
        borderRadius: BorderRadius.circular(9),
        child: Container(
          padding: const EdgeInsets.all(18),
          decoration: BoxDecoration(
            color: dark ? _ink : Colors.white,
            borderRadius: BorderRadius.circular(9),
            border: Border.all(color: borderColor),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                course.isEmpty ? assessmentType : course,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: _monoStyle(10, color: dark ? _accentSoft : _accent),
              ),
              const SizedBox(height: 8),
              Text(
                title,
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
                style: TextStyle(
                  color: foreground,
                  fontSize: 16,
                  fontWeight: FontWeight.w800,
                ),
              ),
              const SizedBox(height: 8),
              Text(
                '$assessmentType scheduled for this week.',
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
                style: TextStyle(color: secondary, fontSize: 12, height: 1.5),
              ),
              const SizedBox(height: 14),
              Row(
                children: [
                  Expanded(
                    child: _assessmentMeta(
                      'SCHEDULE',
                      DateFormat('EEE, MMM d · h:mm a').format(start),
                      dark: dark,
                    ),
                  ),
                  const SizedBox(width: 10),
                  Expanded(
                    child: _assessmentMeta(
                      'DURATION',
                      durationLabel,
                      dark: dark,
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 14),
              Row(
                children: [
                  Expanded(
                    child: Text(
                      entry.status == 'completed'
                          ? 'COMPLETED'
                          : entry.taken
                          ? 'IN PROGRESS'
                          : 'NOT TAKEN',
                      style: _monoStyle(
                        9,
                        color: entry.taken
                            ? (dark ? _muted2 : _muted)
                            : _accent,
                      ),
                    ),
                  ),
                  Icon(
                    entry.status == 'completed'
                        ? Icons.assessment_outlined
                        : Icons.arrow_forward_rounded,
                    color: dark ? Colors.white : _accent,
                  ),
                  const SizedBox(width: 5),
                  Text(
                    entry.status == 'completed'
                        ? 'View result'
                        : entry.taken
                        ? 'Continue exam'
                        : 'Enter exam',
                    style: TextStyle(
                      color: foreground,
                      fontWeight: FontWeight.w700,
                      fontSize: 12,
                    ),
                  ),
                ],
              ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _assessmentMeta(String label, String value, {required bool dark}) {
    return Container(
      padding: const EdgeInsets.all(10),
      decoration: BoxDecoration(
        color: dark ? const Color(0xFF25252B) : _bg,
        borderRadius: BorderRadius.circular(6),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(label, style: _monoStyle(8)),
          const SizedBox(height: 5),
          Text(
            value,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: TextStyle(
              color: dark ? Colors.white : _ink,
              fontSize: 10,
              fontWeight: FontWeight.w700,
            ),
          ),
        ],
      ),
    );
  }

  Widget _card(Widget child) => Container(
    clipBehavior: Clip.antiAlias,
    decoration: _cardBox(),
    child: child,
  );

  // EMPTY / ERROR STATE

  Widget _stateBox(IconData icon, String title, String message) {
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 24, vertical: 50),
      child: Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Container(
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: _accentSoft,
                borderRadius: BorderRadius.circular(10),
              ),
              child: Icon(icon, color: _accent, size: 26),
            ),
            const SizedBox(height: 14),
            Text(
              title,
              textAlign: TextAlign.center,
              style: const TextStyle(
                color: _ink,
                fontSize: 16,
                fontWeight: FontWeight.w800,
              ),
            ),
            const SizedBox(height: 6),
            Text(
              message,
              textAlign: TextAlign.center,
              style: const TextStyle(color: _muted, fontSize: 12, height: 1.5),
            ),
          ],
        ),
      ),
    );
  }
}
