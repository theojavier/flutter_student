import 'dart:collection';
import 'dart:convert';
import 'package:flutter/material.dart';
import 'package:flutter_inappwebview/flutter_inappwebview.dart';

import '../services/laravel_api_client.dart';
import '../services/laravel_session.dart';

class GazeCalibrationView extends StatefulWidget {
  final String examId;
  final Future<dynamic> Function(String action, Map<String, dynamic> data)
  onAction;

  const GazeCalibrationView({
    super.key,
    required this.examId,
    required this.onAction,
  });

  @override
  State<GazeCalibrationView> createState() => _GazeCalibrationViewState();
}

class _GazeCalibrationViewState extends State<GazeCalibrationView> {
  // Clear stale attempt state without removing the saved gaze calibration.
  static final _resetScript = UserScript(
    source: """
      window.__gazeCalibrationSetup = { mode: 'exam', platform: 'mobile' };
      try {
        ['cheatingCount', 'cheatClipIndex', 'pendingCheatStill']
          .forEach(function(k) { localStorage.removeItem(k); });

        ['gazeBias', 'gazeOnlineClicks', 'examStarted', 'is_unloading']
          .forEach(function(k) { sessionStorage.removeItem(k); });
      } catch (e) {}
    """,
    injectionTime: UserScriptInjectionTime.AT_DOCUMENT_START,
  );

  @override
  Widget build(BuildContext context) {
    final session = LaravelSessionStore.current.value;
    final setupScript = UserScript(
      source:
          "window.__gazeCalibrationSetup = { mode: 'exam', platform: 'mobile', examId: ${jsonEncode(widget.examId)} };",
      injectionTime: UserScriptInjectionTime.AT_DOCUMENT_START,
    );
    final sessionScript = UserScript(
      source:
          'window.__laravelSession = ${jsonEncode(session == null ? null : {'accessToken': session.accessToken, 'apiBaseUrl': LaravelApiClient.instance.baseUrl})};',
      injectionTime: UserScriptInjectionTime.AT_DOCUMENT_START,
    );
    return InAppWebView(
      initialFile: 'assets/gaze-calibration.html',
      initialUserScripts: UnmodifiableListView([
        _resetScript,
        setupScript,
        sessionScript,
      ]),
      initialSettings: InAppWebViewSettings(
        javaScriptEnabled: true,
        transparentBackground: true,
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
            if (data is Map && data['action'] is String) {
              return widget.onAction(
                data['action'] as String,
                Map<String, dynamic>.from(data),
              );
            }
            return null;
          },
        );
      },
      onConsoleMessage: (c, m) => debugPrint('[calibration] ${m.message}'),
    );
  }
}
