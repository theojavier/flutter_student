import 'dart:async';
import 'dart:html' as html;
import 'dart:ui_web' as ui;
import 'package:flutter/material.dart';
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
  static final Set<String> _registered = {};
  static final Map<String, html.IFrameElement> _iframes = {};
  StreamSubscription<html.MessageEvent>? _sub;
  late final String _origin;
  late final VoidCallback _sessionListener;
  late final String _viewType =
      'exam-html-view-${widget.examId}-${widget.studentId}';

  @override
  void initState() {
    super.initState();
    final baseUri = Uri.parse(
      html.document.baseUri ?? html.window.location.href,
    );
    _origin = baseUri.origin;
    _sessionListener = _sendSessionToIframe;
    LaravelSessionStore.current.addListener(_sessionListener);

    _sub = html.window.onMessage.listen((event) {
      if (!mounted) return;
      if (event.origin != _origin) return;
      final data = event.data;
      if (data is! Map) return;
      switch (data['action']) {
        case 'finishExam':
          widget.onFinish('${data['examId'] ?? widget.examId}');
          break;
        case 'navigate':
          final path = data['path'];
          if (path is String && path.isNotEmpty) widget.onNavigate(path);
          break;
      }
    });

    if (_registered.add(_viewType)) {
      final examId = widget.examId;
      ui.platformViewRegistry.registerViewFactory(_viewType, (int viewId) {
        final iframe = html.IFrameElement()
          ..src = baseUri
              .resolve('assets/assets/exam.html')
              .replace(queryParameters: {'examId': examId, 'platform': 'pc'})
              .toString()
          ..style.border = 'none'
          ..style.width = '100%'
          ..style.height = '100%'
          ..allow =
              'fullscreen; microphone; camera; clipboard-read; clipboard-write';

        iframe.onLoad.listen((_) {
          _postLaravelSession(iframe, examId, _origin);
        });
        _iframes[_viewType] = iframe;
        return iframe;
      });
    }
  }

  void _sendSessionToIframe() {
    final iframe = _iframes[_viewType];
    if (iframe != null) {
      _postLaravelSession(iframe, widget.examId, _origin);
    }
  }

  static void _postLaravelSession(
    html.IFrameElement iframe,
    String examId,
    String origin,
  ) {
    final session = LaravelSessionStore.current.value;
    if (session == null || session.accessToken.isEmpty) return;
    iframe.contentWindow?.postMessage({
      'examId': examId,
      'studentId': session.studentId,
      'uid': session.uid,
      'accessToken': session.accessToken,
      'apiBaseUrl': LaravelApiClient.instance.baseUrl,
    }, origin);
  }

  @override
  void dispose() {
    _sub?.cancel();
    LaravelSessionStore.current.removeListener(_sessionListener);
    final iframe = _iframes.remove(_viewType);
    if (iframe != null) {
      iframe.contentWindow?.postMessage({'action': 'dispose'}, '*');
      iframe.src = 'about:blank';
    }
    super.dispose();
  }

  @override
  Widget build(BuildContext context) =>
      HtmlElementView(key: ValueKey(_viewType), viewType: _viewType);
}
