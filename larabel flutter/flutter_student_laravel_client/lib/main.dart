import 'dart:async';
import 'dart:ui' show PointerDeviceKind;

import 'package:flutter/material.dart';
import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:firebase_core/firebase_core.dart';
import 'package:go_router/go_router.dart';
import 'helpers/url_strategy.dart';
import 'firebase_options.dart';
import 'widgets/responsive_scaffold.dart';
import 'pages/home/home_page.dart';
import 'pages/exams/exam_list_page.dart';
import 'pages/exams/class_exam_page.dart';
import 'pages/home/schedule_page.dart';
import 'pages/auth/login_page.dart';
import 'pages/exams/take_exam_page.dart';
import 'pages/personal_info/profile_page.dart';
import 'pages/exams/exam_history_page.dart';
import 'pages/exams/exam_result_page.dart';
import 'pages/auth/forgot_page.dart';
import 'pages/auth/change_password_page.dart';
import 'pages/exams/exam_html.dart';
import 'pages/notifications/notifications_page.dart';
import 'helpers/session_guard.dart';
import 'services/laravel_session.dart';

void main() async {
  WidgetsFlutterBinding.ensureInitialized();

  await Firebase.initializeApp(options: DefaultFirebaseOptions.currentPlatform);
  configureUrlStrategy();

  await LaravelSessionStore.restore();

  runApp(const MyApp());
}

class GoRouterRefreshListenable extends ChangeNotifier {
  GoRouterRefreshListenable(Listenable listenable) : _listenable = listenable {
    _listenable.addListener(notifyListeners);
  }

  final Listenable _listenable;

  @override
  void dispose() {
    _listenable.removeListener(notifyListeners);
    super.dispose();
  }
}

final GoRouter router = GoRouter(
  initialLocation: '/home',
  refreshListenable: GoRouterRefreshListenable(LaravelSessionStore.current),
  redirect: (BuildContext context, GoRouterState state) async {
    final path = state.uri.path;
    final loggingIn =
        path == '/login' || path == '/forgot' || path == '/change-password';
    final inExam =
        path.startsWith('/take-exam') ||
        path.startsWith('/examhtml') ||
        path.startsWith('/exam-result');

    final session = LaravelSessionStore.current.value;

    if (session != null && await SessionGuard.signOutIfExpired()) {
      return '/login';
    }
    if (session == null && !loggingIn && SessionGuard.expired) {
      return '/login';
    }

    if (session == null && !loggingIn) {
      if (inExam && kIsWeb) return null;
      return '/login';
    }

    if (session != null &&
        session.mustChangePassword &&
        path != '/change-password') {
      return '/change-password';
    }
    if (session != null && loggingIn && !session.mustChangePassword) {
      return '/home';
    }

    return null;
  },
  routes: [
    /// Public Routes
    GoRoute(path: '/login', builder: (context, state) => const LoginPage()),
    GoRoute(path: '/forgot', builder: (context, state) => const ForgotPage()),
    GoRoute(
      path: '/change-password',
      builder: (context, state) => const ChangePasswordPage(),
    ),

    ShellRoute(
      builder: (context, state, child) {
        final location = state.uri.path;
        int selectedIndex = 0;

        if (location.startsWith('/home')) {
          selectedIndex = 0;
        } else if (location.startsWith('/schedule')) {
          selectedIndex = 1;
        } else if (location.startsWith('/exam-history')) {
          selectedIndex = 2;
        }

        return ResponsiveScaffold(selectedIndex: selectedIndex, child: child);
      },
      routes: [
        GoRoute(
          path: '/home',
          pageBuilder: (context, state) =>
              const NoTransitionPage(child: HomePage()),
        ),
        GoRoute(
          path: '/exam-list',
          pageBuilder: (context, state) =>
              const NoTransitionPage(child: ExamListPage()),
        ),
        GoRoute(
          path: '/schedule',
          pageBuilder: (context, state) =>
              const NoTransitionPage(child: SchedulePage()),
        ),
        GoRoute(
          path: '/student/class/:classId',
          pageBuilder: (context, state) {
            final classId = state.pathParameters['classId']!;
            return NoTransitionPage(
              child: ClassExamPage(key: ValueKey(classId), classId: classId),
            );
          },
        ),
        GoRoute(
          path: '/profile',
          pageBuilder: (context, state) =>
              const NoTransitionPage(child: ProfilePage()),
        ),

        GoRoute(
          name: 'take-exam',
          path: '/take-exam/:examId',
          pageBuilder: (context, state) {
            final args = state.extra as Map<String, dynamic>?;
            final examId = state.pathParameters['examId']!;
            return NoTransitionPage(
              child: TakeExamPage(
                key: ValueKey(examId),
                examId: examId,
                startMillis: args?['startMillis'],
                endMillis: args?['endMillis'],
              ),
            );
          },
        ),

        GoRoute(
          name: 'exam',
          path: '/examhtml/:examId',
          pageBuilder: (context, state) => NoTransitionPage(
            child: ExamHtmlPage(
              examId: state.pathParameters['examId']!,
              studentId: LaravelSessionStore.uid ?? '',
            ),
          ),
        ),

        GoRoute(
          path: '/exam-history',
          pageBuilder: (context, state) =>
              const NoTransitionPage(child: ExamHistoryPage()),
        ),
        GoRoute(
          path: '/all-notifications',
          pageBuilder: (context, state) =>
              const NoTransitionPage(child: NotificationsPage()),
        ),

        GoRoute(
          name: 'examResult',
          path: '/exam-result/:examId',
          pageBuilder: (context, state) {
            final examId = state.pathParameters['examId']!;
            return NoTransitionPage(child: ExamResultPage(examId: examId));
          },
        ),
      ],
    ),
  ],
);

