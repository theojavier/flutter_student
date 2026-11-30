import 'dart:collection';
import 'dart:convert';
import 'package:flutter/material.dart';
import 'package:flutter_inappwebview/flutter_inappwebview.dart';
import '../../services/laravel_api_client.dart';
import '../../services/laravel_session.dart';

class ExamView extends StatefulWidget {
  final String examId;
  final String studentId;
  final void Function(String examId) onFinish;
  final void Function(String path) onNavigate;

  const ExamView({
    super.key,
    required this.examId,
    required this.studentId,
    required this.onFinish,
    required this.onNavigate,
  });

  @override
  State<ExamView> createState() => _ExamViewState();
}

class _ExamViewState extends State<ExamView> {
  @override
  Widget build(BuildContext context) {
    final session = LaravelSessionStore.current.value;
    if (session == null) {
      return const Center(
        child: Text('Please sign in again to take the exam.'),
      );
    }

    final sessionScript = jsonEncode({
      'examId': widget.examId,
      'studentId': widget.studentId,
      'uid': session.uid,
      'accessToken': session.accessToken,
      'apiBaseUrl': LaravelApiClient.instance.baseUrl,
      'platform': 'mobile',
    });

    return InAppWebView(
      initialFile: 'assets/exam.html',
      initialUserScripts: UnmodifiableListView([
        UserScript(
          source: 'window.__laravelSession = $sessionScript;',
          injectionTime: UserScriptInjectionTime.AT_DOCUMENT_START,
        ),
      ]),
      initialSettings: InAppWebViewSettings(
        javaScriptEnabled: true,
        mediaPlaybackRequiresUserGesture: false,
        allowsInlineMediaPlayback: true,
        cacheEnabled: false,
      ),
      onPermissionRequest: (controller, request) async {
        return PermissionResponse(
          resources: request.resources,
          action: PermissionResponseAction.GRANT,
        );
      },
      onWebViewCreated: (controller) {
        controller.addJavaScriptHandler(
          handlerName: 'flutterMessage',
          callback: (args) {
            final data = args.isNotEmpty ? args.first : null;
            if (data is! Map) return;
            switch (data['action']) {
              case 'finishExam':
                widget.onFinish('${data['examId'] ?? widget.examId}');
                break;
              case 'navigate':
                final path = data['path'];
                if (path is String && path.isNotEmpty) {
                  widget.onNavigate(path);
                }
                break;
            }
          },
        );
      },
      onConsoleMessage: (controller, message) =>
          debugPrint('[exam.html] ${message.message}'),
    );
  }
}