class MyApp extends StatefulWidget {
  const MyApp({super.key});

  @override
  State<MyApp> createState() => _MyAppState();
}

class _MyAppState extends State<MyApp> with WidgetsBindingObserver {
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    LaravelSessionStore.current.addListener(_handleSessionChange);
    _handleSessionChange();
  }

  void _handleSessionChange() {
    if (LaravelSessionStore.current.value == null) {
      SessionGuard.cancelTimer();
    } else {
      unawaited(SessionGuard.watch(onExpired: () => router.go('/login')));
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    LaravelSessionStore.current.removeListener(_handleSessionChange);
    SessionGuard.cancelTimer();
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      SessionGuard.signOutIfExpired().then((didExpire) {
        if (didExpire) router.go('/login');
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    return MaterialApp.router(
      debugShowCheckedModeBanner: false,
      title: 'Student FOT',
      theme: ThemeData(
        scaffoldBackgroundColor: const Color.fromARGB(255, 255, 255, 255),
        canvasColor: const Color.fromARGB(255, 241, 241, 242),
        scrollbarTheme: ScrollbarThemeData(
          thumbColor: WidgetStateProperty.all(
            const Color.fromARGB(255, 24, 39, 68),
          ),
          trackColor: WidgetStateProperty.all(Colors.black12),
          trackBorderColor: WidgetStateProperty.all(Colors.transparent),
          radius: const Radius.circular(8),
          thickness: WidgetStateProperty.all(8),
        ),
        colorScheme: ColorScheme.fromSeed(
          seedColor: const Color(0xFF179C68),
          background: const Color(0xFF0B1220),
        ),
      ),
      scrollBehavior: MyScrollBehavior(),
      routerConfig: router,
    );
  }
}

class MyScrollBehavior extends MaterialScrollBehavior {
  @override
  Set<PointerDeviceKind> get dragDevices => {
    PointerDeviceKind.touch,
    PointerDeviceKind.mouse,
    PointerDeviceKind.stylus,
    PointerDeviceKind.trackpad,
  };

  @override
  ScrollPhysics getScrollPhysics(BuildContext context) =>
      AlwaysScrollableScrollPhysics(parent: super.getScrollPhysics(context));

  @override
  Widget buildScrollbar(
    BuildContext context,
    Widget child,
    ScrollableDetails details,
  ) {
    return Scrollbar(
      controller: details.controller,
      thumbVisibility: true,
      child: child,
    );
  }
}
